<?php

namespace Tests\Feature;

use App\Authorization\AttachmentFiles;
use App\Authorization\DocumentFilename;
use App\Authorization\ManageControlledDocuments;
use App\Authorization\ManageIncomingCorrespondence;
use App\Authorization\ManageNumbering;
use App\Authorization\ManageOutgoingCorrespondence;
use App\Models\AttachmentVersion;
use App\Models\OrganizationMembership;
use App\Models\Permission;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Tests\Concerns\InteractsWithDocumentStorage;
use Tests\Concerns\InteractsWithRbac;
use Tests\TestCase;

class ElectronicFilingFilenameTest extends TestCase
{
    use InteractsWithDocumentStorage, InteractsWithRbac, LazilyRefreshDatabase;

    public function test_incoming_registered_download_uses_internal_number_while_draft_preserves_original_filename(): void
    {
        [$record, $actor, $role] = $this->fixture('incoming');
        $scope = $record->profile->documentScope();
        $role->permissions()->syncWithoutDetaching(Permission::query()->whereIn('key', ['incoming.register'])->pluck('id'));
        app(ManageNumbering::class)->save($actor, $scope->authorizationScope(), [
            'register_id' => $record->register_id,
            'purpose' => 'internal_register',
            'reset_policy' => 'annual',
            'prefix' => 'XPPL/IN',
            'padding' => 4,
            'active' => true,
        ]);

        $attachment = $this->postJson($this->url($record, type: 'incoming'), [
            'file' => $this->pdf('ຄວາມປອດໄພ.pdf'),
            'reason' => 'Incoming scan',
        ])->assertCreated()->json('data');
        $versionId = $attachment['versions'][0]['id'];
        $storageKey = app(AttachmentFiles::class)->key($versionId);

        // Draft without allocated number preserves safe original filename and returns filing summary.
        $this->getJson($this->url($record, type: 'incoming'))
            ->assertOk()
            ->assertJsonPath('data.0.versions.0.original_name', 'ຄວາມປອດໄພ.pdf')
            ->assertJsonPath('data.0.versions.0.download_name', 'ຄວາມປອດໄພ.pdf')
            ->assertJsonPath('filing.register', 'incoming')
            ->assertJsonPath('filing.identifier', null)
            ->assertJsonPath('filing.status', 'draft');

        $this->getJson($this->url($record, 'versions/'.$versionId.'/download', 'incoming'))
            ->assertOk()
            ->assertHeader('Content-Disposition', HeaderUtils::makeDisposition('attachment', 'ຄວາມປອດໄພ.pdf', 'document.pdf'));

        // After registration, download filename uses sanitized internal register number while preserving original_name and storage path.
        $record = app(ManageIncomingCorrespondence::class)->register($actor, $scope, (string) $record->id);
        $expectedFilename = DocumentFilename::sanitizeSegment($record->internal_number).'.pdf';

        $this->getJson($this->url($record, type: 'incoming'))
            ->assertOk()
            ->assertJsonPath('data.0.versions.0.original_name', 'ຄວາມປອດໄພ.pdf')
            ->assertJsonPath('data.0.versions.0.download_name', $expectedFilename)
            ->assertJsonPath('filing.identifier', $record->internal_number)
            ->assertJsonPath('filing.status', 'received');

        $this->getJson($this->url($record, 'versions/'.$versionId.'/download', 'incoming'))
            ->assertOk()
            ->assertHeader('Content-Disposition', HeaderUtils::makeDisposition('attachment', $expectedFilename, $expectedFilename));

        $this->assertSame('ຄວາມປອດໄພ.pdf', AttachmentVersion::findOrFail($versionId)->original_name);
        Storage::disk('documents')->assertExists($storageKey);
    }

    public function test_outgoing_download_prefers_official_number_and_falls_back_to_internal_number(): void
    {
        [$record, $actor, $role] = $this->fixture('outgoing');
        $scope = $record->profile->documentScope();
        $role->permissions()->syncWithoutDetaching(Permission::query()->whereIn('key', ['outgoing.register'])->pluck('id'));
        app(ManageNumbering::class)->save($actor, $scope->authorizationScope(), [
            'register_id' => $record->register_id,
            'purpose' => 'internal_register',
            'reset_policy' => 'annual',
            'prefix' => 'XPPL/OUT/INT',
            'padding' => 4,
            'active' => true,
        ]);
        app(ManageNumbering::class)->save($actor, $scope->authorizationScope(), [
            'register_id' => $record->register_id,
            'purpose' => 'official_outgoing',
            'reset_policy' => 'annual',
            'prefix' => 'XPPL/OUT/OFF',
            'padding' => 4,
            'active' => true,
        ]);

        $attachment = $this->postJson($this->url($record, type: 'outgoing'), [
            'file' => $this->pdf('draft letter.pdf'),
            'reason' => 'Signed letter',
        ])->assertCreated()->json('data');
        $versionId = $attachment['versions'][0]['id'];

        $record = app(ManageOutgoingCorrespondence::class)->register($actor, $scope, (string) $record->id);
        $expectedOfficial = DocumentFilename::sanitizeSegment($record->official_number).'.pdf';

        $this->getJson($this->url($record, 'versions/'.$versionId.'/download', 'outgoing'))
            ->assertOk()
            ->assertHeader('Content-Disposition', HeaderUtils::makeDisposition('attachment', $expectedOfficial, $expectedOfficial));

        // Verify fallback to internal_number when official_number is absent on a registered outgoing model.
        $internalOnly = $record->replicate();
        $internalOnly->official_number = null;
        $version = AttachmentVersion::findOrFail($versionId);
        $this->assertSame(
            DocumentFilename::sanitizeSegment($record->internal_number).'.pdf',
            DocumentFilename::forAttachment($internalOnly, $version),
        );
    }

    public function test_controlled_document_downloads_include_revision_identifiers_and_distinguish_multiple_attachments_and_versions(): void
    {
        [$record, $actor] = $this->fixture('controlled');
        $scope = $record->profile->documentScope();
        $r00 = $record->revisions()->sole();

        // Upload first attachment and replace it so v1 and v2 both exist.
        $first = $this->postJson($this->url($record, type: 'controlled', extra: ['revision_id' => $r00->id]), [
            'file' => $this->pdf('Main Procedure.pdf'),
            'reason' => 'Initial upload',
        ])->assertCreated()->json('data');
        $v1Id = $first['versions'][0]['id'];

        $replaced = $this->postJson($this->url($record, type: 'controlled', extra: ['revision_id' => $r00->id]), [
            'file' => $this->pdf('Main Procedure.pdf'),
            'reason' => 'Updated scan',
            'attachment_id' => $first['id'],
            'expected_version' => 1,
        ])->assertOk()->json('data');
        $v2Id = $replaced['versions'][1]['id'];

        // Upload a second attachment with the exact same original filename to verify zero collisions.
        $this->travel(1)->second();
        $second = $this->postJson($this->url($record, type: 'controlled', extra: ['revision_id' => $r00->id]), [
            'file' => $this->pdf('Main Procedure.pdf'),
            'reason' => 'Annex copy',
        ])->assertCreated()->json('data');
        $secondVersionId = $second['versions'][0]['id'];

        // Register and release R00.
        app(ManageNumbering::class)->save($actor, $scope->authorizationScope(), [
            'register_id' => $record->register_id,
            'purpose' => 'internal_register',
            'reset_policy' => 'annual',
            'prefix' => 'XPPL/CD',
            'padding' => 4,
            'active' => true,
        ]);
        $manager = app(ManageControlledDocuments::class);
        $record = $manager->register($actor, $scope, (string) $record->id, ['lock_version' => 1]);
        $record = $manager->release($actor, $scope, (string) $record->id, [
            'lock_version' => $record->lock_version,
            'revision_id' => $r00->id,
            'reason' => 'Release R00',
        ]);

        $codeBase = DocumentFilename::sanitizeSegment($record->document_code).'-R00';
        $expectedFirstLatest = $codeBase.'-01-Main-Procedure.pdf';
        $expectedFirstHistorical = $codeBase.'-01-Main-Procedure-v1.pdf';
        $expectedSecond = $codeBase.'-02-Main-Procedure.pdf';

        $listing = $this->getJson($this->url($record, type: 'controlled', extra: ['revision_id' => $r00->id]))->assertOk();
        $listing->assertJsonPath('filing.register', 'controlled')
            ->assertJsonPath('filing.identifier', $record->document_code.'-R00')
            ->assertJsonPath('filing.revision', 'R00')
            ->assertJsonPath('data.0.versions.0.download_name', $expectedFirstHistorical)
            ->assertJsonPath('data.0.versions.1.download_name', $expectedFirstLatest)
            ->assertJsonPath('data.1.versions.0.download_name', $expectedSecond);

        $this->getJson($this->url($record, 'versions/'.$v2Id.'/download', 'controlled', ['revision_id' => $r00->id]))
            ->assertOk()
            ->assertHeader('Content-Disposition', HeaderUtils::makeDisposition('attachment', $expectedFirstLatest, $expectedFirstLatest));
        $this->getJson($this->url($record, 'versions/'.$v1Id.'/download', 'controlled', ['revision_id' => $r00->id]))
            ->assertOk()
            ->assertHeader('Content-Disposition', HeaderUtils::makeDisposition('attachment', $expectedFirstHistorical, $expectedFirstHistorical));
        $this->getJson($this->url($record, 'versions/'.$secondVersionId.'/download', 'controlled', ['revision_id' => $r00->id]))
            ->assertOk()
            ->assertHeader('Content-Disposition', HeaderUtils::makeDisposition('attachment', $expectedSecond, $expectedSecond));

        // New draft revision R01 uses -R01 identifier cleanly when single attachment.
        $record = $manager->revise($actor, $scope, (string) $record->id, [
            'lock_version' => $record->lock_version,
            'revision_reason' => 'Annual update',
            'change_description' => 'Updated procedure',
        ]);
        $r01 = $record->revisions()->whereNull('released_at')->sole();
        $r01Attachment = $this->postJson($this->url($record, type: 'controlled', extra: ['revision_id' => $r01->id]), [
            'file' => $this->pdf('rev1.pdf'),
            'reason' => 'R01 file',
        ])->assertCreated()->json('data');
        $expectedR01 = DocumentFilename::sanitizeSegment($record->document_code).'-R01.pdf';

        $this->getJson($this->url($record, 'versions/'.$r01Attachment['versions'][0]['id'].'/download', 'controlled', ['revision_id' => $r01->id]))
            ->assertOk()
            ->assertHeader('Content-Disposition', HeaderUtils::makeDisposition('attachment', $expectedR01, $expectedR01));
    }

    public function test_unauthorized_users_do_not_receive_filing_metadata_or_confidential_identifiers(): void
    {
        [$record, $actor, $role] = $this->fixture('incoming', 'highly_confidential');
        $scope = $record->profile->documentScope();
        $role->permissions()->syncWithoutDetaching(Permission::query()->whereIn('key', ['incoming.register'])->pluck('id'));
        app(ManageNumbering::class)->save($actor, $scope->authorizationScope(), [
            'register_id' => $record->register_id,
            'purpose' => 'internal_register',
            'reset_policy' => 'annual',
            'prefix' => 'SECRET/IN',
            'padding' => 4,
            'active' => true,
        ]);
        $attachment = $this->postJson($this->url($record, type: 'incoming'), [
            'file' => $this->pdf('confidential.pdf'),
            'reason' => 'Secret',
        ])->assertCreated()->json('data');
        $record = app(ManageIncomingCorrespondence::class)->register($actor, $scope, (string) $record->id);

        $outsider = User::factory()->create();
        OrganizationMembership::factory()->for($outsider)->atSite($scope->authorizationScope()->site)->create();
        $this->grant($outsider, $scope->authorizationScope(), ['documents.metadata.view', 'documents.attachments.download']);
        $this->signIn($outsider);

        $this->getJson($this->url($record, type: 'incoming'))
            ->assertNotFound()
            ->assertDontSee($record->internal_number)
            ->assertDontSee('confidential.pdf');
        $this->getJson($this->url($record, 'versions/'.$attachment['versions'][0]['id'].'/download', 'incoming'))
            ->assertNotFound()
            ->assertDontSee($record->internal_number);
    }

    public function test_filename_sanitization_neutralizes_traversal_unsafe_chars_and_reserved_names(): void
    {
        $this->assertSame('XPPL-IN-2026-0001', DocumentFilename::sanitizeSegment('XPPL/IN\\2026:0001'));
        $this->assertSame('safe-name', DocumentFilename::sanitizeSegment('../../safe:*?"<>|name'));
        $this->assertSame('document.pdf', DocumentFilename::asciiFallback('ຄວາມປອດໄພ.pdf', 'pdf'));
        $this->assertSame('document.pdf', DocumentFilename::asciiFallback('CON.pdf', 'pdf'));
        $this->assertSame('XPPL-ADM-SOP-001-R00.pdf', DocumentFilename::asciiFallback('XPPL-ADM-SOP-001-R00.pdf', 'pdf'));
    }
}
