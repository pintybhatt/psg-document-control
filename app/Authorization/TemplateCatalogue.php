<?php

namespace App\Authorization;

use App\Models\AttachmentVersion;
use App\Models\AuthorizationScope;
use App\Models\ControlledDocument;
use App\Models\ControlledRevision;
use App\Models\DocumentSecurityProfile;
use App\Models\DocumentTemplate;
use App\Models\DocumentTemplateAudit;
use App\Models\DocumentTemplateFile;
use App\Models\DocumentTemplatePublication;
use App\Models\DocumentType;
use App\Models\Site;
use App\Models\StorageEvent;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class TemplateCatalogue
{
    /** @var array<string, string> */
    public const SUPPORTED_FORMATS = [
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'doc' => 'application/msword',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'xls' => 'application/vnd.ms-excel',
        'pdf' => 'application/pdf',
    ];

    public function __construct(private AccessControl $roles, private DocumentAccess $documents) {}

    public function hasReadMembership(User $actor, AuthorizationScope $scope): bool
    {
        $scope = AuthorizationScope::context($scope->scope_type, $scope->company_id, $scope->site_id);
        if ($scope->scope_type !== 'site' || ! $scope->isActive()) {
            return false;
        }

        return app(MembershipAccess::class)->effectiveQuery()
            ->where('user_id', $actor->id)
            ->where('company_id', $scope->company_id)
            ->where(function (Builder $query) use ($scope): void {
                $query
                    ->where(fn (Builder $company): Builder => $company->where('membership_type', 'company')->whereNull('site_id')->whereNull('department_id'))
                    ->orWhere(fn (Builder $site): Builder => $site->where('membership_type', 'site')->where('site_id', $scope->site_id)->whereNull('department_id'))
                    ->orWhere(fn (Builder $department): Builder => $department->where('membership_type', 'department')->where('site_id', $scope->site_id)->whereNotNull('department_id'));
            })
            ->exists();
    }

    /** @return list<array<string, mixed>> */
    public function contexts(User $actor): array
    {
        $contexts = [];

        $sites = Site::query()
            ->where('active', true)
            ->whereHas('company', fn ($query) => $query->where('active', true))
            ->with('company')
            ->orderBy('company_id')
            ->orderBy('id')
            ->get();

        foreach ($sites as $site) {
            $scope = AuthorizationScope::context('site', $site->company_id, $site->id);

            if (! $this->canRead($actor, $scope)) {
                continue;
            }

            $canManage = $this->canManage($actor, $scope);
            $canPublish = $this->canPublish($actor, $scope);

            $permissions = ['templates.view'];

            if ($canManage) {
                $permissions[] = 'templates.manage';
            }

            if ($canPublish) {
                $permissions[] = 'templates.publish';
            }

            $contexts[] = [
                'key' => $scope->scope_key,
                'scope_key' => $scope->scope_key,
                'department_id' => null,
                'scope_type' => 'site',
                'company_id' => $site->company_id,
                'site_id' => $site->id,
                'company' => $site->company->only(['name_en', 'name_lo']),
                'site' => $site->only(['name_en', 'name_lo']),
                'permissions' => $permissions,
                'can_access_templates' => true,
                'can_manage_templates' => $canManage,
                'can_publish_templates' => $canPublish,
            ];
        }

        return $contexts;
    }

    public function canRead(User $actor, AuthorizationScope $scope): bool
    {
        $scope = AuthorizationScope::context($scope->scope_type, $scope->company_id, $scope->site_id);
        if ($scope->scope_type !== 'site' || ! $scope->isActive()) {
            return false;
        }
        if (! in_array('templates.view', $this->roles->grantedPermissions($actor, $scope), true)) {
            return false;
        }

        return $this->roles->isSystemAdministrator($actor) || $this->hasReadMembership($actor, $scope);
    }

    public function canManage(User $actor, AuthorizationScope $scope): bool
    {
        $scope = AuthorizationScope::context($scope->scope_type, $scope->company_id, $scope->site_id);
        if ($scope->scope_type !== 'site' || ! $scope->isActive()) {
            return false;
        }

        return $this->roles->allows($actor, 'templates.view', $scope)
            && $this->roles->allows($actor, 'templates.manage', $scope)
            && ($this->roles->isSystemAdministrator($actor) || app(MembershipAccess::class)->matches($actor, $scope));
    }

    public function canPublish(User $actor, AuthorizationScope $scope): bool
    {
        $scope = AuthorizationScope::context($scope->scope_type, $scope->company_id, $scope->site_id);

        return $this->canManage($actor, $scope)
            && $this->roles->allows($actor, 'templates.publish', $scope);
    }

    public function authorize(User $actor, AuthorizationScope $scope, bool $write = false): void
    {
        abort_unless($write ? $this->canManage($actor, $scope) : $this->canRead($actor, $scope), 403, 'rbacForbidden');
    }

    /** @return array<string, mixed> */
    public static function creationRules(): array
    {
        return [
            'name_en' => ['required', 'string', 'max:255'],
            'name_lo' => ['required', 'string', 'max:255'],
            'description_en' => ['nullable', 'string', 'max:2000'],
            'description_lo' => ['nullable', 'string', 'max:2000'],
            'purpose' => ['required', 'string', 'max:100'],
            'attachment_version_id' => ['nullable', 'uuid'],
            'file' => ['nullable', 'file'],
        ];
    }

    /** @return array<string, mixed> */
    public static function updateRules(): array
    {
        return [
            'name_en' => ['sometimes', 'required', 'string', 'max:255'],
            'name_lo' => ['sometimes', 'required', 'string', 'max:255'],
            'description_en' => ['nullable', 'string', 'max:2000'],
            'description_lo' => ['nullable', 'string', 'max:2000'],
            'purpose' => ['sometimes', 'required', 'string', 'max:100'],
            'attachment_version_id' => ['nullable', 'uuid'],
            'file' => ['nullable', 'file'],
            'clear_file' => ['sometimes', 'boolean'],
        ];
    }

    /** @return array<string, mixed> */
    public static function replacementRules(): array
    {
        return [
            'name_en' => ['sometimes', 'required', 'string', 'max:255'],
            'name_lo' => ['sometimes', 'required', 'string', 'max:255'],
            'description_en' => ['nullable', 'string', 'max:2000'],
            'description_lo' => ['nullable', 'string', 'max:2000'],
            'purpose' => ['sometimes', 'required', 'string', 'max:100'],
            'attachment_version_id' => ['nullable', 'uuid'],
            'file' => ['nullable', 'file'],
        ];
    }

    /** @return Builder<DocumentTemplate> */
    public function query(AuthorizationScope $scope): Builder
    {
        $scope = AuthorizationScope::context($scope->scope_type, $scope->company_id, $scope->site_id);

        return DocumentTemplate::query()
            ->where('scope_id', $scope->id)
            ->with(['publication.supersededBy', 'templateFile']);
    }

    /** @return Builder<AttachmentVersion> */
    private function sourceQuery(AuthorizationScope $scope): Builder
    {
        $scope = AuthorizationScope::context($scope->scope_type, $scope->company_id, $scope->site_id);

        return AttachmentVersion::query()->join('document_attachments as a', 'a.id', '=', 'attachment_versions.attachment_id')
            ->join('controlled_revisions as r', 'r.id', '=', 'a.revision_id')->join('controlled_documents as d', 'd.id', '=', 'r.document_id')
            ->whereColumn('a.profile_id', 'd.profile_id')->where('d.scope_id', $scope->id)->whereNotNull('r.released_at')
            ->where(function (Builder $query): void {
                foreach (self::SUPPORTED_FORMATS as $extension => $mimeType) {
                    $query->orWhere(function (Builder $format) use ($extension, $mimeType): void {
                        $format->where('attachment_versions.mime_type', $mimeType)
                            ->whereRaw('LOWER(attachment_versions.original_name) LIKE ?', ['%.'.$extension]);
                    });
                }
            })
            ->select([
                'attachment_versions.*',
                'a.profile_id',
                'd.document_code',
                'd.status as source_document_status',
                'd.current_revision_id as source_current_revision_id',
                'd.type_id as source_type_id',
                'r.revision_number',
                'r.id as source_revision_id',
            ]);
    }

    private function canUseSource(User $actor, AttachmentVersion $version): bool
    {
        $profile = DocumentSecurityProfile::query()->find($version->profile_id);
        $descriptor = $profile ? DocumentSecurityDescriptor::fromProfile($profile) : null;

        return $this->documents->allows($actor, $descriptor, DocumentOperation::Metadata, allowAdministratorBypass: false)
            && $this->documents->allows($actor, $descriptor, DocumentOperation::Download, allowAdministratorBypass: false);
    }

    private function canPreviewSource(User $actor, AttachmentVersion $version): bool
    {
        $profile = DocumentSecurityProfile::query()->find($version->profile_id);
        $descriptor = $profile ? DocumentSecurityDescriptor::fromProfile($profile) : null;

        return $this->documents->allows($actor, $descriptor, DocumentOperation::Metadata, allowAdministratorBypass: false)
            && $this->documents->allows($actor, $descriptor, DocumentOperation::Preview, allowAdministratorBypass: false);
    }

    public function authorizedSource(User $actor, AuthorizationScope $scope, DocumentTemplate $template): ?AttachmentVersion
    {
        if ($template->attachment_version_id === null) {
            return null;
        }
        $source = $this->sourceQuery($scope)->whereKey($template->attachment_version_id)->first();

        return $source !== null && $this->canUseSource($actor, $source) ? $source : null;
    }

    public function visible(User $actor, AuthorizationScope $scope, DocumentTemplate $template): bool
    {
        $publication = $template->relationLoaded('publication')
            ? $template->publication
            : $template->publication()->first();
        if ($publication === null && ! $this->canManage($actor, $scope)) {
            return false;
        }

        if ($template->attachment_version_id !== null) {
            return $this->authorizedSource($actor, $scope, $template) !== null;
        }

        if ($template->template_file_id !== null) {
            $scope = AuthorizationScope::context($scope->scope_type, $scope->company_id, $scope->site_id);

            return DocumentTemplateFile::query()
                ->whereKey($template->template_file_id)
                ->where('scope_id', $scope->id)
                ->exists();
        }

        return true;
    }

    public function isSupersededByReplacement(DocumentTemplate $template): bool
    {
        $publication = $template->publication;
        if ($publication === null) {
            return false;
        }

        if ($publication->relationLoaded('supersededBy')) {
            return $publication->supersededBy !== null;
        }

        return DocumentTemplatePublication::query()
            ->where('supersedes_publication_id', $publication->id)
            ->exists();
    }

    /**
     * Hydrate authorized source metadata onto a visible template for API serialization.
     *
     * @return array<string, mixed>|null
     */
    public function attachSourceMetadata(User $actor, AuthorizationScope $scope, DocumentTemplate $template): ?array
    {
        $scope = AuthorizationScope::context($scope->scope_type, $scope->company_id, $scope->site_id);
        $canManage = $this->canManage($actor, $scope);
        $canPreviewTemplateState = $template->status === 'inactive'
            && ($template->publication !== null || $canManage);
        $supersededByReplacement = $this->isSupersededByReplacement($template);
        $pendingReplacementId = $canManage && $template->catalogueStatus() === 'published' && ! $supersededByReplacement
            ? DocumentTemplate::query()
                ->where('scope_id', $template->scope_id)
                ->where('replaces_template_id', $template->id)
                ->where('status', 'inactive')
                ->whereDoesntHave('publication')
                ->value('id')
            : null;
        $template->setAttribute('pending_replacement_id', $pendingReplacementId !== null ? (int) $pendingReplacementId : null);

        if ($template->template_file_id !== null) {
            $file = $template->relationLoaded('templateFile')
                ? $template->templateFile
                : DocumentTemplateFile::query()->whereKey($template->template_file_id)->where('scope_id', $template->scope_id)->first();
            if ($file === null || (int) $file->scope_id !== (int) $template->scope_id) {
                $template->setAttribute('source_metadata', null);
                $template->setAttribute('can_preview', false);

                return null;
            }
            $extension = strtolower(pathinfo($file->original_name, PATHINFO_EXTENSION));
            $versionLabel = 'V'.max(1, (int) ($template->version_number ?: 1));
            $metadata = [
                'source_type' => 'direct',
                'document_code' => null,
                'revision' => $versionLabel,
                'display_identifier' => null,
                'file_version' => max(1, (int) ($template->version_number ?: 1)),
                'original_name' => $file->original_name,
                'format' => strtoupper($extension),
                'mime_type' => $file->mime_type,
                'size' => (int) $file->size,
                'document_status' => null,
                'is_current_source' => ! $supersededByReplacement,
                'superseded_by_replacement' => $supersededByReplacement,
                'document_type' => null,
                'document_category' => null,
                'download_filename' => DocumentFilename::forDirectTemplate($template, $file),
            ];
            $template->setAttribute('source_metadata', $metadata);
            $template->setAttribute('can_preview', $canPreviewTemplateState && $file->mime_type === 'application/pdf');

            return $metadata;
        }

        if ($template->attachment_version_id === null) {
            $template->setAttribute('source_metadata', null);
            $template->setAttribute('can_preview', false);

            return null;
        }

        $source = $this->authorizedSource($actor, $scope, $template);
        if ($source === null) {
            $template->setAttribute('source_metadata', null);
            $template->setAttribute('can_preview', false);

            return null;
        }

        $revision = new ControlledRevision(['revision_number' => (int) $source->revision_number]);
        $type = $source->source_type_id ? DocumentType::query()->with('category')->find($source->source_type_id) : null;
        $isCurrentControlledSource = $source->source_document_status === 'current'
            && (int) $source->source_current_revision_id === (int) $source->source_revision_id;
        $extension = strtolower(pathinfo($source->original_name, PATHINFO_EXTENSION));

        $metadata = [
            'source_type' => 'controlled',
            'document_code' => $source->document_code,
            'revision' => $revision->identifier(),
            'display_identifier' => is_string($source->document_code) ? ($revision->displayIdentifier($source->document_code) ?? $source->document_code.'-'.$revision->identifier()) : null,
            'file_version' => (int) $source->version,
            'original_name' => $source->original_name,
            'format' => strtoupper($extension),
            'mime_type' => $source->mime_type,
            'size' => (int) $source->size,
            'document_status' => $source->source_document_status,
            'is_current_source' => $isCurrentControlledSource && ! $supersededByReplacement,
            'superseded_by_replacement' => $supersededByReplacement,
            'document_type' => $type?->only(['id', 'code', 'name_en', 'name_lo']),
            'document_category' => $type?->category?->only(['id', 'code', 'name_en', 'name_lo']),
            'download_filename' => DocumentFilename::forTemplate($template, $source),
        ];

        $template->setAttribute('source_metadata', $metadata);
        $template->setAttribute('can_preview', $canPreviewTemplateState && $source->mime_type === 'application/pdf' && $this->canPreviewSource($actor, $source));

        return $metadata;
    }

    public function find(User $actor, AuthorizationScope $scope, string $id, bool $lock = false): DocumentTemplate
    {
        $this->authorize($actor, $scope);
        $template = $this->query($scope)->when($lock, fn (Builder $query): Builder => $query->lockForUpdate())->findOrFail($id);
        if ($lock) {
            $publication = DocumentTemplatePublication::query()->where('template_id', $template->id)->lockForUpdate()->first();
            if ($publication !== null) {
                $publication->setRelation('supersededBy', DocumentTemplatePublication::query()->where('supersedes_publication_id', $publication->id)->first());
            }
            $template->setRelation('publication', $publication);
        }
        abort_unless($this->visible($actor, $scope, $template), 404);

        return $template;
    }

    /** @return list<DocumentTemplate> */
    public function versionHistory(User $actor, AuthorizationScope $scope, DocumentTemplate $template): array
    {
        $root = $template;
        $visited = [$root->id => true];
        while ($root->replaces_template_id !== null && ! isset($visited[$root->replaces_template_id])) {
            $parent = $this->query($scope)->find($root->replaces_template_id);
            if ($parent === null) {
                break;
            }
            $root = $parent;
            $visited[$root->id] = true;
        }

        $chain = [$root];
        $frontier = [$root->id];
        $seen = [$root->id => true];
        while ($frontier !== []) {
            $children = $this->query($scope)
                ->whereIn('replaces_template_id', $frontier)
                ->orderBy('version_number')
                ->orderBy('id')
                ->get();
            $frontier = [];
            foreach ($children as $child) {
                if (! isset($seen[$child->id])) {
                    $seen[$child->id] = true;
                    $chain[] = $child;
                    $frontier[] = $child->id;
                }
            }
        }

        $visible = [];
        foreach ($chain as $item) {
            if (! $this->visible($actor, $scope, $item)) {
                continue;
            }
            if ($item->attachment_version_id !== null) {
                if ($this->attachSourceMetadata($actor, $scope, $item) === null) {
                    continue;
                }
            } else {
                $this->attachSourceMetadata($actor, $scope, $item);
            }
            $visible[] = $item;
        }

        usort($visible, fn (DocumentTemplate $a, DocumentTemplate $b): int => [$b->version_number, $b->id] <=> [$a->version_number, $a->id]);

        return $visible;
    }

    /** @return list<array<string, mixed>> */
    public function sources(User $actor, AuthorizationScope $scope, string $search): array
    {
        $this->authorize($actor, $scope, true);
        if (trim($search) === '') {
            return [];
        }
        $rows = [];
        foreach ($this->sourceQuery($scope)->where(fn (Builder $query): Builder => $query->where('d.document_code', 'like', '%'.$search.'%')
            ->orWhere('attachment_versions.original_name', 'like', '%'.$search.'%'))->orderByDesc('attachment_versions.created_at')->orderBy('attachment_versions.id')->lazy() as $source) {
            if ($this->canUseSource($actor, $source)) {
                $extension = strtolower(pathinfo($source->original_name, PATHINFO_EXTENSION));
                $rows[] = $source->only(['id', 'original_name', 'version', 'document_code']) + [
                    'revision' => ControlledRevision::formatIdentifier((int) $source->revision_number),
                    'format' => strtoupper($extension),
                    'is_current_source' => $source->source_document_status === 'current'
                        && (int) $source->source_current_revision_id === (int) $source->source_revision_id,
                ];
                if (count($rows) === 20) {
                    break;
                }
            }
        }

        return $rows;
    }

    /** @param array<string, mixed> $data */
    public function create(User $actor, AuthorizationScope $scope, array $data, ?UploadedFile $file = null): DocumentTemplate
    {
        $scope = AuthorizationScope::context($scope->scope_type, $scope->company_id, $scope->site_id);
        $this->authorize($actor, $scope, true);
        $this->rejectUnknown($data, array_keys(self::creationRules()));
        $values = Validator::make($data + ($file !== null ? ['file' => $file] : []), self::creationRules())->validate();
        unset($values['file']);

        if ($file !== null && ! empty($values['attachment_version_id'])) {
            throw ValidationException::withMessages(['template' => 'templateValidation']);
        }

        $fileMetadata = $file !== null ? app(AttachmentFiles::class)->inspectTemplate($file) : null;
        $storedKey = null;

        try {
            return DB::transaction(function () use ($actor, $scope, $values, $file, $fileMetadata, &$storedKey): DocumentTemplate {
                $persistedScope = $scope->persist();
                $templateFile = null;
                if ($file !== null && $fileMetadata !== null) {
                    [$templateFile, $storedKey] = $this->storeDirectFile($actor, $persistedScope, $file, $fileMetadata);
                } elseif (! empty($values['attachment_version_id'])) {
                    $source = $this->sourceQuery($scope)->whereKey($values['attachment_version_id'])->first();
                    abort_unless($source && $this->canUseSource($actor, $source), 404);
                }

                $template = new DocumentTemplate($values + [
                    'scope_id' => $persistedScope->id,
                    'template_file_id' => $templateFile?->id,
                    'attachment_version_id' => $templateFile !== null ? null : ($values['attachment_version_id'] ?? null),
                    'version_number' => 1,
                    'status' => 'inactive',
                    'created_by' => $actor->id,
                ]);
                $this->persist($template);
                $this->audit($actor, $template, 'created');
                if ($templateFile !== null) {
                    $this->persist(new StorageEvent([
                        'profile_id' => null,
                        'actor_id' => $actor->id,
                        'action' => 'template.file_uploaded',
                        'subject_id' => $templateFile->id,
                        'after' => ['template_id' => $template->id, 'original_name' => $templateFile->original_name, 'version_number' => 1],
                    ]));
                }

                return $template->load(['publication.supersededBy', 'templateFile']);
            }, 1);
        } catch (Throwable $failure) {
            $this->cleanupBlob($storedKey);
            throw $failure;
        }
    }

    /** @param array<string, mixed> $data */
    public function update(User $actor, AuthorizationScope $scope, string $id, array $data, ?UploadedFile $file = null): DocumentTemplate
    {
        $scope = AuthorizationScope::context($scope->scope_type, $scope->company_id, $scope->site_id);
        $this->authorize($actor, $scope, true);
        $this->rejectUnknown($data, array_keys(self::updateRules()));
        $values = Validator::make($data + ($file !== null ? ['file' => $file] : []), self::updateRules())->validate();
        unset($values['file']);

        $clearFile = (bool) ($values['clear_file'] ?? false);
        unset($values['clear_file']);

        if ($file !== null && (! empty($values['attachment_version_id']) || $clearFile)) {
            throw ValidationException::withMessages(['template' => 'templateValidation']);
        }
        if ($clearFile && ! empty($values['attachment_version_id'])) {
            throw ValidationException::withMessages(['template' => 'templateValidation']);
        }

        $fileMetadata = $file !== null ? app(AttachmentFiles::class)->inspectTemplate($file) : null;
        $storedKey = null;

        try {
            return DB::transaction(function () use ($actor, $scope, $id, $values, $file, $fileMetadata, $clearFile, &$storedKey): DocumentTemplate {
                if (DB::getDriverName() === 'sqlite') {
                    DB::table('document_templates')->whereRaw('0 = 1')->update(['id' => DB::raw('id')]);
                }
                $template = $this->find($actor, $scope, $id, true);
                if ($template->status !== 'inactive' || $template->publication !== null) {
                    throw ValidationException::withMessages(['template' => 'templateImmutable']);
                }

                $before = $template->only(['name_en', 'name_lo', 'description_en', 'description_lo', 'purpose', 'attachment_version_id', 'template_file_id']);
                $persistedScope = $scope->persist();
                $templateFile = null;

                foreach (['name_en', 'name_lo', 'description_en', 'description_lo', 'purpose'] as $field) {
                    if (array_key_exists($field, $values)) {
                        $template->{$field} = $values[$field];
                    }
                }

                if ($file !== null && $fileMetadata !== null) {
                    [$templateFile, $storedKey] = $this->storeDirectFile($actor, $persistedScope, $file, $fileMetadata);
                    $template->template_file_id = $templateFile->id;
                    $template->attachment_version_id = null;
                } elseif (array_key_exists('attachment_version_id', $values) && $values['attachment_version_id'] !== null) {
                    $source = $this->sourceQuery($scope)->whereKey($values['attachment_version_id'])->first();
                    abort_unless($source && $this->canUseSource($actor, $source), 404);
                    $template->attachment_version_id = $source->id;
                    $template->template_file_id = null;
                } elseif ($clearFile || (array_key_exists('attachment_version_id', $values) && $values['attachment_version_id'] === null && $template->attachment_version_id !== null)) {
                    $template->attachment_version_id = null;
                    $template->template_file_id = null;
                }

                $after = $template->only(['name_en', 'name_lo', 'description_en', 'description_lo', 'purpose', 'attachment_version_id', 'template_file_id']);
                if ($before !== $after) {
                    $this->persist($template);
                    $this->persist(new StorageEvent([
                        'profile_id' => null,
                        'actor_id' => $actor->id,
                        'action' => 'template.updated',
                        'subject_id' => (string) $template->id,
                        'before' => $before,
                        'after' => ['template_id' => $template->id] + $after,
                    ]));
                    if ($templateFile !== null) {
                        $this->persist(new StorageEvent([
                            'profile_id' => null,
                            'actor_id' => $actor->id,
                            'action' => 'template.file_uploaded',
                            'subject_id' => $templateFile->id,
                            'after' => ['template_id' => $template->id, 'original_name' => $templateFile->original_name, 'version_number' => $template->version_number],
                        ]));
                    }
                }

                return $template->refresh()->load(['publication.supersededBy', 'templateFile']);
            }, 1);
        } catch (Throwable $failure) {
            $this->cleanupBlob($storedKey);
            throw $failure;
        }
    }

    /** @param array<string, mixed> $data */
    public function createReplacement(User $actor, AuthorizationScope $scope, string $id, array $data, ?UploadedFile $file = null): DocumentTemplate
    {
        $scope = AuthorizationScope::context($scope->scope_type, $scope->company_id, $scope->site_id);
        $this->authorize($actor, $scope, true);
        $this->rejectUnknown($data, array_keys(self::replacementRules()));
        $values = Validator::make($data + ($file !== null ? ['file' => $file] : []), self::replacementRules())->validate();
        unset($values['file']);

        if ($file !== null && ! empty($values['attachment_version_id'])) {
            throw ValidationException::withMessages(['template' => 'templateValidation']);
        }

        $fileMetadata = $file !== null ? app(AttachmentFiles::class)->inspectTemplate($file) : null;
        $storedKey = null;

        try {
            return DB::transaction(function () use ($actor, $scope, $id, $values, $file, $fileMetadata, &$storedKey): DocumentTemplate {
                if (DB::getDriverName() === 'sqlite') {
                    DB::table('document_templates')->whereRaw('0 = 1')->update(['id' => DB::raw('id')]);
                }
                $predecessor = $this->find($actor, $scope, $id, true);
                if ($predecessor->status !== 'inactive' || $predecessor->publication === null || $this->isSupersededByReplacement($predecessor)) {
                    throw ValidationException::withMessages(['template' => 'templateNotReplaceable']);
                }

                $pendingDraftExists = DocumentTemplate::query()
                    ->where('scope_id', $predecessor->scope_id)
                    ->where('replaces_template_id', $predecessor->id)
                    ->where('status', 'inactive')
                    ->whereDoesntHave('publication')
                    ->exists();
                if ($pendingDraftExists) {
                    throw ValidationException::withMessages(['template' => 'templateReplacementDraftExists']);
                }

                $persistedScope = $scope->persist();
                $templateFile = null;
                if ($file !== null && $fileMetadata !== null) {
                    [$templateFile, $storedKey] = $this->storeDirectFile($actor, $persistedScope, $file, $fileMetadata);
                } elseif (! empty($values['attachment_version_id'])) {
                    $source = $this->sourceQuery($scope)->whereKey($values['attachment_version_id'])->first();
                    abort_unless($source && $this->canUseSource($actor, $source), 404);
                }

                $nextVersion = max(1, (int) $predecessor->version_number) + 1;
                $template = new DocumentTemplate([
                    'scope_id' => $persistedScope->id,
                    'name_en' => $values['name_en'] ?? $predecessor->name_en,
                    'name_lo' => $values['name_lo'] ?? $predecessor->name_lo,
                    'description_en' => array_key_exists('description_en', $values) ? $values['description_en'] : $predecessor->description_en,
                    'description_lo' => array_key_exists('description_lo', $values) ? $values['description_lo'] : $predecessor->description_lo,
                    'purpose' => $values['purpose'] ?? $predecessor->purpose,
                    'template_file_id' => $templateFile?->id,
                    'attachment_version_id' => $templateFile !== null ? null : ($values['attachment_version_id'] ?? null),
                    'replaces_template_id' => $predecessor->id,
                    'version_number' => $nextVersion,
                    'status' => 'inactive',
                    'created_by' => $actor->id,
                ]);
                $this->persist($template);
                $this->audit($actor, $template, 'created');
                if ($templateFile !== null) {
                    $this->persist(new StorageEvent([
                        'profile_id' => null,
                        'actor_id' => $actor->id,
                        'action' => 'template.file_uploaded',
                        'subject_id' => $templateFile->id,
                        'after' => ['template_id' => $template->id, 'original_name' => $templateFile->original_name, 'version_number' => $nextVersion],
                    ]));
                }

                return $template->load(['publication.supersededBy', 'templateFile']);
            }, 1);
        } catch (Throwable $failure) {
            $this->cleanupBlob($storedKey);
            throw $failure;
        }
    }

    /** @param array<string, mixed> $data */
    public function retire(User $actor, AuthorizationScope $scope, string $id, array $data): DocumentTemplate
    {
        return DB::transaction(function () use ($actor, $scope, $id, $data): DocumentTemplate {
            if (DB::getDriverName() === 'sqlite') {
                DB::table('document_templates')->whereRaw('0 = 1')->update(['id' => DB::raw('id')]);
            }
            $scope = AuthorizationScope::context($scope->scope_type, $scope->company_id, $scope->site_id);
            $this->authorize($actor, $scope, true);
            $template = $this->find($actor, $scope, $id, true);
            $this->rejectUnknown($data, ['reason']);
            $validated = Validator::make($data, ['reason' => ['required', 'string', 'max:2000']])->validate();
            if ($template->status !== 'inactive') {
                throw ValidationException::withMessages(['template' => 'templateImmutable']);
            }
            if ($template->publication !== null) {
                abort_unless($this->canPublish($actor, $scope), 403, 'rbacForbidden');
            }
            $template->fill(['status' => 'retired', 'retired_by' => $actor->id, 'retired_at' => now(), 'retirement_reason' => $validated['reason']]);
            $this->persist($template);
            $this->audit($actor, $template, 'retired');

            return $template->load(['publication.supersededBy', 'templateFile']);
        }, 1);
    }

    /** @param array<string, mixed> $data */
    public function publish(User $actor, AuthorizationScope $scope, string $id, array $data): DocumentTemplate
    {
        $source = null;
        $directFile = null;
        $templateId = null;
        try {
            return DB::transaction(function () use ($actor, $scope, $id, $data, &$source, &$directFile, &$templateId): DocumentTemplate {
                if (DB::getDriverName() === 'sqlite') {
                    DB::table('document_templates')->whereRaw('0 = 1')->update(['id' => DB::raw('id')]);
                }
                $scope = AuthorizationScope::context($scope->scope_type, $scope->company_id, $scope->site_id);
                abort_unless($this->canPublish($actor, $scope), 403, 'rbacForbidden');
                $template = $this->find($actor, $scope, $id, true);
                $templateId = $template->id;
                $this->rejectUnknown($data, ['reason']);
                $values = Validator::make($data, ['reason' => ['required', 'string', 'max:2000']])->validate();
                if ($template->status !== 'inactive' || $template->publication !== null || ! $template->hasFile()) {
                    throw ValidationException::withMessages(['template' => 'templateNotPublishable']);
                }

                $supersedesPublicationId = null;
                if ($template->replaces_template_id !== null) {
                    $predecessor = DocumentTemplate::query()->where('scope_id', $template->scope_id)->lockForUpdate()->find($template->replaces_template_id);
                    $predecessorPublication = $predecessor !== null
                        ? DocumentTemplatePublication::query()->where('template_id', $predecessor->id)->lockForUpdate()->first()
                        : null;
                    if ($predecessor === null || $predecessorPublication === null || $predecessor->status !== 'inactive') {
                        throw ValidationException::withMessages(['template' => 'templateVersionConflict']);
                    }
                    $alreadySuperseded = DocumentTemplatePublication::query()
                        ->where('supersedes_publication_id', $predecessorPublication->id)
                        ->exists();
                    if ($alreadySuperseded) {
                        throw ValidationException::withMessages(['template' => 'templateVersionConflict']);
                    }
                    $supersedesPublicationId = $predecessorPublication->id;
                }

                if ($template->template_file_id !== null) {
                    $directFile = DocumentTemplateFile::query()
                        ->where('scope_id', $template->scope_id)
                        ->findOrFail($template->template_file_id);
                    $stream = $this->verifiedDirect($directFile);
                    fclose($stream);
                    $publication = new DocumentTemplatePublication([
                        'template_id' => $template->id,
                        'attachment_version_id' => null,
                        'template_file_id' => $directFile->id,
                        'approval_submission_id' => null,
                        'supersedes_publication_id' => $supersedesPublicationId,
                        'version_number' => max(1, (int) $template->version_number),
                        'published_by' => $actor->id,
                        'published_at' => now(),
                        'reason' => $values['reason'],
                        'snapshot' => $directFile->only(['id', 'original_name', 'mime_type', 'size', 'sha256']) + [
                            'source_type' => 'direct',
                            'version_number' => max(1, (int) $template->version_number),
                        ],
                    ]);
                    $this->persistPublication($publication);

                    return $template->refresh()->load(['publication.supersededBy', 'templateFile']);
                }

                $source = $this->sourceQuery($scope)->whereKey($template->attachment_version_id)->firstOrFail();
                $revision = ControlledRevision::query()->findOrFail($source->source_revision_id);
                $document = ControlledDocument::query()->lockForUpdate()->findOrFail($revision->document_id);
                if ($document->status !== 'current' || $document->current_revision_id !== $revision->id) {
                    throw ValidationException::withMessages(['template' => 'templateApprovalRequired']);
                }
                abort_unless($this->canUseSource($actor, $source), 404);
                $approval = app(DocumentApprovals::class)->state($actor, $document, $revision);
                if ($approval['status'] !== 'approved' || $approval['submission_id'] === null) {
                    throw ValidationException::withMessages(['template' => 'templateApprovalRequired']);
                }
                $stream = $this->verified($source);
                fclose($stream);
                $publication = new DocumentTemplatePublication([
                    'template_id' => $template->id,
                    'attachment_version_id' => $source->id,
                    'template_file_id' => null,
                    'approval_submission_id' => $approval['submission_id'],
                    'supersedes_publication_id' => $supersedesPublicationId,
                    'version_number' => max(1, (int) $template->version_number),
                    'published_by' => $actor->id,
                    'published_at' => now(),
                    'reason' => $values['reason'],
                    'snapshot' => $source->only(['id', 'original_name', 'mime_type', 'size', 'sha256', 'version']) + [
                        'source_type' => 'controlled',
                        'revision_id' => $revision->id,
                        'document_id' => $document->id,
                        'version_number' => max(1, (int) $template->version_number),
                    ],
                ]);
                $this->persistPublication($publication);

                return $template->refresh()->load(['publication.supersededBy', 'templateFile']);
            }, 1);
        } catch (Throwable $failure) {
            $this->recordUnavailable($actor, $source, $directFile, $templateId, $failure);
            throw $failure;
        }
    }

    public function preview(User $actor, AuthorizationScope $scope, string $id): StreamedResponse
    {
        $stream = null;
        $source = null;
        $directFile = null;
        $templateId = null;
        try {
            return DB::transaction(function () use ($actor, $scope, $id, &$stream, &$source, &$directFile, &$templateId): StreamedResponse {
                $scope = AuthorizationScope::context($scope->scope_type, $scope->company_id, $scope->site_id);
                $template = $this->find($actor, $scope, $id, true);
                $templateId = $template->id;
                abort_unless($template->status === 'inactive', 404);

                if ($template->publication === null) {
                    abort_unless($this->canManage($actor, $scope), 403, 'rbacForbidden');
                    abort_unless($template->hasFile(), 404);
                }

                $directFileId = $template->publication !== null
                    ? $template->publication->template_file_id
                    : $template->template_file_id;
                if ($directFileId !== null) {
                    $directFile = DocumentTemplateFile::query()
                        ->where('scope_id', $template->scope_id)
                        ->findOrFail($directFileId);
                    abort_unless($directFile->mime_type === 'application/pdf', 415, 'storageDownloadOnly');
                    $stream = $this->verifiedDirect($directFile);
                    $this->persist(new StorageEvent([
                        'profile_id' => null,
                        'actor_id' => $actor->id,
                        'action' => 'template.preview',
                        'subject_id' => $directFile->id,
                        'after' => [
                            'template_id' => $template->id,
                            'publication_id' => $template->publication?->id,
                            'version_number' => $template->version_number,
                        ],
                    ]));

                    return app(AttachmentFiles::class)->templateFileResponse($directFile, $stream, DocumentFilename::forDirectTemplate($template, $directFile), preview: true);
                }

                $attachmentVersionId = $template->publication !== null
                    ? $template->publication->attachment_version_id
                    : $template->attachment_version_id;
                abort_unless($attachmentVersionId !== null, 404);
                $source = $this->sourceQuery($scope)->whereKey($attachmentVersionId)->firstOrFail();
                abort_unless($this->canUseSource($actor, $source) && $this->canPreviewSource($actor, $source), 404);
                abort_unless($source->mime_type === 'application/pdf', 415, 'storageDownloadOnly');
                $stream = $this->verified($source);
                $this->persist(new StorageEvent([
                    'profile_id' => $source->profile_id,
                    'actor_id' => $actor->id,
                    'action' => 'attachment.preview',
                    'subject_id' => $source->id,
                    'after' => [
                        'template_id' => $template->id,
                        'publication_id' => $template->publication?->id,
                    ],
                ]));

                return app(AttachmentFiles::class)->contentResponse($source, $stream, true, DocumentFilename::forTemplate($template, $source));
            }, 1);
        } catch (Throwable $failure) {
            if (is_resource($stream)) {
                fclose($stream);
            }
            $this->recordUnavailable($actor, $source, $directFile, $templateId, $failure);
            throw $failure;
        }
    }

    public function download(User $actor, AuthorizationScope $scope, string $id): StreamedResponse
    {
        $stream = null;
        $source = null;
        $directFile = null;
        $templateId = null;
        try {
            return DB::transaction(function () use ($actor, $scope, $id, &$stream, &$source, &$directFile, &$templateId): StreamedResponse {
                $template = $this->find($actor, $scope, $id, true);
                $templateId = $template->id;
                abort_unless($template->status === 'inactive' && $template->publication !== null, 404);

                if ($template->publication->template_file_id !== null) {
                    $directFile = DocumentTemplateFile::query()
                        ->where('scope_id', $template->scope_id)
                        ->findOrFail($template->publication->template_file_id);
                    $stream = $this->verifiedDirect($directFile);
                    $this->persist(new StorageEvent([
                        'profile_id' => null,
                        'actor_id' => $actor->id,
                        'action' => 'template.download',
                        'subject_id' => $directFile->id,
                        'after' => [
                            'template_id' => $template->id,
                            'publication_id' => $template->publication->id,
                            'version_number' => $template->version_number,
                        ],
                    ]));

                    return app(AttachmentFiles::class)->templateFileResponse($directFile, $stream, DocumentFilename::forDirectTemplate($template, $directFile));
                }

                $source = $this->sourceQuery($scope)->whereKey($template->publication->attachment_version_id)->firstOrFail();
                abort_unless($this->canUseSource($actor, $source), 404);
                $stream = $this->verified($source);
                $this->persist(new StorageEvent(['profile_id' => $source->profile_id, 'actor_id' => $actor->id, 'action' => 'attachment.download', 'subject_id' => $source->id,
                    'after' => ['template_id' => $template->id, 'publication_id' => $template->publication->id]]));

                return app(AttachmentFiles::class)->contentResponse($source, $stream, false, DocumentFilename::forTemplate($template, $source));
            }, 1);
        } catch (Throwable $failure) {
            if (is_resource($stream)) {
                fclose($stream);
            }
            $this->recordUnavailable($actor, $source, $directFile, $templateId, $failure);
            throw $failure;
        }
    }

    /**
     * @param  array{original_name: string, mime_type: string, size: int, sha256: string}  $metadata
     * @return array{DocumentTemplateFile, string}
     */
    private function storeDirectFile(User $actor, AuthorizationScope $scope, UploadedFile $file, array $metadata): array
    {
        $files = app(AttachmentFiles::class);
        $fileId = (string) Str::uuid();
        $key = $files->templateKey($fileId);

        try {
            $handle = fopen($file->getRealPath(), 'rb');

            if (! is_resource($handle)) {
                throw new LogicException('Cannot read template upload.');
            }

            try {
                if (! Storage::disk('documents')->put($key, $handle, ['visibility' => 'private'])) {
                    throw new LogicException('Private template file persistence failed.');
                }
            } finally {
                fclose($handle);
            }

            $record = new DocumentTemplateFile($metadata + [
                'id' => $fileId,
                'scope_id' => $scope->id,
                'uploaded_by' => $actor->id,
            ]);
            $this->persist($record);

            return [$record, $key];
        } catch (Throwable $failure) {
            $this->cleanupBlob($key);

            throw $failure;
        }
    }

    private function cleanupBlob(?string $key): void
    {
        if ($key === null) {
            return;
        }
        try {
            Storage::disk('documents')->delete($key);
        } catch (Throwable $cleanup) {
            report($cleanup);
        }
    }

    /** @return resource */
    private function verified(AttachmentVersion $source): mixed
    {
        try {
            return app(AttachmentFiles::class)->verifiedStream($source);
        } catch (Throwable $failure) {
            report($failure);
            abort(409, 'storageFileUnavailable');
        }
    }

    /** @return resource */
    private function verifiedDirect(DocumentTemplateFile $file): mixed
    {
        try {
            return app(AttachmentFiles::class)->verifiedTemplateStream($file);
        } catch (Throwable $failure) {
            report($failure);
            abort(409, 'storageFileUnavailable');
        }
    }

    /** Record file failure after the failed mutation transaction has rolled back. */
    private function recordUnavailable(User $actor, ?AttachmentVersion $source, ?DocumentTemplateFile $directFile, ?int $templateId, Throwable $failure): void
    {
        if (! ($failure instanceof HttpExceptionInterface && $failure->getStatusCode() === 409 && $failure->getMessage() === 'storageFileUnavailable')) {
            return;
        }
        if ($source !== null) {
            $this->persist(new StorageEvent(['profile_id' => $source->profile_id, 'actor_id' => $actor->id, 'action' => 'attachment.unavailable', 'subject_id' => $source->id]));
        } elseif ($directFile !== null) {
            $this->persist(new StorageEvent([
                'profile_id' => null,
                'actor_id' => $actor->id,
                'action' => 'template.unavailable',
                'subject_id' => $directFile->id,
                'after' => ['template_id' => $templateId],
            ]));
        }
    }

    private function persistPublication(DocumentTemplatePublication $publication): void
    {
        try {
            $this->persist($publication);
        } catch (QueryException $failure) {
            if ($publication->supersedes_publication_id !== null) {
                throw ValidationException::withMessages(['template' => 'templateVersionConflict']);
            }
            throw $failure;
        }
    }

    /** @param array<string, mixed> $data
     * @param  list<string>  $allowed
     */
    private function rejectUnknown(array $data, array $allowed): void
    {
        if (array_diff(array_keys($data), $allowed) !== []) {
            throw ValidationException::withMessages(['template' => 'templateValidation']);
        }
    }

    private function persist(Model $record): void
    {
        if (! $record->save()) {
            throw new LogicException('Template persistence cancelled.');
        }
    }

    private function audit(User $actor, DocumentTemplate $template, string $action): void
    {
        $this->persist(new DocumentTemplateAudit(['template_id' => $template->id, 'actor_id' => $actor->id, 'action' => $action,
            'snapshot' => $template->getAttributes(), 'reason' => $template->retirement_reason]));
    }
}
