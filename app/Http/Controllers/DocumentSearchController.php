<?php

namespace App\Http\Controllers;

use App\Authorization\SearchDocuments;
use App\Http\Requests\DocumentSearchRequest;
use App\Http\TableSort;
use App\Models\DocumentSecurityProfile;
use App\Models\DocumentType;
use App\Models\PhysicalCopy;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;

class DocumentSearchController extends Controller
{
    public function lookups(DocumentSearchRequest $request): JsonResponse
    {
        $scope = $request->documentScope();
        $types = DocumentType::query()->where('scope_id', $scope->authorizationScope()->id)->with(['category', 'registers'])->orderBy('name_en')->orderBy('id')->get();

        return response()->json(['data' => $types->map(fn (DocumentType $type): array => $type->only(['id', 'name_en', 'name_lo', 'category_id']) + [
            'category' => $type->category->only(['id', 'name_en', 'name_lo']),
            'registers' => $type->registers->pluck('register_key'),
        ])])->header('Cache-Control', 'private, no-store');
    }

    public function index(DocumentSearchRequest $request, SearchDocuments $search): JsonResponse
    {
        $scope = $request->documentScope();
        $query = $search->query($request->user(), $scope, $request->validated());
        $lao = $request->input('language') === 'lo';
        $category = TableSort::localizedText('c.name_en', 'c.name_lo', $lao);
        $type = TableSort::localizedText('t.name_en', 't.name_lo', $lao);
        if (TableSort::apply($query, $request, [
            'register' => 'register',
            'number' => TableSort::identifier("NULLIF(number, '')", $query->getConnection()->getDriverName()),
            'title' => TableSort::localizedText('title_en', 'title_lo', $lao),
            'type' => ["(SELECT {$category} FROM document_types t JOIN document_categories c ON c.id = t.category_id WHERE t.id = results.type_id)",
                "(SELECT {$type} FROM document_types t WHERE t.id = results.type_id)"],
            'document_date' => 'document_date',
            'status' => TableSort::documentStatus('status'),
        ], 'searchValidation')) {
            $query->orderBy('register')->orderBy('id');
        }
        $page = $query->paginate($request->integer('per_page', 10));
        $search->auditResults($request->user(), $scope, $page->getCollection()->pluck('profile_id')->all());
        $types = DocumentType::with('category')->whereIn('id', $page->getCollection()->pluck('type_id'))->get()->keyBy('id');
        $profiles = DocumentSecurityProfile::query()->whereIn('id', $page->getCollection()->pluck('profile_id'))
            ->with(['physicalCopies' => fn (HasMany $query): HasMany => $query->whereIn('id', $search->physicalQuery($request->validated())->select('pc.id'))
                ->with(['location', 'custodian', 'revision'])->orderBy('identifier')->orderBy('id')->limit(3)])->get()->keyBy('id');
        $rows = $page->getCollection()->map(function (object $row) use ($scope, $types, $profiles): array {
            $type = $types[$row->type_id];
            $route = $row->register === 'controlled' ? 'controlled-documents' : $row->register;

            $values = (array) $row;
            unset($values['profile_id'], $values['current_revision_id']);
            $values['document_date'] = $row->document_date ? Carbon::parse($row->document_date)->format('Y-m-d') : null;
            $values['created_at'] = Carbon::parse($row->created_at, 'UTC')->toISOString();

            return $values + ['physical_copies' => $profiles[$row->profile_id]->physicalCopies->map(fn (PhysicalCopy $copy): array => [
                'revision' => $copy->revision?->identifier(), 'revision_status' => $copy->revision ? ($copy->revision->released_at === null ? 'draft' : ($copy->revision_id === $row->current_revision_id ? $row->status : 'superseded')) : null,
                'identifier' => $copy->identifier, 'kind' => $copy->kind, 'revision_id' => $copy->revision_id, 'status' => $copy->status, 'location' => $copy->location->label(), 'custodian' => $copy->custodian?->name,
            ])] + ['key' => $row->register.':'.$row->id, 'type' => $type->only(['id', 'name_en', 'name_lo']), 'category' => $type->category->only(['id', 'name_en', 'name_lo']),
                'detail_url' => route('dcms.'.$route, ['unit' => $scope->siteId.':'.($scope->departmentId ?? 'site'), 'record' => $row->id], false)];
        });

        return response()->json(['data' => $rows, 'meta' => ['total' => $page->total(), 'current_page' => $page->currentPage(), 'per_page' => $page->perPage()]])->header('Cache-Control', 'private, no-store');
    }
}
