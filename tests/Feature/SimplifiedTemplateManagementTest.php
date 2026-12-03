<?php

namespace Tests\Feature;

use App\Authorization\AttachmentFiles;
use App\Models\AuthorizationScope;
use App\Models\DocumentTemplate;
use App\Models\DocumentTemplateFile;
use App\Models\DocumentTemplatePublication;
use App\Models\OrganizationMembership;
use App\Models\Role;
use App\Models\Site;
use App\Models\User;
use App\Models\UserRoleAssignment;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\Concerns\InteractsWithDocumentStorage;
use Tests\Concerns\InteractsWithRbac;
use Tests\TestCase;
use ZipArchive;

class SimplifiedTemplateManagementTest extends TestCase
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

    private function officeFile(string $name, string $mainPart, bool $withMacro = false): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'tpl-office-');
        try {
            $zip = new ZipArchive;
            $zip->open($path, ZipArchive::OVERWRITE);
            $zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types/>');
            $zip->addFromString($mainPart, '<?xml version="1.0"?><root/>');
            if ($withMacro) {
                $zip->addFromString('word/vbaProject.bin', 'macro payload');
            }
            $zip->close();
            $bytes = file_get_contents($path);
        } finally {
            unlink($path);
        }

        return UploadedFile::fake()->createWithContent($name, $bytes);
    }

    private function legacyOfficeFile(string $name): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, "\xd0\xcf\x11\xe0\xa1\xb1\x1a\xe1".str_repeat("\x00", 512));
    }

    private function templateUrl(AuthorizationScope $scope, string $suffix = ''): string
    {
        return $this->scopedUrl('document-templates'.$suffix, $scope);
    }

    private function payload(AuthorizationScope $scope, array $overrides = []): array
    {
        return $this->scopeData($scope) + array_replace([
            'name_en' => 'Company Letterhead',
            'name_lo' => 'ຫົວຈົດໝາຍບໍລິສັດ',
            'description_en' => 'Standard company letterhead template',
            'description_lo' => 'ແບບຫົວຈົດໝາຍມາດຕະຖານ',
            'purpose' => 'Letter',
        ], $overrides);
    }

    #[TestWith(['letterhead.docx', 'docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'])]
    #[TestWith(['checklist.xlsx', 'xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])]
    #[TestWith(['form.pdf', 'pdf', 'application/pdf'])]
    #[TestWith(['legacy.doc', 'doc', 'application/msword'])]
    #[TestWith(['legacy.xls', 'xls', 'application/vnd.ms-excel'])]
    public function test_authorized_direct_template_upload_and_publication_without_controlled_document_approval(string $filename, string $kind, string $expectedMime): void
    {
        [, $scope, $actor] = $this->siteFixture();

        $file = match ($kind) {
            'docx' => $this->officeFile($filename, 'word/document.xml'),
            'xlsx' => $this->officeFile($filename, 'xl/workbook.xml'),
            'pdf' => $this->pdf($filename),
            default => $this->legacyOfficeFile($filename),
        };
        $expectedBytes = file_get_contents($file->getRealPath());

        $created = $this->post('/api/v1/document-templates', $this->payload($scope, ['file' => $file]), ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.status', 'inactive')
            ->assertJsonPath('data.version_number', 1)
            ->assertJsonPath('data.version_label', 'V1')
            ->assertJsonPath('data.source_type', 'direct')
            ->assertJsonPath('data.has_file', true)
            ->assertJsonPath('data.source.original_name', $filename)
            ->assertJsonPath('data.source.format', strtoupper($kind))
            ->json('data');

        // Draft must not appear in current employee listing and cannot be downloaded before publication.
        $this->getJson($this->templateUrl($scope).'&status=current')->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson($this->templateUrl($scope, '/'.$created['id'].'/download'))->assertNotFound();

        $storedFile = DocumentTemplateFile::findOrFail($created['template_file_id']);
        $key = app(AttachmentFiles::class)->templateKey($storedFile->id);
        Storage::disk('documents')->assertExists($key);

        // Publish directly using templates.publish without any Controlled Document record or approval workflow.
        $published = $this->postJson($this->templateUrl($scope, '/'.$created['id'].'/publish'), ['reason' => 'Approved for general use'])
            ->assertOk()
            ->assertJsonPath('data.status', 'published')
            ->assertJsonPath('data.is_current', true)
            ->assertJsonPath('data.is_superseded', false)
            ->assertJsonPath('data.download_filename', 'Company-Letterhead-V1.'.$kind)
            ->json('data');

        $this->assertDatabaseCount('controlled_documents', 0);
        $this->assertDatabaseHas('document_template_publications', [
            'template_id' => $created['id'],
            'template_file_id' => $storedFile->id,
            'attachment_version_id' => null,
            'approval_submission_id' => null,
            'version_number' => 1,
        ]);

        // Now appears in current employee listing and streams with security headers + standardized filename.
        $this->getJson($this->templateUrl($scope).'&status=current')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $published['id']);

        $download = $this->get($this->templateUrl($scope, '/'.$created['id'].'/download'))
            ->assertOk()
            ->assertHeader('Content-Type', $expectedMime)
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->assertSame($expectedBytes, $download->streamedContent());
        $this->assertStringContainsString('Company-Letterhead-V1.'.$kind, (string) $download->headers->get('Content-Disposition'));

        $this->assertDatabaseHas('storage_events', [
            'actor_id' => $actor->id,
            'action' => 'template.download',
            'subject_id' => $storedFile->id,
        ]);
    }

    public function test_direct_template_files_are_backed_up_verified_and_restored(): void
    {
        [, $scope] = $this->siteFixture();

        $upload = $this->pdf('backup-template.pdf');
        $expectedBytes = file_get_contents($upload->getRealPath());

        $this->post('/api/v1/document-templates', $this->payload($scope, [
            'file' => $upload,
        ]), ['Accept' => 'application/json'])->assertCreated();

        $file = DocumentTemplateFile::sole();
        $key = app(AttachmentFiles::class)->templateKey($file->id);
        $archive = sys_get_temp_dir().'/dcms-template-backup-'.Str::uuid().'.zip';

        try {
            $this->artisan('dcms:files-backup', [
                'destination' => $archive,
            ])->assertSuccessful();

            $zip = new ZipArchive;
            $this->assertTrue($zip->open($archive, ZipArchive::RDONLY));

            try {
                $this->assertSame($expectedBytes, $zip->getFromName($key));

                $manifest = json_decode(
                    $zip->getFromName('manifest.json'),
                    true,
                    512,
                    JSON_THROW_ON_ERROR,
                );

                $this->assertSame($file->id, $manifest['template_files'][0]['id']);
                $this->assertSame($file->sha256, $manifest['template_files'][0]['sha256']);
            } finally {
                $zip->close();
            }

            $this->artisan('dcms:files-verify')->assertSuccessful();

            Storage::disk('documents')->delete($key);

            $this->artisan('dcms:files-verify')->assertFailed();

            $this->artisan('dcms:files-restore', [
                'archive' => $archive,
            ])->assertSuccessful();

            $this->assertSame($expectedBytes, Storage::disk('documents')->get($key));

            Storage::disk('documents')->put($key, 'corrupt');

            $this->artisan('dcms:files-verify')->assertFailed();

            $this->artisan('dcms:files-restore', [
                'archive' => $archive,
            ])->assertSuccessful();

            $this->artisan('dcms:files-verify')->assertSuccessful();

            $this->assertSame($expectedBytes, Storage::disk('documents')->get($key));
            $this->assertDatabaseCount('document_template_files', 1);
            $this->assertDatabaseCount('document_templates', 1);
        } finally {
            @unlink($archive);
        }
    }

    public function test_invalid_unsupported_macro_and_mismatched_direct_uploads_are_rejected_without_orphan_files(): void
    {
        [, $scope] = $this->siteFixture();

        $badFiles = [
            UploadedFile::fake()->image('logo.png', 20, 20),
            UploadedFile::fake()->createWithContent('drawing.dxf', "0\nSECTION\n2\nHEADER\n0\nENDSEC\n0\nEOF"),
            UploadedFile::fake()->createWithContent('spoofed.pdf', '<html>not a pdf</html>'),
            UploadedFile::fake()->createWithContent('script.php.pdf', '%PDF-1.4'),
            UploadedFile::fake()->createWithContent('../escape.pdf', '%PDF-1.4'),
            $this->officeFile('macro.docx', 'word/document.xml', true),
        ];

        foreach ($badFiles as $badFile) {
            $this->post('/api/v1/document-templates', $this->payload($scope, ['file' => $badFile]), ['Accept' => 'application/json'])
                ->assertUnprocessable();
        }

        $this->assertDatabaseCount('document_templates', 0);
        $this->assertDatabaseCount('document_template_files', 0);
        $this->assertSame([], Storage::disk('documents')->allFiles());
    }

    public function test_draft_editing_file_replacement_clearing_and_publication_gate(): void
    {
        [, $scope] = $this->siteFixture();

        // Save draft without a file.
        $draft = $this->postJson('/api/v1/document-templates', $this->payload($scope))
            ->assertCreated()
            ->assertJsonPath('data.status', 'inactive')
            ->assertJsonPath('data.has_file', false)
            ->json('data');

        // Cannot publish a draft without a file.
        $this->postJson($this->templateUrl($scope, '/'.$draft['id'].'/publish'), ['reason' => 'Missing file'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.template.0', 'templateNotPublishable');

        // Edit draft metadata and upload initial PDF file via multipart PATCH override.
        $updated = $this->post($this->templateUrl($scope, '/'.$draft['id']), $this->payload($scope, [
            '_method' => 'PATCH',
            'name_en' => 'Updated Memo Format',
            'name_lo' => 'ແບບບັນທຶກປັບປຸງ',
            'purpose' => 'Memo',
            'file' => $this->pdf('memo-draft-1.pdf'),
        ]), ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.name_en', 'Updated Memo Format')
            ->assertJsonPath('data.purpose', 'Memo')
            ->assertJsonPath('data.source.original_name', 'memo-draft-1.pdf')
            ->json('data');

        $firstFileId = $updated['template_file_id'];

        // Replace draft file with DOCX before publishing.
        $replaced = $this->post($this->templateUrl($scope, '/'.$draft['id']), $this->payload($scope, [
            '_method' => 'PATCH',
            'file' => $this->officeFile('memo-final.docx', 'word/document.xml'),
        ]), ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.source.original_name', 'memo-final.docx')
            ->assertJsonPath('data.source.format', 'DOCX')
            ->json('data');

        $this->assertNotSame($firstFileId, $replaced['template_file_id']);

        // Clear file via JSON PATCH, then verify publish is blocked again.
        $this->patchJson($this->templateUrl($scope, '/'.$draft['id']), $this->scopeData($scope) + ['clear_file' => true])
            ->assertOk()
            ->assertJsonPath('data.has_file', false);
        $this->postJson($this->templateUrl($scope, '/'.$draft['id'].'/publish'), ['reason' => 'Cleared'])
            ->assertUnprocessable();

        // Re-upload valid file and publish.
        $this->post($this->templateUrl($scope, '/'.$draft['id']), $this->payload($scope, [
            '_method' => 'PATCH',
            'file' => $this->officeFile('memo-approved.docx', 'word/document.xml'),
        ]), ['Accept' => 'application/json'])->assertOk();

        $this->postJson($this->templateUrl($scope, '/'.$draft['id'].'/publish'), ['reason' => 'Ready for staff'])->assertOk();

        // Once published, editing via PATCH or raw DB update is strictly forbidden.
        $this->patchJson($this->templateUrl($scope, '/'.$draft['id']), $this->scopeData($scope) + ['name_en' => 'Tampered'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.template.0', 'templateImmutable');

        $this->expectException(QueryException::class);
        DB::table('document_templates')->where('id', $draft['id'])->update(['name_en' => 'Raw Tamper']);
    }

    public function test_replacement_versioning_keeps_v1_available_during_v2_draft_then_supersedes_and_preserves_history(): void
    {
        [, $scope] = $this->siteFixture();

        // Create and publish V1.
        $v1File = $this->officeFile('letter-v1.docx', 'word/document.xml');
        $v1Bytes = file_get_contents($v1File->getRealPath());
        $v1 = $this->post('/api/v1/document-templates', $this->payload($scope, ['file' => $v1File]), ['Accept' => 'application/json'])
            ->assertCreated()
            ->json('data');
        $this->postJson($this->templateUrl($scope, '/'.$v1['id'].'/publish'), ['reason' => 'Initial V1 release'])->assertOk();

        // Prepare V2 replacement draft.
        $v2File = $this->officeFile('letter-v2.docx', 'word/document.xml');
        $v2Bytes = file_get_contents($v2File->getRealPath());
        $v2 = $this->post($this->templateUrl($scope, '/'.$v1['id'].'/versions'), $this->payload($scope, [
            'file' => $v2File,
        ]), ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.status', 'inactive')
            ->assertJsonPath('data.version_number', 2)
            ->assertJsonPath('data.version_label', 'V2')
            ->assertJsonPath('data.replaces_template_id', $v1['id'])
            ->json('data');

        // Duplicate draft replacement for the same current version is rejected.
        $this->post($this->templateUrl($scope, '/'.$v1['id'].'/versions'), $this->payload($scope, [
            'file' => $this->pdf('dup.pdf'),
        ]), ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.template.0', 'templateReplacementDraftExists');

        // While V2 is still a Draft, V1 remains current and downloadable in status=current; V2 is hidden.
        $currentDuringDraft = $this->getJson($this->templateUrl($scope).'&status=current')->assertOk();
        $currentDuringDraft->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $v1['id']);
        $this->assertSame($v1Bytes, $this->get($this->templateUrl($scope, '/'.$v1['id'].'/download'))->assertOk()->streamedContent());
        $this->getJson($this->templateUrl($scope, '/'.$v2['id'].'/download'))->assertNotFound();

        // V1 details exposes pending_replacement_id pointing to V2 draft.
        $this->getJson($this->templateUrl($scope, '/'.$v1['id']))
            ->assertOk()
            ->assertJsonPath('data.pending_replacement_id', $v2['id']);

        // Publish V2: V2 becomes current, V1 becomes superseded, and both files remain preserved.
        $this->postJson($this->templateUrl($scope, '/'.$v2['id'].'/publish'), ['reason' => 'Updated footer and logo'])
            ->assertOk()
            ->assertJsonPath('data.status', 'published')
            ->assertJsonPath('data.is_current', true)
            ->assertJsonPath('data.is_superseded', false);

        $this->getJson($this->templateUrl($scope).'&status=current')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $v2['id']);
        $this->getJson($this->templateUrl($scope).'&status=superseded')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $v1['id']);

        // Version history shows V2 (Published) and V1 (Superseded), and both files are intact.
        $details = $this->getJson($this->templateUrl($scope, '/'.$v2['id']))->assertOk();
        $details->assertJsonCount(2, 'versions')
            ->assertJsonPath('versions.0.id', $v2['id'])
            ->assertJsonPath('versions.0.version_label', 'V2')
            ->assertJsonPath('versions.0.is_current', true)
            ->assertJsonPath('versions.1.id', $v1['id'])
            ->assertJsonPath('versions.1.version_label', 'V1')
            ->assertJsonPath('versions.1.is_superseded', true);

        $this->assertSame($v2Bytes, $this->get($this->templateUrl($scope, '/'.$v2['id'].'/download'))->assertOk()->streamedContent());
        $this->assertSame($v1Bytes, $this->get($this->templateUrl($scope, '/'.$v1['id'].'/download'))->assertOk()->streamedContent());

        // Cannot create a replacement from already-superseded V1, but CAN create V3 from current V2.
        $this->post($this->templateUrl($scope, '/'.$v1['id'].'/versions'), $this->payload($scope), ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.template.0', 'templateNotReplaceable');

        $v3 = $this->post($this->templateUrl($scope, '/'.$v2['id'].'/versions'), $this->payload($scope, [
            'file' => $this->pdf('letter-v3.pdf'),
        ]), ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.version_number', 3)
            ->assertJsonPath('data.version_label', 'V3')
            ->json('data');

        $this->postJson($this->templateUrl($scope, '/'.$v3['id'].'/publish'), ['reason' => 'V3 PDF edition'])->assertOk();
        $this->getJson($this->templateUrl($scope, '/'.$v3['id']))->assertOk()->assertJsonCount(3, 'versions');

        // Retiring V3 stops its downloads while preserving V1/V2/V3 files and history.
        $this->postJson($this->templateUrl($scope, '/'.$v3['id'].'/retire'), $this->scopeData($scope) + ['reason' => 'Template discontinued'])
            ->assertOk()
            ->assertJsonPath('data.status', 'retired');
        $this->getJson($this->templateUrl($scope, '/'.$v3['id'].'/download'))->assertNotFound();
        $this->assertDatabaseCount('document_template_files', 3);
        $this->assertDatabaseCount('document_template_publications', 3);
    }

    public function test_concurrent_replacement_publication_conflict_is_rejected_and_protected_at_database_level(): void
    {
        [, $scope, $actor] = $this->siteFixture();

        $v1 = $this->post('/api/v1/document-templates', $this->payload($scope, ['file' => $this->pdf('v1.pdf')]), ['Accept' => 'application/json'])->assertCreated()->json('data');
        $this->postJson($this->templateUrl($scope, '/'.$v1['id'].'/publish'), ['reason' => 'Publish V1'])->assertOk();

        $v2a = $this->post($this->templateUrl($scope, '/'.$v1['id'].'/versions'), $this->payload($scope, ['file' => $this->pdf('v2a.pdf')]), ['Accept' => 'application/json'])->assertCreated()->json('data');

        // Simulate a second concurrent draft replacement targeting V1 directly at DB level.
        $v2bFileId = (string) Str::uuid();
        $v2bFile = $this->pdf('v2b.pdf');
        $bytes = file_get_contents($v2bFile->getRealPath());
        Storage::disk('documents')->put(app(AttachmentFiles::class)->templateKey($v2bFileId), $bytes);
        DocumentTemplateFile::query()->create([
            'id' => $v2bFileId,
            'scope_id' => $scope->id,
            'original_name' => 'v2b.pdf',
            'mime_type' => 'application/pdf',
            'size' => strlen($bytes),
            'sha256' => hash('sha256', $bytes),
            'uploaded_by' => $actor->id,
        ]);
        $v2b = DocumentTemplate::query()->create([
            'scope_id' => $scope->id,
            'name_en' => 'Company Letterhead',
            'name_lo' => 'ຫົວຈົດໝາຍບໍລິສັດ',
            'purpose' => 'Letter',
            'template_file_id' => $v2bFileId,
            'replaces_template_id' => $v1['id'],
            'version_number' => 2,
            'status' => 'inactive',
            'created_by' => $actor->id,
        ]);

        // First replacement publishes cleanly.
        $this->postJson($this->templateUrl($scope, '/'.$v2a['id'].'/publish'), ['reason' => 'First wins'])->assertOk();

        // Second replacement targeting the already-superseded V1 fails cleanly with 422 templateVersionConflict.
        $this->postJson($this->templateUrl($scope, '/'.$v2b->id.'/publish'), ['reason' => 'Second loses'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.template.0', 'templateVersionConflict');

        // Direct DB insert attempting duplicate supersession is also blocked by trigger/unique constraint.
        $v1PubId = DocumentTemplatePublication::query()->where('template_id', $v1['id'])->value('id');
        $this->expectException(QueryException::class);
        DB::table('document_template_publications')->insert([
            'template_id' => $v2b->id,
            'attachment_version_id' => null,
            'template_file_id' => $v2bFileId,
            'approval_submission_id' => null,
            'supersedes_publication_id' => $v1PubId,
            'version_number' => 2,
            'published_by' => $actor->id,
            'published_at' => now(),
            'reason' => 'Duplicate supersession',
            'snapshot' => json_encode(['source_type' => 'direct']),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_unauthorized_actions_and_cross_site_or_cross_company_boundaries_are_enforced_for_direct_uploads(): void
    {
        [$site, $scope, , $role] = $this->siteFixture();

        $draft = $this->post('/api/v1/document-templates', $this->payload($scope, ['file' => $this->pdf('v1.pdf')]), ['Accept' => 'application/json'])->assertCreated()->json('data');

        // Reader without templates.manage or templates.publish cannot edit, replace, publish, or download draft.
        $reader = User::factory()->create();
        OrganizationMembership::factory()->for($reader)->atSite($site)->create();
        $this->grant($reader, $scope, ['templates.view']);
        $this->signIn($reader);

        $this->patchJson($this->templateUrl($scope, '/'.$draft['id']), $this->scopeData($scope) + ['name_en' => 'Nope'])->assertForbidden();
        $this->postJson($this->templateUrl($scope, '/'.$draft['id'].'/publish'), ['reason' => 'Nope'])->assertForbidden();
        $this->getJson($this->templateUrl($scope, '/'.$draft['id'].'/download'))->assertNotFound();

        // Publish as authorized user, then verify reader CAN download published direct template but cannot replace/retire.
        $publisher = User::factory()->create();
        OrganizationMembership::factory()->for($publisher)->atSite($site)->create();
        $this->grant($publisher, $scope, ['templates.view', 'templates.manage', 'templates.publish']);
        $this->signIn($publisher);
        $this->postJson($this->templateUrl($scope, '/'.$draft['id'].'/publish'), ['reason' => 'Publish'])->assertOk();

        $this->signIn($reader);
        $this->get($this->templateUrl($scope, '/'.$draft['id'].'/download'))->assertOk();
        $this->postJson($this->templateUrl($scope, '/'.$draft['id'].'/versions'), $this->payload($scope))->assertForbidden();
        $this->postJson($this->templateUrl($scope, '/'.$draft['id'].'/retire'), $this->scopeData($scope) + ['reason' => 'Nope'])->assertForbidden();

        // Foreign site (same company and other company) cannot access, edit, replace, or download.
        foreach ([true, false] as $sameCompany) {
            $foreignSite = Site::factory()->create($sameCompany ? ['company_id' => $site->company_id] : []);
            $foreignScope = AuthorizationScope::context('site', $foreignSite->company_id, $foreignSite->id)->persist();
            $foreignAdmin = User::factory()->create();
            OrganizationMembership::factory()->for($foreignAdmin)->atSite($foreignSite)->create();
            $this->grant($foreignAdmin, $foreignScope, ['templates.view', 'templates.manage', 'templates.publish']);
            $this->signIn($foreignAdmin);

            $this->getJson($this->templateUrl($foreignScope))->assertOk()->assertJsonPath('meta.total', 0);
            $this->getJson($this->templateUrl($foreignScope, '/'.$draft['id']))->assertNotFound();
            $this->patchJson($this->templateUrl($foreignScope, '/'.$draft['id']), $this->scopeData($foreignScope) + ['name_en' => 'Cross site'])->assertNotFound();
            $this->postJson($this->templateUrl($foreignScope, '/'.$draft['id'].'/versions'), $this->payload($foreignScope))->assertNotFound();
            $this->getJson($this->templateUrl($foreignScope, '/'.$draft['id'].'/download'))->assertNotFound();
        }
    }

    public function test_global_system_administrator_manages_direct_templates_and_sees_contexts_without_site_membership(): void
    {
        $this->definitions();
        Storage::fake('documents');
        $site = Site::factory()->create();
        $scope = AuthorizationScope::context('site', $site->company_id, $site->id)->persist();

        $admin = User::factory()->create();
        $role = Role::query()->where('code', Role::SYSTEM_ADMINISTRATOR_CODE)->sole();
        UserRoleAssignment::query()->create(['user_id' => $admin->id, 'role_id' => $role->id, 'scope_id' => $role->scope_id, 'active' => true]);
        $this->assertDatabaseCount('organization_memberships', 0);
        $this->signIn($admin);

        // Administration and operational contexts both advertise template access for the global System Administrator.
        $adminContexts = $this->getJson('/api/v1/authorization/contexts?administration=1')->assertOk()->json('data');
        $siteAdminContext = collect($adminContexts)->firstWhere('scope_key', $scope->scope_key);
        $this->assertNotNull($siteAdminContext);
        $this->assertTrue($siteAdminContext['can_access_templates']);

        $opContexts = $this->getJson('/api/v1/outgoing-correspondence/contexts')->assertOk()->json('data');
        $siteOpContext = collect($opContexts)->firstWhere('site_id', $site->id);
        $this->assertNotNull($siteOpContext);
        $this->assertTrue($siteOpContext['can_access_templates']);

        // Create, edit, publish, download, and retire a direct template with zero site memberships.
        $draft = $this->post('/api/v1/document-templates', $this->payload($scope, ['file' => $this->pdf('admin-tpl.pdf')]), ['Accept' => 'application/json'])
            ->assertCreated()
            ->json('data');
        $this->patchJson($this->templateUrl($scope, '/'.$draft['id']), $this->scopeData($scope) + ['purpose' => 'Contract'])->assertOk()->assertJsonPath('data.purpose', 'Contract');
        $this->postJson($this->templateUrl($scope, '/'.$draft['id'].'/publish'), ['reason' => 'Global admin release'])->assertOk();
        $this->get($this->templateUrl($scope, '/'.$draft['id'].'/download'))->assertOk();
    }

    public function test_missing_or_corrupt_direct_template_file_fails_closed_with_409_and_audits_unavailability(): void
    {
        [, $scope] = $this->siteFixture();

        $draft = $this->post('/api/v1/document-templates', $this->payload($scope, ['file' => $this->pdf('integrity.pdf')]), ['Accept' => 'application/json'])->assertCreated()->json('data');
        $key = app(AttachmentFiles::class)->templateKey($draft['template_file_id']);
        $original = Storage::disk('documents')->get($key);

        Storage::disk('documents')->put($key, 'corrupted bytes');
        $this->postJson($this->templateUrl($scope, '/'.$draft['id'].'/publish'), ['reason' => 'Corrupt check'])->assertStatus(409);
        $this->assertDatabaseCount('document_template_publications', 0);

        Storage::disk('documents')->put($key, $original);
        $this->postJson($this->templateUrl($scope, '/'.$draft['id'].'/publish'), ['reason' => 'Restored check'])->assertOk();

        Storage::disk('documents')->delete($key);
        $this->getJson($this->templateUrl($scope, '/'.$draft['id'].'/download'))->assertStatus(409);
        $this->assertDatabaseHas('storage_events', [
            'action' => 'template.unavailable',
            'subject_id' => $draft['template_file_id'],
        ]);
    }

    public function test_migration_rollback_succeeds_when_empty_and_refuses_destructive_rollback_when_direct_templates_exist(): void
    {
        $migration = require database_path('migrations/2026_12_03_140500_support_direct_template_uploads_and_versions.php');

        // Rollback succeeds when no direct files or versioned templates exist, and up() cleanly reapplies.
        $migration->down();
        $this->assertFalse(Schema::hasTable('document_template_files'));
        $migration->up();
        $this->assertTrue(Schema::hasTable('document_template_files'));

        // Once a direct-upload template exists, rollback refuses destructive data loss.
        [, $scope] = $this->siteFixture();
        $this->post('/api/v1/document-templates', $this->payload($scope, ['file' => $this->pdf('keep.pdf')]), ['Accept' => 'application/json'])->assertCreated();

        $this->expectException(RuntimeException::class);
        $migration->down();
    }
}
