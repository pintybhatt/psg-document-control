<?php

namespace App\Http\Controllers;

use App\Authorization\TemplateCatalogue;
use App\Http\Requests\TemplateCatalogueRequest;
use App\Http\Resources\DocumentTemplateResource;
use App\Http\TableSort;
use App\Models\DocumentTemplate;
use App\Models\DocumentTemplateAudit;
use App\Models\StorageEvent;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class TemplateCatalogueController extends Controller
{
    public function contexts(Request $request, TemplateCatalogue $catalogue): JsonResponse
    {
        return response()->json([
            'data' => $catalogue->contexts($request->user()),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function index(TemplateCatalogueRequest $request, TemplateCatalogue $catalogue): JsonResponse
    {
        $scope = $request->scopeContext();
        $catalogue->authorize($request->user(), $scope);
        $page = max(1, $request->integer('page', 1));
        $perPage = min(50, max(1, $request->integer('per_page', 10)));
        $statusFilter = $request->input('status');
        $search = mb_strtolower(trim($request->string('q')->toString()));
        $rows = [];
        $total = 0;
        $canManage = $catalogue->canManage($request->user(), $scope);
        $query = $catalogue->query($scope)
            ->when(! $canManage, fn (Builder $builder): Builder => $builder->whereHas('publication'));
        $driver = $query->getQuery()->getConnection()->getDriverName();
        $codeSql = '(SELECT d.document_code FROM attachment_versions v JOIN document_attachments a ON a.id = v.attachment_id JOIN controlled_revisions r ON r.id = a.revision_id JOIN controlled_documents d ON d.id = r.document_id WHERE v.id = document_templates.attachment_version_id)';
        $currentPublishedSql = "EXISTS (SELECT 1 FROM document_template_publications p WHERE p.template_id = document_templates.id AND NOT EXISTS (SELECT 1 FROM document_template_publications next_p WHERE next_p.supersedes_publication_id = p.id) AND (p.template_file_id IS NOT NULL OR EXISTS (SELECT 1 FROM attachment_versions v JOIN document_attachments a ON a.id = v.attachment_id JOIN controlled_revisions r ON r.id = a.revision_id JOIN controlled_documents d ON d.id = r.document_id WHERE v.id = p.attachment_version_id AND d.status = 'current' AND d.current_revision_id = r.id)))";
        TableSort::apply($query, $request, [
            'code' => TableSort::identifier("NULLIF({$codeSql}, '')", $driver),
            'name' => TableSort::localizedText('name_en', 'name_lo', $request->input('language') === 'lo'),
            'purpose' => "NULLIF(purpose, '')",
            'state' => "CASE WHEN status = 'retired' THEN 3 WHEN {$currentPublishedSql} THEN 0 WHEN EXISTS (SELECT 1 FROM document_template_publications WHERE template_id = document_templates.id) THEN 1 ELSE 2 END",
            'published_at' => '(SELECT published_at FROM document_template_publications WHERE template_id = document_templates.id)',
        ]);
        foreach ($query->orderByDesc('id')->lazy() as $template) {
            if (! $catalogue->visible($request->user(), $scope, $template)) {
                continue;
            }
            if ($template->attachment_version_id !== null) {
                $sourceMetadata = $catalogue->attachSourceMetadata($request->user(), $scope, $template);
                if ($sourceMetadata === null) {
                    continue;
                }
            } else {
                $sourceMetadata = $catalogue->attachSourceMetadata($request->user(), $scope, $template);
            }

            if (! $this->matchesFilters($template, $sourceMetadata, $statusFilter, $search)) {
                continue;
            }

            if ($total >= ($page - 1) * $perPage && count($rows) < $perPage) {
                $rows[] = $template;
            }
            $total++;
        }

        return response()->json(['data' => DocumentTemplateResource::collection($rows), 'meta' => ['total' => $total], 'publication_enabled' => true])->header('Cache-Control', 'private, no-store');
    }

    public function sources(TemplateCatalogueRequest $request, TemplateCatalogue $catalogue): JsonResponse
    {
        return response()->json(['data' => $catalogue->sources($request->user(), $request->scopeContext(), $request->string('q')->toString())])->header('Cache-Control', 'private, no-store');
    }

    public function show(TemplateCatalogueRequest $request, string $template, TemplateCatalogue $catalogue): JsonResponse
    {
        $scope = $request->scopeContext();
        $catalogue->authorize($request->user(), $scope);
        $record = $catalogue->find($request->user(), $scope, $template);
        $catalogue->attachSourceMetadata($request->user(), $scope, $record);
        $versions = $catalogue->versionHistory($request->user(), $scope, $record);

        $history = DocumentTemplateAudit::query()->where('template_id', $record->id)->orderBy('id')->get(['id', 'actor_id', 'action', 'snapshot', 'reason', 'created_at'])
            ->map(fn (DocumentTemplateAudit $entry): array => $entry->toArray() + ['key' => ($entry->action === 'created' ? '0:' : '3:').'catalogue:'.$entry->id]);
        if ($publication = $record->publication) {
            $history->push(['id' => $publication->id, 'key' => '1:publication:'.$publication->id, 'actor_id' => $publication->published_by, 'action' => 'published',
                'snapshot' => $publication->snapshot, 'reason' => $publication->reason, 'created_at' => $publication->published_at->toISOString()]);
        }
        $storageEvents = StorageEvent::query()
            ->where('after->template_id', $record->id)
            ->whereIn('action', ['attachment.download', 'template.download', 'attachment.preview', 'template.preview', 'template.updated', 'template.file_uploaded'])
            ->orderBy('id')
            ->get();
        foreach ($storageEvents as $entry) {
            $action = match ($entry->action) {
                'attachment.download', 'template.download' => 'downloaded',
                'attachment.preview', 'template.preview' => 'previewed',
                'template.updated' => 'updated',
                'template.file_uploaded' => 'file_uploaded',
                default => $entry->action,
            };
            $prefix = match ($action) {
                'downloaded' => '2:download:',
                'previewed' => '2:preview:',
                'updated' => '0:updated:',
                'file_uploaded' => '0:file:',
                default => '2:event:',
            };
            $history->push([
                'id' => $entry->id,
                'key' => $prefix.$entry->id,
                'actor_id' => $entry->actor_id,
                'action' => $action,
                'snapshot' => $entry->after,
                'reason' => null,
                'created_at' => $entry->created_at->toISOString(),
            ]);
        }

        return response()->json([
            'data' => new DocumentTemplateResource($record),
            'versions' => DocumentTemplateResource::collection($versions),
            'history' => $history->sortBy(['created_at', 'key'])->values(),
            'publication_enabled' => true,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function store(TemplateCatalogueRequest $request, TemplateCatalogue $catalogue): DocumentTemplateResource
    {
        $scope = $request->scopeContext();
        $record = $catalogue->create($request->user(), $scope, $request->catalogueData(), $request->file('file'));
        $catalogue->attachSourceMetadata($request->user(), $scope, $record);

        return new DocumentTemplateResource($record);
    }

    public function update(TemplateCatalogueRequest $request, string $template, TemplateCatalogue $catalogue): DocumentTemplateResource
    {
        $scope = $request->scopeContext();
        $record = $catalogue->update($request->user(), $scope, $template, $request->catalogueData(), $request->file('file'));
        $catalogue->attachSourceMetadata($request->user(), $scope, $record);

        return new DocumentTemplateResource($record);
    }

    public function createReplacement(TemplateCatalogueRequest $request, string $template, TemplateCatalogue $catalogue): DocumentTemplateResource
    {
        $scope = $request->scopeContext();
        $record = $catalogue->createReplacement($request->user(), $scope, $template, $request->catalogueData(), $request->file('file'));
        $catalogue->attachSourceMetadata($request->user(), $scope, $record);

        return new DocumentTemplateResource($record);
    }

    public function retire(TemplateCatalogueRequest $request, string $template, TemplateCatalogue $catalogue): DocumentTemplateResource
    {
        $scope = $request->scopeContext();
        $record = $catalogue->retire($request->user(), $scope, $template, $request->catalogueData());
        $catalogue->attachSourceMetadata($request->user(), $scope, $record);

        return new DocumentTemplateResource($record);
    }

    public function publish(TemplateCatalogueRequest $request, string $template, TemplateCatalogue $catalogue): DocumentTemplateResource
    {
        $scope = $request->scopeContext();
        $record = $catalogue->publish($request->user(), $scope, $template, $request->catalogueData());
        $catalogue->attachSourceMetadata($request->user(), $scope, $record);

        return new DocumentTemplateResource($record);
    }

    public function preview(TemplateCatalogueRequest $request, string $template, TemplateCatalogue $catalogue): StreamedResponse
    {
        return $catalogue->preview($request->user(), $request->scopeContext(), $template);
    }

    public function download(TemplateCatalogueRequest $request, string $template, TemplateCatalogue $catalogue): StreamedResponse
    {
        return $catalogue->download($request->user(), $request->scopeContext(), $template);
    }

    /** @param array<string, mixed>|null $sourceMetadata */
    private function matchesFilters(DocumentTemplate $template, ?array $sourceMetadata, ?string $statusFilter, string $search): bool
    {
        $status = $template->catalogueStatus();
        $isCurrentSource = is_array($sourceMetadata) && ($sourceMetadata['is_current_source'] ?? false) === true;

        if ($statusFilter !== null && $statusFilter !== '') {
            $matchesStatus = match ($statusFilter) {
                'current' => $status === 'published' && $isCurrentSource,
                'published' => $status === 'published',
                'superseded' => $status === 'published' && ! $isCurrentSource,
                'inactive' => $status === 'inactive',
                'retired' => $status === 'retired',
                default => true,
            };
            if (! $matchesStatus) {
                return false;
            }
        }

        if ($search === '') {
            return true;
        }

        $haystack = array_filter([
            $template->name_en,
            $template->name_lo,
            $template->purpose,
            'V'.max(1, (int) ($template->version_number ?: 1)),
            $sourceMetadata['document_code'] ?? null,
            $sourceMetadata['display_identifier'] ?? null,
            $sourceMetadata['original_name'] ?? null,
            $sourceMetadata['format'] ?? null,
            $sourceMetadata['document_type']['name_en'] ?? null,
            $sourceMetadata['document_type']['name_lo'] ?? null,
            $sourceMetadata['document_category']['name_en'] ?? null,
            $sourceMetadata['document_category']['name_lo'] ?? null,
        ], fn (mixed $value): bool => is_string($value) && $value !== '');

        foreach ($haystack as $value) {
            if (str_contains(mb_strtolower($value), $search)) {
                return true;
            }
        }

        return false;
    }
}
