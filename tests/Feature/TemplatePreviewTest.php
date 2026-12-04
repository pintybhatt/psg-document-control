<?php

namespace Tests\Feature;

use App\Authorization\AttachmentFiles;
use App\Authorization\DocumentApprovals;
use App\Authorization\ManageApprovalWorkflows;
use App\Authorization\ManageAttachments;
use App\Authorization\ManageControlledDocuments;
use App\Authorization\ManageNumbering;
use App\Authorization\TemplateCatalogue;
use App\Models\AuthorizationScope;
use App\Models\ConfidentialityClearance;
use App\Models\ControlledDocument;
use App\Models\DocumentAccessGrant;
use App\Models\DocumentTemplate;
use App\Models\OrganizationMembership;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Site;
use App\Models\StorageEvent;
use App\Models\User;
use App\Models\UserRoleAssignment;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\InteractsWithDocumentStorage;
use Tests\Concerns\InteractsWithRbac;
use Tests\TestCase;
use ZipArchive;

class TemplatePreviewTest extends TestCase
{
    use InteractsWithDocumentStorage, InteractsWithRbac, LazilyRefreshDatabase;

    /** @return array{Site, AuthorizationScope, User, Role} */
    private function siteFixture(array $permissions = ['templates.view', 'templates.manage', 'templates.publish']): array
    {
        $this->definitions();
        Storage::fake('documents');
        $site = Site::factory()->create();
        $scope = AuthorizationScope::context('site', $site->company_id, $site->id)->persist();
        $actor = User::factory()->create();
        OrganizationMembership::factory()->for($actor)->atSite($site)->create();
        $role = $this->grant($actor, $scope, $permissions);
        $this->signIn($actor);

        return [$site, $scope, $actor, $role];
    }

    private function officeFile(string $name, string $mainPart): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'tpl-preview-office-');
        try {
            $zip = new ZipArchive;
            $zip->open($path, ZipArchive::OVERWRITE);
            $zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types/>');
            $zip->addFromString($mainPart, '<?xml version="1.0"?><root/>');
            $zip->close();
            $bytes = file_get_contents($path);
        } finally {
            unlink($path);
        }

        return UploadedFile::fake()->createWithContent($name, $bytes);
    }

    private function templateUrl(AuthorizationScope $scope, string $suffix = ''): string
    {
        return $this->scopedUrl('document-templates'.$suffix, $scope);
    }

    /** @return array<string, mixed> */
    private function payload(AuthorizationScope $scope, array $overrides = []): array
    {
        return $this->scopeData($scope) + array_replace([
            'name_en' => 'Standard Form Template',
            'name_lo' => 'ແບບຟອມມາດຕະຖານ',
            'description_en' => 'PDF template for preview tests',
            'description_lo' => 'ແບບ PDF ສຳລັບທົດສອບ',
            'purpose' => 'Form',
        ], $overrides);
    }

    /** @return array{ControlledDocument, AuthorizationScope, User, DocumentTemplate, string} */
    private function controlledPdfTemplate(string $classification = 'normal', bool $publish = true): array
    {
        [$record, $author, $role] = $this->fixture('controlled', $classification);
        $scope = $record->profile->documentScope()->authorizationScope();
        $role->permissions()->syncWithoutDetaching(Permission::whereIn('key', [
            'templates.view',
            'templates.manage',
            'templates.publish',
            'master-data.view',
            'master-data.manage',
            'roles.view',
            'controlled.approvals.record',
        ])->pluck('id'));

        if ($classification !== 'normal') {
            ConfidentialityClearance::factory()->forProfile($record->profile)->create(['user_id' => $author->id]);
            foreach (['metadata', 'preview', 'download'] as $operation) {
                DocumentAccessGrant::factory()->create([
                    'profile_id' => $record->profile_id,
                    'user_id' => $author->id,
                    'operation' => $operation,
                ]);
            }
        }

        $upload = $this->pdf('controlled-template.pdf');
        $bytes = file_get_contents($upload->getRealPath());
        $revision = $record->revisions()->sole();
        $attachment = app(ManageAttachments::class)->upload($author, $record->profile->documentScope(), 'controlled', (string) $record->id, $revision->id, $upload, 'Controlled PDF source');
        $version = $attachment->versions()->sole();

        $manager = app(ManageControlledDocuments::class);
        $approver = User::factory()->create();
        OrganizationMembership::factory()->for($approver)->atSite(Site::findOrFail($scope->site_id))->create();
        $approverRole = $this->grant($approver, $scope, ['documents.metadata.view', 'controlled.approvals.record']);
        if ($classification !== 'normal') {
            ConfidentialityClearance::factory()->forProfile($record->profile)->create(['user_id' => $approver->id]);
            DocumentAccessGrant::factory()->create(['profile_id' => $record->profile_id, 'user_id' => $approver->id, 'operation' => 'metadata']);
        }
        app(ManageApprovalWorkflows::class)->save($author, $scope, 'controlled', ['enabled' => true, 'sequence' => 'sequential', 'role_ids' => [$approverRole->id], 'expected_version' => 0, 'change_reason' => 'Workflow']);
        foreach ([$author, $approver] as $index => $actor) {
            $state = app(DocumentApprovals::class)->state($actor, $record->fresh(), $revision->fresh());
            $record = $manager->recordApproval($actor, $record->profile->documentScope(), (string) $record->id, (string) $revision->id, ['decision' => $index === 0 ? 'submitted' : 'approved', 'lock_version' => $state['lock_version'], 'content_hash' => $state['content_hash'], 'expected_event_id' => $state['expected_event_id']]);
        }

        app(ManageNumbering::class)->save($author, $scope, ['register_id' => $record->register_id, 'purpose' => 'internal_register', 'reset_policy' => 'annual', 'prefix' => 'PREVIEW/TEST', 'padding' => 4, 'active' => true]);
        $record = $manager->register($author, $record->profile->documentScope(), (string) $record->id, ['lock_version' => $record->lock_version]);
        $record = $manager->release($author, $record->profile->documentScope(), (string) $record->id, ['lock_version' => $record->lock_version, 'revision_id' => $revision->id, 'reason' => 'Released for preview tests']);

        $catalogue = app(TemplateCatalogue::class);
        $entry = $catalogue->create($author, $scope, [
            'name_en' => 'Controlled PDF Template',
            'name_lo' => 'ແບບເອກະສານຄວບຄຸມ PDF',
            'purpose' => 'Procedure',
            'attachment_version_id' => $version->id,
        ]);
        if ($publish) {
            $entry = $catalogue->publish($author, $scope, (string) $entry->id, ['reason' => 'Publish controlled PDF']);
        }

        $this->signIn($author);

        return [$record, $scope, $author, $entry, $bytes];
    }

    public function test_direct_pdf_preview_works_for_draft_managers_published_viewers_and_historical_versions_with_security_headers_and_audit(): void
    {
        [$site, $scope, $manager] = $this->siteFixture();

        $v1File = $this->pdf('letterhead-v1.pdf');
        $v1Bytes = file_get_contents($v1File->getRealPath());
        $v1 = $this->post('/api/v1/document-templates', $this->payload($scope, ['file' => $v1File]), ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.previewable', true)
            ->json('data');
        $this->assertNotEmpty($v1['preview_url']);

        // Manager can preview unpublished draft PDF.
        $draftPreview = $this->get($this->templateUrl($scope, '/'.$v1['id'].'/preview'))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('Content-Security-Policy', "sandbox; default-src 'none'; frame-ancestors 'self'");
        $this->assertStringStartsWith('inline;', (string) $draftPreview->headers->get('Content-Disposition'));
        $this->assertSame($v1Bytes, $draftPreview->streamedContent());

        // Ordinary viewer with templates.view ONLY cannot discover or preview an unpublished draft.
        $viewer = User::factory()->create();
        OrganizationMembership::factory()->for($viewer)->atSite($site)->create();
        $this->grant($viewer, $scope, ['templates.view']);
        $this->signIn($viewer);

        $this->getJson($this->templateUrl($scope))->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson($this->templateUrl($scope, '/'.$v1['id']))->assertNotFound();
        $this->getJson($this->templateUrl($scope, '/'.$v1['id'].'/preview'))->assertNotFound();

        $this->getJson($this->templateUrl($scope, '/'.$v1['id'].'/download'))->assertNotFound();

        foreach (['preview', 'download'] as $operation) {
            $denial = StorageEvent::query()
                ->where('actor_id', $viewer->id)
                ->where('action', 'request.denied')
                ->where('reason', '404')
                ->where('after->route', 'api.v1.templates.'.$operation)
                ->sole();

            $this->assertSame((string) $v1['id'], (string) $denial->after['record']);
        }

        // Publish V1, then viewer CAN preview V1 inline.
        $this->signIn($manager);
        $this->postJson($this->templateUrl($scope, '/'.$v1['id'].'/publish'), ['reason' => 'Publish V1'])->assertOk();

        $this->signIn($viewer);
        $this->getJson($this->templateUrl($scope, '/'.$v1['id']))
            ->assertOk()
            ->assertJsonPath('data.previewable', true);
        $publishedPreview = $this->get($this->templateUrl($scope, '/'.$v1['id'].'/preview'))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
        $this->assertSame($v1Bytes, $publishedPreview->streamedContent());

        // Create and publish V2; V1 becomes superseded historical version and remains previewable, while V2 is current.
        $this->signIn($manager);
        $v2File = $this->pdf('letterhead-v2.pdf');
        $v2Bytes = file_get_contents($v2File->getRealPath());
        $v2 = $this->post($this->templateUrl($scope, '/'.$v1['id'].'/versions'), $this->payload($scope, ['file' => $v2File]), ['Accept' => 'application/json'])
            ->assertCreated()
            ->json('data');
        $this->postJson($this->templateUrl($scope, '/'.$v2['id'].'/publish'), ['reason' => 'Publish V2'])->assertOk();

        $this->signIn($viewer);
        $this->assertSame($v1Bytes, $this->get($this->templateUrl($scope, '/'.$v1['id'].'/preview'))->assertOk()->streamedContent());
        $this->assertSame($v2Bytes, $this->get($this->templateUrl($scope, '/'.$v2['id'].'/preview'))->assertOk()->streamedContent());

        // Preview audit events are recorded and exposed in template details history.
        $this->assertDatabaseHas('storage_events', [
            'actor_id' => $manager->id,
            'action' => 'template.preview',
            'subject_id' => $v1['template_file_id'],
        ]);
        $this->assertDatabaseHas('storage_events', [
            'actor_id' => $viewer->id,
            'action' => 'template.preview',
            'subject_id' => $v2['template_file_id'],
        ]);

        $show = $this->getJson($this->templateUrl($scope, '/'.$v2['id']))->assertOk();
        $actions = collect($show->json('history'))->pluck('action')->all();
        $this->assertContains('previewed', $actions);
    }

    public function test_non_pdf_templates_and_retired_templates_cannot_be_previewed(): void
    {
        [, $scope] = $this->siteFixture();

        $docx = $this->post('/api/v1/document-templates', $this->payload($scope, [
            'file' => $this->officeFile('memo.docx', 'word/document.xml'),
        ]), ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.previewable', false)
            ->assertJsonMissingPath('data.preview_url')
            ->json('data');

        $this->getJson($this->templateUrl($scope, '/'.$docx['id'].'/preview'))
            ->assertStatus(415)
            ->assertJsonPath('message', 'storageDownloadOnly');

        $this->postJson($this->templateUrl($scope, '/'.$docx['id'].'/publish'), ['reason' => 'Publish DOCX'])->assertOk();
        $this->getJson($this->templateUrl($scope, '/'.$docx['id'].'/preview'))
            ->assertStatus(415)
            ->assertJsonPath('message', 'storageDownloadOnly');

        $pdf = $this->post('/api/v1/document-templates', $this->payload($scope, [
            'file' => $this->pdf('retire-me.pdf'),
        ]), ['Accept' => 'application/json'])
            ->assertCreated()
            ->json('data');
        $this->postJson($this->templateUrl($scope, '/'.$pdf['id'].'/publish'), ['reason' => 'Publish PDF'])->assertOk();
        $this->postJson($this->templateUrl($scope, '/'.$pdf['id'].'/retire'), $this->scopeData($scope) + ['reason' => 'Retired'])
            ->assertOk()
            ->assertJsonPath('data.previewable', false)
            ->assertJsonMissingPath('data.preview_url');

        $this->getJson($this->templateUrl($scope, '/'.$pdf['id'].'/preview'))->assertNotFound();
    }

    public function test_missing_or_corrupt_pdf_template_preview_fails_closed_with_409_and_audits_unavailability(): void
    {
        [, $scope, $actor] = $this->siteFixture();

        $draft = $this->post('/api/v1/document-templates', $this->payload($scope, ['file' => $this->pdf('corrupt.pdf')]), ['Accept' => 'application/json'])
            ->assertCreated()
            ->json('data');
        $this->postJson($this->templateUrl($scope, '/'.$draft['id'].'/publish'), ['reason' => 'Publish'])->assertOk();

        $key = app(AttachmentFiles::class)->templateKey($draft['template_file_id']);
        Storage::disk('documents')->put($key, 'tampered pdf bytes');

        $this->getJson($this->templateUrl($scope, '/'.$draft['id'].'/preview'))
            ->assertStatus(409)
            ->assertJsonPath('message', 'storageFileUnavailable');

        $this->assertDatabaseHas('storage_events', [
            'actor_id' => $actor->id,
            'action' => 'template.unavailable',
            'subject_id' => $draft['template_file_id'],
        ]);

        Storage::disk('documents')->delete($key);
        $this->getJson($this->templateUrl($scope, '/'.$draft['id'].'/preview'))
            ->assertStatus(409)
            ->assertJsonPath('message', 'storageFileUnavailable');
    }

    public function test_cross_site_and_cross_company_preview_is_denied_and_global_admin_preserves_confidentiality(): void
    {
        [$site, $scope] = $this->siteFixture();

        $template = $this->post('/api/v1/document-templates', $this->payload($scope, ['file' => $this->pdf('scoped.pdf')]), ['Accept' => 'application/json'])
            ->assertCreated()
            ->json('data');
        $this->postJson($this->templateUrl($scope, '/'.$template['id'].'/publish'), ['reason' => 'Publish'])->assertOk();

        foreach ([true, false] as $sameCompany) {
            $foreignSite = Site::factory()->create($sameCompany ? ['company_id' => $site->company_id] : []);
            $foreignScope = AuthorizationScope::context('site', $foreignSite->company_id, $foreignSite->id)->persist();
            $foreignUser = User::factory()->create();
            OrganizationMembership::factory()->for($foreignUser)->atSite($foreignSite)->create();
            $this->grant($foreignUser, $foreignScope, ['templates.view', 'templates.manage', 'templates.publish']);
            $this->signIn($foreignUser);

            $this->getJson($this->templateUrl($foreignScope, '/'.$template['id'].'/preview'))->assertNotFound();
        }

        // Global System Administrator without site membership can preview direct-upload PDFs.
        $globalAdmin = User::factory()->create();
        $adminRole = Role::query()->where('code', Role::SYSTEM_ADMINISTRATOR_CODE)->sole();
        UserRoleAssignment::query()->create(['user_id' => $globalAdmin->id, 'role_id' => $adminRole->id, 'scope_id' => $adminRole->scope_id, 'active' => true]);
        $this->signIn($globalAdmin);
        $this->get($this->templateUrl($scope, '/'.$template['id'].'/preview'))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_controlled_document_linked_pdf_preview_enforces_preview_permission_and_confidentiality(): void
    {
        [$record, $scope, $author, $entry, $bytes] = $this->controlledPdfTemplate('confidential', true);

        // Author with metadata, preview, download grants + clearance can preview inline and audit is recorded.
        $this->getJson($this->templateUrl($scope, '/'.$entry->id))
            ->assertOk()
            ->assertJsonPath('data.previewable', true);
        $response = $this->get($this->templateUrl($scope, '/'.$entry->id.'/preview'))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringStartsWith('inline;', (string) $response->headers->get('Content-Disposition'));
        $this->assertSame($bytes, $response->streamedContent());

        $this->assertDatabaseHas('storage_events', [
            'profile_id' => $record->profile_id,
            'actor_id' => $author->id,
            'action' => 'attachment.preview',
            'subject_id' => $entry->attachment_version_id,
        ]);

        // User with templates.view + metadata + download grants + clearance, but WITHOUT preview permission/grant, CANNOT preview.
        $downloadOnly = User::factory()->create();
        OrganizationMembership::factory()->for($downloadOnly)->atSite(Site::findOrFail($scope->site_id))->create();
        $this->grant($downloadOnly, $scope, ['templates.view', 'documents.metadata.view', 'documents.attachments.download']);
        ConfidentialityClearance::factory()->forProfile($record->profile)->create(['user_id' => $downloadOnly->id]);
        DocumentAccessGrant::factory()->create(['profile_id' => $record->profile_id, 'user_id' => $downloadOnly->id, 'operation' => 'metadata']);
        DocumentAccessGrant::factory()->create(['profile_id' => $record->profile_id, 'user_id' => $downloadOnly->id, 'operation' => 'download']);
        $this->signIn($downloadOnly);

        $this->getJson($this->templateUrl($scope, '/'.$entry->id))
            ->assertOk()
            ->assertJsonPath('data.previewable', false)
            ->assertJsonMissingPath('data.preview_url');
        $this->getJson($this->templateUrl($scope, '/'.$entry->id.'/preview'))->assertNotFound();

        // Global System Administrator without confidentiality clearance/grant CANNOT preview linked confidential Controlled Document template.
        $globalAdmin = User::factory()->create();
        $adminRole = Role::query()->where('code', Role::SYSTEM_ADMINISTRATOR_CODE)->sole();
        UserRoleAssignment::query()->create(['user_id' => $globalAdmin->id, 'role_id' => $adminRole->id, 'scope_id' => $adminRole->scope_id, 'active' => true]);
        $this->signIn($globalAdmin);
        $this->getJson($this->templateUrl($scope, '/'.$entry->id.'/preview'))->assertNotFound();

        // Missing backing object on linked Controlled Document fails closed with 409 and audits attachment.unavailable.
        $this->signIn($author);
        Storage::disk('documents')->delete(app(AttachmentFiles::class)->key($entry->attachment_version_id));
        $this->getJson($this->templateUrl($scope, '/'.$entry->id.'/preview'))
            ->assertStatus(409)
            ->assertJsonPath('message', 'storageFileUnavailable');
        $this->assertDatabaseHas('storage_events', [
            'profile_id' => $record->profile_id,
            'actor_id' => $author->id,
            'action' => 'attachment.unavailable',
            'subject_id' => $entry->attachment_version_id,
        ]);
    }
}
