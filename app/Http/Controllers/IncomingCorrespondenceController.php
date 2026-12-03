<?php

namespace App\Http\Controllers;

use App\Authorization\CorrespondenceContexts;
use App\Authorization\DocumentApprovals;
use App\Authorization\DocumentRetention;
use App\Authorization\ManageIncomingCorrespondence;
use App\Authorization\ManageIncomingOperations;
use App\CorrespondenceReport;
use App\Http\Requests\IncomingCorrespondenceRequest;
use App\Http\Resources\IncomingCorrespondenceResource;
use App\Http\TableSort;
use App\Models\DocumentType;
use App\Models\IncomingCorrespondence;
use App\Models\IncomingCorrespondenceAudit;
use App\Models\RegisterConfiguration;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class IncomingCorrespondenceController extends Controller
{
    public function contexts(Request $request, CorrespondenceContexts $contexts): JsonResponse
    {
        return response()->json(['data' => $contexts->forUser($request->user())]);
    }

    public function index(IncomingCorrespondenceRequest $request, ManageIncomingCorrespondence $incoming): JsonResponse
    {
        $page = $request->integer('page', 1);
        $perPage = $request->integer('per_page', 10);
        $paginator = $this->filtered($request, $incoming)->paginate($perPage, ['*'], 'page', $page);
        $rows = [];
        foreach ($paginator->items() as $record) {
            abort_unless($incoming->canRead($request->user(), $record), 404);
            $rows[] = $record;
        }

        return response()->json(['data' => IncomingCorrespondenceResource::collection($rows), 'meta' => ['total' => $paginator->total(), 'current_page' => $paginator->currentPage(), 'per_page' => $paginator->perPage()]]);
    }

    public function lookups(IncomingCorrespondenceRequest $request): JsonResponse
    {
        $scope = $request->documentScope()->authorizationScope();
        $register = RegisterConfiguration::query()->where('scope_id', $scope->id)->where('register_key', 'incoming')->first();
        $types = DocumentType::query()->where('scope_id', $scope->id)->with('category')->get()
            ->filter(fn (DocumentType $type): bool => $register && $type->effectiveFor($register))
            ->map(fn (DocumentType $type): array => $type->only(['id', 'name_en', 'name_lo', 'category_id']) + ['category' => $type->category->only(['id', 'name_en', 'name_lo'])])->values();

        return response()->json(['data' => $types]);
    }

    public function show(IncomingCorrespondenceRequest $request, string $record, ManageIncomingCorrespondence $incoming, ManageIncomingOperations $operations): JsonResponse
    {
        $model = $incoming->find($request->user(), $request->documentScope(), $record);

        return response()->json(['data' => new IncomingCorrespondenceResource($model), 'retention' => DocumentRetention::summarize($model),
            'approval_execution' => app(DocumentApprovals::class)->panel($request->user(), $model), 'audits' => IncomingCorrespondenceAudit::query()->where('correspondence_id', $model->id)->orderBy('id')->get(['id', 'actor_id', 'action', 'changed_fields', 'created_at'])] + $operations->details($request->user(), $model));
    }

    /** @return Builder<IncomingCorrespondence> */
    private function filtered(IncomingCorrespondenceRequest $request, ManageIncomingCorrespondence $incoming): Builder
    {
        $contexts = $incoming->authorizedListingContexts(
            $request->user(),
            $request->integer('company_id'),
            $request->integer('site_id'),
            $request->filled('department_id') ? $request->integer('department_id') : null,
            $request->boolean('all_departments')
        );
        $query = $incoming->listingQuery($request->user(), $contexts);
        if ($request->filled('search')) {
            $search = '%'.$request->input('search').'%';
            $query->where(fn (Builder $query): Builder => $query->where('incoming_correspondences.subject', 'like', $search)->orWhere('incoming_correspondences.sender_organization', 'like', $search)->orWhere('incoming_correspondences.internal_number', 'like', $search)->orWhere('incoming_correspondences.external_reference', 'like', $search));
        }
        if ($request->filled('type_id')) {
            $query->where('incoming_correspondences.type_id', $request->integer('type_id'));
        }
        if ($request->filled('filter_channel')) {
            $query->where('incoming_correspondences.channel', $request->input('filter_channel'));
        }
        if ($request->filled('filter_status')) {
            $status = $request->input('filter_status');
            if ($status === 'draft') {
                $query->where('incoming_correspondences.status', 'draft');
            } else {
                $query->where('incoming_correspondences.status', 'registered')->where(fn (Builder $query): Builder => $query->whereHas('operation', fn (Builder $query): Builder => $query->where('status', $status))
                    ->when($status === 'received', fn (Builder $query): Builder => $query->orWhereDoesntHave('operation')));
            }
        }
        if ($request->filled('filter_due')) {
            $query->whereHas('operation', fn (Builder $query): Builder => $query->where('status', '<>', 'closed')->whereDate('due_date', $request->input('filter_due') === 'today' ? '=' : '<', today()));
        }
        if ($request->filled('filter_response')) {
            $query->whereHas('operation', fn (Builder $query): Builder => $query->where('response_required', true)->when($request->input('filter_response') === 'pending', fn (Builder $query): Builder => $query->whereNull('response_completed_at'), fn (Builder $query): Builder => $query->whereNotNull('response_completed_at')));
        }

        $status = "CASE WHEN incoming_correspondences.status = 'draft' THEN 'draft' ELSE COALESCE((SELECT status FROM incoming_correspondence_operations WHERE correspondence_id = incoming_correspondences.id), 'received') END";
        TableSort::apply($query, $request, [
            'internal_number' => "NULLIF(incoming_correspondences.internal_number, '')",
            'subject' => "NULLIF(incoming_correspondences.subject, '')",
            'department' => TableSort::departmentName('incoming_correspondences', $request->input('language') === 'lo'),
            'sender_organization' => "NULLIF(incoming_correspondences.sender_organization, '')",
            'received_date' => 'incoming_correspondences.received_date',
            'due_label' => '(SELECT due_date FROM incoming_correspondence_operations WHERE correspondence_id = incoming_correspondences.id)',
            'status_label' => TableSort::documentStatus('('.$status.')'),
        ], 'incomingValidation');

        return $query->orderByDesc('incoming_correspondences.id');
    }

    public function export(IncomingCorrespondenceRequest $request, ManageIncomingCorrespondence $manager, CorrespondenceReport $report): Response
    {
        $records = $this->filtered($request, $manager)->lazy()->filter(fn (IncomingCorrespondence $record): bool => $manager->canRead($request->user(), $record));

        return $report->register($request, 'incoming', $records);
    }

    public function detailPdf(IncomingCorrespondenceRequest $request, string $record, ManageIncomingCorrespondence $manager, ManageIncomingOperations $operations, CorrespondenceReport $report): Response
    {
        $model = $manager->find($request->user(), $request->documentScope(), $record);
        $model->loadMissing(['type.category', 'operation']);
        $details = $operations->details($request->user(), $model);
        $audits = IncomingCorrespondenceAudit::query()->where('correspondence_id', $model->id)->orderBy('id')->get();

        return $report->detail($request, 'incoming', (new IncomingCorrespondenceResource($model))->resolve($request), $details, $audits);
    }

    public function store(IncomingCorrespondenceRequest $request, ManageIncomingCorrespondence $incoming): IncomingCorrespondenceResource
    {
        return new IncomingCorrespondenceResource($incoming->save($request->user(), $request->documentScope(), $request->except(['company_id', 'site_id', 'department_id'])));
    }

    public function update(IncomingCorrespondenceRequest $request, string $record, ManageIncomingCorrespondence $incoming): IncomingCorrespondenceResource
    {
        return new IncomingCorrespondenceResource($incoming->save($request->user(), $request->documentScope(), $request->except(['company_id', 'site_id', 'department_id']), $record));
    }

    public function register(IncomingCorrespondenceRequest $request, string $record, ManageIncomingCorrespondence $incoming): IncomingCorrespondenceResource
    {
        return new IncomingCorrespondenceResource($incoming->register($request->user(), $request->documentScope(), $record));
    }
}
