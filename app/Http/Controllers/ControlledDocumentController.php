<?php

namespace App\Http\Controllers;

use App\Authorization\CorrespondenceContexts;
use App\Authorization\DocumentApprovals;
use App\Authorization\DocumentRetention;
use App\Authorization\DocumentReview;
use App\Authorization\ManageControlledDocuments;
use App\Http\Requests\ControlledDocumentRequest;
use App\Http\Resources\ControlledDocumentResource;
use App\Http\TableSort;
use App\Models\ControlledDocumentReview;
use App\Models\ControlledDocumentReviewAdjustment;
use App\Models\ControlledRevisionApproval;
use App\Models\DocumentType;
use App\Models\RegisterConfiguration;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ControlledDocumentController extends Controller
{
    public function contexts(Request $request, CorrespondenceContexts $contexts): JsonResponse
    {
        return response()->json(['data' => $contexts->forUser($request->user())]);
    }

    public function index(ControlledDocumentRequest $request, ManageControlledDocuments $manager): JsonResponse
    {
        $page = $request->integer('page', 1);
        $perPage = $request->integer('per_page', 10);
        $contexts = $manager->authorizedListingContexts(
            $request->user(),
            $request->integer('company_id'),
            $request->integer('site_id'),
            $request->filled('department_id') ? $request->integer('department_id') : null,
            $request->boolean('all_departments')
        );
        $query = $manager->listingQuery($request->user(), $contexts)
            ->when($request->filled('status'), fn (Builder $query): Builder => $query->where('controlled_documents.status', $request->input('status')))
            ->when($request->filled('type_id'), fn (Builder $query): Builder => $query->where('controlled_documents.type_id', $request->integer('type_id')))
            ->when($request->filled('search'), function (Builder $query) use ($request): void {
                $term = '%'.$request->input('search').'%';
                $query->where(fn (Builder $query): Builder => $query->where('controlled_documents.document_code', 'like', $term)->orWhere('controlled_documents.internal_number', 'like', $term)
                    ->orWhereHas('revisions', fn (Builder $query): Builder => $query->where('title_en', 'like', $term)->orWhere('title_lo', 'like', $term)));
            });

        $lastRevision = '(SELECT %s FROM controlled_revisions WHERE document_id = controlled_documents.id ORDER BY revision_number DESC LIMIT 1)';
        $revision = 'COALESCE(authoritative_rev.revision_number, '.sprintf($lastRevision, 'revision_number').')';
        $title = $request->input('language') === 'lo' ? "COALESCE(NULLIF(title_lo, ''), NULLIF(title_en, ''))" : "NULLIF(title_en, '')";
        $currentTitle = str_replace(['title_en', 'title_lo'], ['authoritative_rev.title_en', 'authoritative_rev.title_lo'], $title);

        TableSort::apply($query, $request, [
            'document_code' => [...TableSort::identifier("NULLIF(controlled_documents.document_code, '')", $query->getQuery()->getConnection()->getDriverName()), $revision],
            'title' => "CASE WHEN authoritative_rev.id IS NOT NULL THEN {$currentTitle} ELSE ".sprintf($lastRevision, $title).' END',
            'department' => TableSort::departmentName('controlled_documents', $request->input('language') === 'lo'),
            'revision' => $revision,
            'status' => TableSort::documentStatus('controlled_documents.status'),
            'effective_review_date' => DocumentReview::effectiveReviewDateSql('authoritative_rev'),
        ], 'controlledValidation');

        $paginator = $query->orderByDesc('controlled_documents.id')->paginate($perPage, ['*'], 'page', $page);

        $rows = [];
        foreach ($paginator->items() as $record) {
            abort_unless($manager->canRead($request->user(), $record), 404);
            $rows[] = $record;
        }

        return response()->json(['data' => ControlledDocumentResource::collection($rows), 'meta' => ['total' => $paginator->total(), 'current_page' => $paginator->currentPage(), 'per_page' => $paginator->perPage()]]);
    }

    public function lookups(ControlledDocumentRequest $request, ManageControlledDocuments $manager): JsonResponse
    {
        $scope = $request->documentScope();
        $register = RegisterConfiguration::query()->where('scope_id', $scope->authorizationScope()->id)->where('register_key', 'controlled')->first();
        $types = DocumentType::query()->where('scope_id', $scope->authorizationScope()->id)->with('category')->get()
            ->filter(fn (DocumentType $type): bool => $register && $type->effectiveFor($register))
            ->map(function (DocumentType $type) use ($manager, $scope): array {
                $numbering = $manager->automaticNumbering($scope, $type->id);
                if ($numbering !== null) {
                    unset($numbering['namespace_id']);
                }

                return $type->only(['id', 'name_en', 'name_lo']) + ['category' => $type->category->only(['id', 'name_en', 'name_lo']), 'automatic_numbering' => $numbering];
            })->values();

        $people = $manager->people($scope)->orderBy('name')->orderBy('id')->get(['id', 'name']);

        return response()->json(['data' => $types, 'people' => $people, 'automatic_numbering' => $manager->automaticNumbering($scope, 0) !== null,
            'default_custodian_id' => $people->contains('id', $request->user()->id) ? $request->user()->id : null]);
    }

    public function show(ControlledDocumentRequest $request, string $record, ManageControlledDocuments $manager): JsonResponse
    {
        $model = $manager->find($request->user(), $request->documentScope(), $record);
        $related = [];
        $candidates = $manager->query($request->documentScope())->where(fn (Builder $query): Builder => $query->whereKey($model->replaced_by_id)->orWhere('replaced_by_id', $model->id))->with('profile')->get();
        foreach ($candidates as $candidate) {
            if ($manager->canRead($request->user(), $candidate)) {
                $related[] = $candidate->only(['id', 'document_code', 'status']) + ['relationship' => $candidate->id === $model->replaced_by_id ? 'replacement' : 'replaces'];
            }
        }

        $focus = $model->revisions()->whereNull('released_at')->first() ?? $model->currentRevision;

        return response()->json(['data' => new ControlledDocumentResource($model), 'retention' => DocumentRetention::summarize($model),
            'review_schedule' => DocumentReview::summarize($model),
            'approval_execution' => $focus ? app(DocumentApprovals::class)->panel($request->user(), $model, $focus) : null, 'audits' => $model->audits()->get(['id', 'revision_id', 'actor_id', 'action', 'reason', 'changed_fields', 'created_at']), 'related' => $related,
            'reviews' => ControlledDocumentReview::query()->whereIn('revision_id', $model->revisions()->select('id'))->orderBy('id')->get(['id', 'revision_id', 'actor_id', 'document_version', 'outcome', 'comments', 'recorded_at', 'interval_months', 'baseline', 'next_review_date']),
            'review_adjustments' => ControlledDocumentReviewAdjustment::query()->whereIn('revision_id', $model->revisions()->select('id'))->with('actor:id,name')->orderBy('id')
                ->get(['id', 'revision_id', 'actor_id', 'document_version', 'previous_review_date', 'new_review_date', 'reason', 'recorded_at'])
                ->map(fn (ControlledDocumentReviewAdjustment $entry): array => [
                    'id' => $entry->id,
                    'revision_id' => $entry->revision_id,
                    'actor_id' => $entry->actor_id,
                    'actor_name' => $entry->actor?->name,
                    'document_version' => $entry->document_version,
                    'previous_review_date' => $entry->previous_review_date->format('Y-m-d'),
                    'new_review_date' => $entry->new_review_date->format('Y-m-d'),
                    'reason' => $entry->reason,
                    'recorded_at' => $entry->recorded_at->toISOString(),
                ])->values(),
            'approvals' => ControlledRevisionApproval::query()->whereIn('revision_id', $model->revisions()->select('id'))->orderBy('id')
                ->get(['id', 'revision_id', 'actor_id', 'decision', 'document_version', 'comments', 'snapshot', 'recorded_at'])]);
    }

    public function store(ControlledDocumentRequest $request, ManageControlledDocuments $manager): ControlledDocumentResource
    {
        return new ControlledDocumentResource($manager->save($request->user(), $request->documentScope(), $request->documentData()));
    }

    public function update(ControlledDocumentRequest $request, string $record, ManageControlledDocuments $manager): ControlledDocumentResource
    {
        return new ControlledDocumentResource($manager->save($request->user(), $request->documentScope(), $request->documentData(), $record));
    }

    public function register(ControlledDocumentRequest $request, string $record, ManageControlledDocuments $manager): ControlledDocumentResource
    {
        return new ControlledDocumentResource($manager->register($request->user(), $request->documentScope(), $record, $request->documentData()));
    }

    public function revise(ControlledDocumentRequest $request, string $record, ManageControlledDocuments $manager): ControlledDocumentResource
    {
        return new ControlledDocumentResource($manager->revise($request->user(), $request->documentScope(), $record, $request->documentData()));
    }

    public function release(ControlledDocumentRequest $request, string $record, ManageControlledDocuments $manager): ControlledDocumentResource
    {
        return new ControlledDocumentResource($manager->release($request->user(), $request->documentScope(), $record, $request->documentData()));
    }

    public function recordReview(ControlledDocumentRequest $request, string $record, string $revision, ManageControlledDocuments $manager): ControlledDocumentResource
    {
        return new ControlledDocumentResource($manager->recordReview($request->user(), $request->documentScope(), $record, $revision, $request->documentData()));
    }

    public function adjustReviewDate(ControlledDocumentRequest $request, string $record, string $revision, ManageControlledDocuments $manager): ControlledDocumentResource
    {
        return new ControlledDocumentResource($manager->adjustReviewDate($request->user(), $request->documentScope(), $record, $revision, $request->documentData()));
    }

    public function recordApproval(ControlledDocumentRequest $request, string $record, string $revision, ManageControlledDocuments $manager): ControlledDocumentResource
    {
        return new ControlledDocumentResource($manager->recordApproval($request->user(), $request->documentScope(), $record, $revision, $request->documentData()));
    }

    public function changeStatus(ControlledDocumentRequest $request, string $record, ManageControlledDocuments $manager): ControlledDocumentResource
    {
        return new ControlledDocumentResource($manager->changeStatus($request->user(), $request->documentScope(), $record, $request->documentData()));
    }
}
