<?php

namespace Tests\Feature;

use App\Authorization\ManageNumbering;
use App\Models\AuthorizationScope;
use App\Models\DocumentCategory;
use App\Models\MasterDataAudit;
use App\Models\OrganizationMembership;
use App\Models\Permission;
use App\Models\Site;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\Concerns\InteractsWithDocumentStorage;
use Tests\Concerns\InteractsWithRbac;
use Tests\TestCase;

class DocumentRetentionTest extends TestCase
{
    use InteractsWithDocumentStorage, InteractsWithRbac, LazilyRefreshDatabase;

    public function test_category_policy_can_be_configured_cleared_and_audited_in_its_scope(): void
    {
        [$record, $actor] = $this->retentionFixture();
        $category = $record->type->category;
        $scope = $category->scope;
        $url = $this->categoryUrl($category);
        $this->getJson($this->scopedUrl('document-master-data/categories', $scope))->assertOk()
            ->assertJsonPath('data.0.retention_policy', 'unconfigured')->assertJsonPath('data.0.retention_years', null);

        $this->patchJson($url, ['retention_policy' => 'fixed', 'retention_basis' => 'registration_date', 'retention_years' => 7])
            ->assertOk()->assertJsonPath('data.retention_years', 7);
        $audit = MasterDataAudit::query()->sole();
        $this->assertSame($actor->id, $audit->actor_id);
        $this->assertSame('unconfigured', $audit->before['retention_policy']);
        $this->assertSame('fixed', $audit->after['retention_policy']);
        $this->getJson($this->scopedUrl('administration/history', $scope).'&source=master-data')->assertOk()->assertJsonFragment([
            'field' => 'retention_years', 'before' => null, 'after' => 7,
        ]);

        $this->patchJson($url, ['description_en' => 'Updated category text'])->assertOk()->assertJsonPath('data.retention_years', 7);
        $this->patchJson($url, ['retention_policy' => 'permanent'])->assertOk()->assertJsonPath('data.retention_years', null)
            ->assertJsonPath('data.retention_basis', null);
        $this->patchJson($url, ['retention_policy' => 'unconfigured'])->assertOk()->assertJsonPath('data.retention_policy', 'unconfigured');
    }

    #[TestWith([['retention_policy' => 'fixed', 'retention_years' => 5], 'retention_basis'])]
    #[TestWith([['retention_policy' => 'fixed', 'retention_basis' => 'document_date'], 'retention_years'])]
    #[TestWith([['retention_policy' => 'fixed', 'retention_basis' => 'closure_date', 'retention_years' => 5], 'retention_basis'])]
    #[TestWith([['retention_policy' => 'fixed', 'retention_basis' => 'archive_date', 'retention_years' => 5], 'retention_basis'])]
    #[TestWith([['retention_policy' => 'fixed', 'retention_basis' => 'document_date', 'retention_years' => 0], 'retention_years'])]
    #[TestWith([['retention_policy' => 'fixed', 'retention_basis' => 'document_date', 'retention_years' => 1.5], 'retention_years'])]
    #[TestWith([['retention_policy' => 'permanent', 'retention_years' => 5], 'retention_years'])]
    #[TestWith([['retention_policy' => 'unconfigured', 'retention_basis' => 'document_date'], 'retention_basis'])]
    #[TestWith([['retention_years' => 5], 'retention_policy'])]
    public function test_invalid_category_retention_policy_is_rejected_without_audit_writes(array $policy, string $field): void
    {
        [$record] = $this->retentionFixture();
        $category = $record->type->category;
        $this->patchJson($this->categoryUrl($category), $policy)->assertUnprocessable()->assertJsonValidationErrors($field);
        $this->assertSame('unconfigured', $category->fresh()->retention_policy);
        $this->assertDatabaseCount('master_data_audits', 0);
    }

    public function test_configuration_and_document_visibility_use_existing_permission_and_scope_boundaries(): void
    {
        [$record, $registrar] = $this->retentionFixture('incoming', 'confidential');
        $category = $record->type->category;
        $this->patchJson($this->categoryUrl($category), ['retention_policy' => 'permanent'])->assertOk();
        $this->register('incoming', $record, $registrar);
        $this->getJson($this->documentUrl('incoming', $record))->assertOk()
            ->assertJsonPath('retention.status', 'permanent')->assertJsonPath('retention.eligibility_date', null);

        $actor = User::factory()->create();
        OrganizationMembership::factory()->for($actor)->atSite(Site::findOrFail($category->scope->site_id))->create();
        $this->grant($actor, $category->scope, ['master-data.view', 'documents.metadata.view']);
        $this->signIn($actor);
        $this->patchJson($this->categoryUrl($category), ['retention_policy' => 'unconfigured'])->assertForbidden();
        $this->getJson($this->documentUrl('incoming', $record))->assertNotFound()->assertJsonMissingPath('retention');

        $this->grant($actor, $category->scope, ['master-data.manage']);
        $companyScope = AuthorizationScope::context('company', $category->scope->company_id)->persist();
        $foreignSite = DocumentCategory::factory()->create();
        $companyCategory = DocumentCategory::factory()->create(['scope_id' => $companyScope->id]);
        foreach ([$foreignSite, $companyCategory] as $otherCategory) {
            $this->patchJson($this->categoryUrl($otherCategory), ['retention_policy' => 'permanent'])->assertForbidden();
            $this->patchJson($this->categoryUrl($otherCategory, $category->scope), ['retention_policy' => 'permanent'])->assertNotFound();
        }
        $this->assertDatabaseCount('master_data_audits', 1);
    }

    public function test_registration_basis_uses_the_leap_day_in_laos_and_reaches_eligibility_without_changing_records(): void
    {
        $this->travelTo(CarbonImmutable::parse('2028-02-28 17:00:00', 'UTC'));
        [$record, $actor] = $this->retentionFixture('incoming');
        $this->patchJson($this->categoryUrl($record->type->category), [
            'retention_policy' => 'fixed', 'retention_years' => 1, 'retention_basis' => 'registration_date',
        ])->assertOk();
        $this->register('incoming', $record, $actor);
        $before = $record->refresh()->getAttributes();

        $this->travelTo(CarbonImmutable::parse('2029-02-27 16:59:59', 'UTC'));
        $this->getJson($this->documentUrl('incoming', $record))->assertOk()
            ->assertJsonPath('retention.commencement_date', '2028-02-29')->assertJsonPath('retention.eligibility_date', '2029-02-28')
            ->assertJsonPath('retention.status', 'in_progress');
        $this->travelTo(CarbonImmutable::parse('2029-02-27 17:00:00', 'UTC'));
        $this->getJson($this->documentUrl('incoming', $record))->assertOk()->assertJsonPath('retention.status', 'eligibility_reached');
        $this->assertSame($before, $record->fresh()->getAttributes());
        $this->assertDatabaseCount('issued_document_numbers', 1);
    }

    #[TestWith(['incoming', 'correspondence_date', '2026-10-25'])]
    #[TestWith(['outgoing', 'document_date', '2026-10-26'])]
    public function test_correspondence_document_date_and_policy_are_pinned_at_registration(string $kind, string $field, string $date): void
    {
        [$record, $actor] = $this->retentionFixture($kind);
        $url = $this->categoryUrl($record->type->category);
        $this->patchJson($url, ['retention_policy' => 'fixed', 'retention_years' => 5, 'retention_basis' => 'document_date'])->assertOk();
        $this->register($kind, $record, $actor);
        $this->patchJson($url, ['retention_policy' => 'fixed', 'retention_years' => 1, 'retention_basis' => 'registration_date'])->assertOk();
        $this->postJson($this->documentUrl($kind, $record, '/operations'), [
            'action' => 'correct_details', 'revision' => 0, 'note' => 'Correct the date on the register entry',
            'details' => [$field => '2026-10-24'],
        ])->assertOk();

        $this->getJson($this->documentUrl($kind, $record))->assertOk()->assertJsonPath('data.'.$field, '2026-10-24')
            ->assertJsonPath('retention.years', 5)->assertJsonPath('retention.basis', 'document_date')
            ->assertJsonPath('retention.commencement_date', $date)->assertJsonPath('retention.eligibility_date', '2031'.substr($date, 4));
    }

    public function test_controlled_issue_basis_awaits_release_and_uses_the_original_issue_date_after_revision(): void
    {
        $this->travelTo('2027-11-01 10:00:00');
        [$record, $actor] = $this->retentionFixture('controlled');
        $this->patchJson($this->categoryUrl($record->type->category), [
            'retention_policy' => 'fixed', 'retention_years' => 1, 'retention_basis' => 'document_date',
        ])->assertOk();
        $this->register('controlled', $record, $actor);
        $url = $this->documentUrl('controlled', $record);
        $this->getJson($url)->assertOk()->assertJsonPath('retention.status', 'awaiting_commencement')->assertJsonPath('retention.eligibility_date', null);
        $this->release($record);
        $this->postJson($this->documentUrl('controlled', $record, '/revisions'), [
            'lock_version' => $record->fresh()->lock_version, 'revision_reason' => 'New issue', 'change_description' => 'New issue date',
        ])->assertOk();
        $revision = $record->revisions()->where('revision_number', 1)->sole();
        $revision->update(['issue_date' => '2027-10-25', 'effective_date' => '2027-10-26']);
        $this->release($record);
        $this->getJson($url)->assertOk()->assertJsonPath('data.authoritative_revision_id', $revision->id)
            ->assertJsonPath('retention.commencement_date', '2026-10-25')->assertJsonPath('retention.eligibility_date', '2027-10-25');
    }

    public function test_registered_documents_without_a_policy_are_not_reclassified_and_sqlite_rollback_preserves_them(): void
    {
        [$record, $actor] = $this->retentionFixture('outgoing');
        $this->register('outgoing', $record, $actor);
        $before = $record->refresh()->getAttributes();
        if (DB::getDriverName() === 'sqlite') {
            $migration = require database_path('migrations/2026_12_03_032109_add_document_retention.php');
            $migration->down();
            $this->assertFalse(Schema::hasColumn('outgoing_correspondences', 'retention_snapshot'));
            $migration->up();
            $this->assertSame([], DB::select('PRAGMA foreign_key_check'));
        }
        $this->patchJson($this->categoryUrl($record->type->category), ['retention_policy' => 'permanent'])->assertOk();
        $this->getJson($this->documentUrl('outgoing', $record))->assertOk()
            ->assertJsonPath('retention.status', 'unconfigured')->assertJsonPath('retention.eligibility_date', null);
        $this->assertSame($before, $record->fresh()->getAttributes());
    }

    public function test_rollback_refuses_to_remove_a_recorded_policy_even_after_the_category_is_cleared(): void
    {
        [$record, $actor] = $this->retentionFixture();
        $url = $this->categoryUrl($record->type->category);
        $this->patchJson($url, ['retention_policy' => 'permanent'])->assertOk();
        $this->register('incoming', $record, $actor);
        $this->patchJson($url, ['retention_policy' => 'unconfigured'])->assertOk();

        $migration = require database_path('migrations/2026_12_03_032109_add_document_retention.php');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Rollback would remove recorded document retention obligations.');
        $migration->down();
    }

    /** @return array{Model, User} */
    private function retentionFixture(string $kind = 'incoming', string $classification = 'normal'): array
    {
        [$record, $actor, $role] = $this->fixture($kind, $classification);
        $role->permissions()->syncWithoutDetaching(Permission::query()->whereIn('key', [
            'master-data.view', 'master-data.manage', 'security.audit.view',
            'incoming.register', 'outgoing.register', 'incoming.operations.manage', 'outgoing.operations.manage',
        ])->pluck('id')->all());

        return [$record, $actor];
    }

    private function categoryUrl(DocumentCategory $category, ?AuthorizationScope $scope = null): string
    {
        return $this->scopedUrl('document-master-data/categories/'.$category->id, $scope ?? $category->scope);
    }

    private function documentUrl(string $kind, Model $record, string $suffix = ''): string
    {
        $path = $kind === 'controlled' ? 'controlled-documents' : $kind.'-correspondence';

        return '/api/v1/'.$path.'/'.$record->id.$suffix.'?'.http_build_query([
            'company_id' => $record->profile->company_id, 'site_id' => $record->profile->site_id,
        ]);
    }

    private function register(string $kind, Model $record, User $actor): void
    {
        $scope = $record->profile->documentScope()->authorizationScope();
        $numbering = app(ManageNumbering::class);
        $series = ['register_id' => $record->register_id, 'reset_policy' => 'annual', 'padding' => 4, 'active' => true];
        $numbering->save($actor, $scope, $series + ['purpose' => 'internal_register', 'prefix' => 'TEST/RETENTION/INTERNAL']);
        if ($kind === 'outgoing') {
            $numbering->save($actor, $scope, $series + ['purpose' => 'official_outgoing', 'prefix' => 'TEST/RETENTION/OFFICIAL']);
        }
        $this->postJson($this->documentUrl($kind, $record, '/register'), $kind === 'controlled' ? ['lock_version' => $record->lock_version] : [])->assertOk();
    }

    private function release(Model $record): void
    {
        $this->postJson($this->documentUrl('controlled', $record, '/release'), [
            'lock_version' => $record->fresh()->lock_version, 'revision_id' => $record->revisions()->whereNull('released_at')->sole()->id, 'reason' => 'Release for retention test',
        ])->assertOk();
    }
}
