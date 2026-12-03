<?php

namespace Tests\Feature;

use App\Authorization\ManageNumbering;
use App\Models\AuthorizationScope;
use App\Models\ConfidentialityClearance;
use App\Models\Department;
use App\Models\DocumentAccessGrant;
use App\Models\DocumentCategory;
use App\Models\DocumentSecurityAudit;
use App\Models\DocumentType;
use App\Models\IssuedDocumentNumber;
use App\Models\NumberingSeries;
use App\Models\OrganizationMembership;
use App\Models\OutgoingCorrespondence;
use App\Models\OutgoingCorrespondenceAudit;
use App\Models\OutgoingRecipient;
use App\Models\Permission;
use App\Models\RegisterConfiguration;
use App\Models\Role;
use App\Models\Site;
use App\Models\User;
use App\Models\UserRoleAssignment;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\InteractsWithRbac;
use Tests\TestCase;

class OutgoingCorrespondenceTest extends TestCase
{
    use InteractsWithRbac, LazilyRefreshDatabase;

    /** @param list<string> $purposes
     * @return array{User, AuthorizationScope, RegisterConfiguration, DocumentType, Role}
     */
    private function fixture(array $purposes = ['internal_register', 'official_outgoing']): array
    {
        $this->travelTo(now()->setDate(2026, 10, 26));
        $this->definitions();
        config(['app.debug' => false]);
        $site = Site::factory()->create();
        $scope = AuthorizationScope::context('site', $site->company_id, $site->id)->persist();
        $actor = User::factory()->create();
        OrganizationMembership::factory()->for($actor)->atSite($site)->create();
        $role = $this->grant($actor, $scope, ['outgoing.drafts.manage', 'outgoing.register', 'documents.metadata.view', 'numbering.manage', 'numbering.issue']);
        $register = RegisterConfiguration::factory()->create(['scope_id' => $scope->id, 'register_key' => 'outgoing']);
        $category = DocumentCategory::factory()->create(['scope_id' => $scope->id]);
        $type = DocumentType::factory()->create(['scope_id' => $scope->id, 'category_id' => $category->id]);
        $type->registers()->attach($register->id, ['scope_id' => $scope->id]);
        foreach ($purposes as $purpose) {
            app(ManageNumbering::class)->save($actor, $scope, $this->seriesData($register, $purpose));
        }
        $this->signIn($actor);

        return [$actor, $scope, $register, $type, $role];
    }

    /** @return array<string, mixed> */
    private function seriesData(RegisterConfiguration $register, string $purpose): array
    {
        return ['register_id' => $register->id, 'purpose' => $purpose, 'reset_policy' => 'annual', 'prefix' => $purpose === 'internal_register' ? 'TEST/OUT' : 'TEST/OFFICIAL', 'padding' => 6, 'active' => true];
    }

    /** @return array<string, mixed> */
    private function payload(AuthorizationScope $scope, DocumentType $type): array
    {
        return ['company_id' => $scope->company_id, 'site_id' => $scope->site_id, 'type_id' => $type->id,
            'signatory_name' => 'Example signatory', 'signatory_title' => 'Example title', 'subject' => 'Synthetic outgoing subject',
            'description_lo' => 'ເອກະສານທົດສອບ', 'document_date' => '2026-10-25', 'priority' => 'normal', 'classification' => 'normal',
            'recipients' => [['kind' => 'primary', 'organization' => 'Example recipient', 'email' => 'recipient@example.test'], ['kind' => 'primary', 'organization' => 'Second recipient'], ['kind' => 'copy', 'organization' => 'Copy recipient']]];
    }

    private function url(AuthorizationScope $scope, string $suffix = ''): string
    {
        return '/api/v1/outgoing-correspondence'.$suffix.'?'.http_build_query(['company_id' => $scope->company_id, 'site_id' => $scope->site_id]);
    }

    public function test_drafts_capture_multiple_primary_and_copy_recipients_and_edit_without_consuming_numbers(): void
    {
        [, $scope, , $type] = $this->fixture();
        $body = $this->payload($scope, $type);
        $id = $this->postJson($this->url($scope), $body)->assertCreated()->assertJsonPath('data.internal_number', null)->assertJsonPath('data.official_number', null)->assertJsonCount(3, 'data.recipients')->json('data.id');
        unset($body['classification']);
        $body['subject'] = 'Revised draft';
        $body['recipients'] = [['kind' => 'primary', 'organization' => 'Reassigned recipient', 'address' => 'Example postal address']];
        $this->patchJson($this->url($scope, '/'.$id), $body)->assertOk()->assertJsonCount(1, 'data.recipients')->assertJsonPath('data.recipients.0.organization', 'Reassigned recipient');
        $this->getJson($this->url($scope, '/'.$id))->assertOk()->assertJsonPath('data.description_lo', 'ເອກະສານທົດສອບ')->assertJsonPath('audits.1.action', 'updated');
        $this->getJson($this->url($scope))->assertOk()->assertJsonPath('meta.total', 1);
        $this->assertDatabaseCount('outgoing_recipients', 1);
        $this->assertDatabaseCount('numbering_counters', 0);
        $this->assertDatabaseCount('issued_document_numbers', 0);
        $this->assertContains('recipients', OutgoingCorrespondenceAudit::query()->latest('id')->first()->changed_fields);
    }

    public function test_site_document_controller_can_create_in_an_active_department_and_cannot_use_a_foreign_scope(): void
    {
        [$actor, $scope, , $type] = $this->fixture([]);
        $actor->memberships()->sole()->update(['all_departments' => true]);
        $department = Department::factory()->for($scope->site)->create();
        $inactive = Department::factory()->for($scope->site)->create(['active' => false]);
        $sibling = Site::factory()->for($scope->company)->create();
        $otherDepartment = Department::factory()->for($sibling)->create();
        $foreignDepartment = Department::factory()->create();
        $role = Role::query()->where('code', Role::DOCUMENT_CONTROLLER_CODE)->sole();
        UserRoleAssignment::factory()->for($actor)->for($role)->for($scope, 'scope')->create();
        $body = $this->payload($scope, $type);

        $this->postJson('/api/v1/outgoing-correspondence', $body + ['department_id' => $inactive->id])->assertForbidden();
        $this->postJson('/api/v1/outgoing-correspondence', $body + ['department_id' => $otherDepartment->id])->assertUnprocessable();
        $this->postJson('/api/v1/outgoing-correspondence', array_replace($body, ['site_id' => $sibling->id, 'department_id' => $otherDepartment->id]))->assertForbidden();
        $this->postJson('/api/v1/outgoing-correspondence', array_replace($body, $foreignDepartment->only(['company_id', 'site_id']) + ['department_id' => $foreignDepartment->id]))->assertForbidden();
        $this->assertDatabaseCount('outgoing_correspondences', 0);

        $id = $this->postJson('/api/v1/outgoing-correspondence', $body + ['department_id' => $department->id])->assertCreated()->json('data.id');
        $protected = OutgoingCorrespondence::query()->findOrFail($id)->profile;
        $this->assertSame($department->id, $protected->department_id);
        $recordUrl = $this->url($scope, '/'.$id).'&department_id='.$department->id;
        $this->getJson($recordUrl)->assertOk();
        $protected->update(['restricted' => true]);
        $this->getJson($recordUrl)->assertNotFound();
        $patch = $body;
        unset($patch['classification']);
        $this->patchJson($recordUrl, $patch + ['department_id' => $department->id])->assertNotFound();

        $confidentialDraft = array_replace($body, ['department_id' => $department->id, 'classification' => 'confidential']);
        $this->postJson('/api/v1/outgoing-correspondence', $confidentialDraft)->assertForbidden();
        $administrator = User::factory()->create();
        $administratorRole = Role::query()->where('code', Role::SYSTEM_ADMINISTRATOR_CODE)->sole();
        UserRoleAssignment::factory()->for($administrator)->for($administratorRole)->for(AuthorizationScope::context('global'), 'scope')->create();
        $this->signIn($administrator);
        $confidentialId = $this->postJson('/api/v1/outgoing-correspondence', $confidentialDraft)->assertCreated()->json('data.id');
        $this->signIn($actor);
        $confidential = OutgoingCorrespondence::query()->findOrFail($confidentialId)->profile;
        $confidentialUrl = $this->url($scope, '/'.$confidentialId).'&department_id='.$department->id;
        $this->getJson($confidentialUrl)->assertNotFound();
        ConfidentialityClearance::factory()->forProfile($confidential)->create(['user_id' => $actor->id, 'department_id' => null]);
        $this->getJson($confidentialUrl)->assertNotFound();
        ConfidentialityClearance::factory()->forProfile($confidential)->create(['user_id' => $actor->id]);
        $this->getJson($confidentialUrl)->assertOk();
    }

    public function test_department_only_document_controller_and_viewer_are_limited_by_membership_and_permissions(): void
    {
        [, $scope, , $type] = $this->fixture([]);
        $department = Department::factory()->for($scope->site)->create();
        $sibling = Department::factory()->for($scope->site)->create();
        $controller = User::factory()->create();
        OrganizationMembership::factory()->for($controller)->inDepartment($department)->create();
        $role = Role::query()->where('code', Role::DOCUMENT_CONTROLLER_CODE)->sole();
        UserRoleAssignment::factory()->for($controller)->for($role)->for($scope, 'scope')->create();
        $this->signIn($controller);
        $this->getJson('/api/v1/outgoing-correspondence/contexts')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.department_id', $department->id);
        $this->postJson('/api/v1/outgoing-correspondence', $this->payload($scope, $type) + ['department_id' => $sibling->id])->assertForbidden();
        $id = $this->postJson('/api/v1/outgoing-correspondence', $this->payload($scope, $type) + ['department_id' => $department->id])->assertCreated()->json('data.id');

        $viewer = User::factory()->create();
        OrganizationMembership::factory()->for($viewer)->atSite($scope->site)->create(['all_departments' => true]);
        $viewerRole = Role::query()->where('code', 'VIEWER')->sole();
        UserRoleAssignment::factory()->for($viewer)->for($viewerRole)->for($scope, 'scope')->create();
        $this->signIn($viewer);
        $this->getJson($this->url($scope, '/'.$id).'&department_id='.$department->id)->assertOk();
        $this->postJson('/api/v1/outgoing-correspondence', $this->payload($scope, $type) + ['department_id' => $department->id])->assertForbidden();
    }

    public function test_registration_issues_two_distinct_numbers_atomically_and_protects_identity_recipients_and_history(): void
    {
        [$actor, $scope, , $type] = $this->fixture();
        $body = $this->payload($scope, $type);
        $id = $this->postJson($this->url($scope), $body)->json('data.id');
        $this->postJson($this->url($scope, '/'.$id.'/register'))->assertOk()->assertJsonPath('data.internal_number', 'TEST/OUT/2026/000001')->assertJsonPath('data.official_number', 'TEST/OFFICIAL/2026/000001')->assertJsonPath('data.registered_by', $actor->id);
        $this->postJson($this->url($scope, '/'.$id.'/register'))->assertUnprocessable()->assertJsonPath('errors.outgoing.0', 'outgoingAlreadyRegistered');
        unset($body['classification']);
        $this->patchJson($this->url($scope, '/'.$id), $body)->assertUnprocessable();
        foreach ([fn () => DB::table('outgoing_correspondences')->where('id', $id)->update(['official_number' => 'FORGED']),
            fn () => DB::table('outgoing_recipients')->where('correspondence_id', $id)->delete(),
            fn () => DB::table('outgoing_recipients')->where('correspondence_id', $id)->update(['organization' => 'FORGED']),
            fn () => DB::table('outgoing_recipients')->insert(['correspondence_id' => $id, 'kind' => 'copy', 'organization' => 'FORGED']),
            fn () => DB::table('outgoing_correspondence_audits')->delete(), fn () => DB::table('outgoing_registration_links')->delete(),
        ] as $mutation) {
            try {
                $mutation();
                $this->fail('Registered outgoing identity or history was changed.');
            } catch (QueryException) {
            }
        }
        $this->assertDatabaseCount('issued_document_numbers', 2);
        $this->assertDatabaseCount('outgoing_registration_links', 2);
        $this->assertSame([1, 1], DB::table('numbering_counters')->orderBy('series_id')->pluck('value')->map(fn (mixed $value): int => (int) $value)->all());
        $this->assertSame(['created', 'registered'], OutgoingCorrespondenceAudit::query()->orderBy('id')->pluck('action')->all());
    }

    #[TestWith(['audit'])]
    #[TestWith(['official_ledger'])]
    #[TestWith(['internal_ledger'])]
    public function test_registration_failure_rolls_back_both_counters_identity_and_all_issuance_history(string $boundary): void
    {
        [, $scope, , $type] = $this->fixture();
        $id = $this->postJson($this->url($scope), $this->payload($scope, $type))->json('data.id');
        $event = 'eloquent.creating: '.($boundary === 'audit' ? OutgoingCorrespondenceAudit::class : IssuedDocumentNumber::class);
        $calls = 0;
        app('events')->listen($event, function () use (&$calls, $boundary): ?bool {
            $calls++;

            return $calls === ($boundary === 'internal_ledger' ? 2 : 1) ? false : null;
        });
        try {
            $this->postJson($this->url($scope, '/'.$id.'/register'))->assertInternalServerError();
        } finally {
            app('events')->forget($event);
        }
        $this->assertDatabaseHas('outgoing_correspondences', ['id' => $id, 'status' => 'draft', 'internal_number' => null, 'official_number' => null]);
        $this->assertDatabaseCount('numbering_counters', 0);
        $this->assertDatabaseCount('issued_document_numbers', 0);
        $this->assertDatabaseCount('outgoing_registration_links', 0);
        $this->assertDatabaseCount('outgoing_correspondence_audits', 1);
        $this->postJson($this->url($scope, '/'.$id.'/register'))->assertOk()->assertJsonPath('data.official_number', 'TEST/OFFICIAL/2026/000001');
    }

    #[TestWith(['missing'])]
    #[TestWith(['inactive'])]
    #[TestWith(['type'])]
    public function test_both_required_series_and_current_master_applicability_are_checked_before_registration(string $kind): void
    {
        [$actor, $scope, $register, $type] = $this->fixture($kind === 'missing' ? ['internal_register'] : ['internal_register', 'official_outgoing']);
        $id = $this->postJson($this->url($scope), $this->payload($scope, $type))->json('data.id');
        if ($kind === 'inactive') {
            $series = NumberingSeries::query()->where('register_id', $register->id)->where('purpose', 'official_outgoing')->sole();
            app(ManageNumbering::class)->save($actor, $scope, ['prefix' => 'TEST/OFFICIAL', 'padding' => 6, 'active' => false, 'change_reason' => 'Test disabled series'], (string) $series->id);
        } elseif ($kind === 'type') {
            $type->update(['active' => false]);
        }
        $this->postJson($this->url($scope, '/'.$id.'/register'))->assertUnprocessable();
        $this->assertDatabaseCount('numbering_counters', 0);
        $this->assertDatabaseCount('issued_document_numbers', 0);
    }

    #[TestWith([['recipients' => [['kind' => 'copy', 'organization' => 'Only copies']]], 'recipients'])]
    #[TestWith([['recipients' => [['kind' => 'primary', 'organization' => '', 'email' => 'invalid', 'id' => 99]]], 'recipients.0'])]
    #[TestWith([['document_date' => '03/04/2026'], 'document_date'])]
    #[TestWith([['internal_number' => 'FORGED', 'official_number' => 'FORGED', 'status' => 'registered'], 'official_number'])]
    public function test_invalid_recipients_and_client_supplied_numbers_are_rejected_without_persistence(array $invalid, string $field): void
    {
        [, $scope, , $type] = $this->fixture();
        $this->postJson($this->url($scope), array_replace($this->payload($scope, $type), $invalid))->assertUnprocessable()->assertJsonValidationErrors($field);
        $this->assertDatabaseCount('outgoing_correspondences', 0);
        $this->assertDatabaseCount('document_security_profiles', 0);
    }

    public function test_recipient_persistence_failure_restores_the_previous_draft_and_audit(): void
    {
        [, $scope, , $type] = $this->fixture();
        $body = $this->payload($scope, $type);
        $id = $this->postJson($this->url($scope), $body)->json('data.id');
        unset($body['classification']);
        $body['subject'] = 'Must not persist';
        $event = 'eloquent.creating: '.OutgoingRecipient::class;
        $body['recipients'][0]['organization'] = 'Changed recipient';
        app('events')->listen($event, fn () => false);
        try {
            $this->patchJson($this->url($scope, '/'.$id), $body)->assertInternalServerError();
        } finally {
            app('events')->forget($event);
        }
        $this->assertDatabaseHas('outgoing_correspondences', ['id' => $id, 'subject' => 'Synthetic outgoing subject']);
        $this->assertDatabaseCount('outgoing_recipients', 3);
        $this->assertDatabaseCount('outgoing_correspondence_audits', 1);
    }

    #[TestWith(['outgoing.register'])]
    #[TestWith(['numbering.issue'])]
    #[TestWith(['documents.metadata.view'])]
    public function test_registration_requires_each_operational_permission(string $missing): void
    {
        [, $scope, , $type, $role] = $this->fixture();
        $id = $this->postJson($this->url($scope), $this->payload($scope, $type))->json('data.id');
        $role->permissions()->detach(Permission::query()->where('key', $missing)->value('id'));
        $this->postJson($this->url($scope, '/'.$id.'/register'))->assertForbidden();
        $this->assertDatabaseCount('issued_document_numbers', 0);
        $this->assertDatabaseCount('numbering_counters', 0);
    }

    public function test_exact_department_membership_cross_site_records_and_master_data_are_enforced(): void
    {
        [$actor, $scope, , $type] = $this->fixture();
        $body = $this->payload($scope, $type);
        $department = Department::factory()->create(['company_id' => $scope->company_id, 'site_id' => $scope->site_id]);
        $body['department_id'] = $department->id;
        $this->postJson($this->url($scope), $body)->assertForbidden();
        OrganizationMembership::factory()->for($actor)->inDepartment($department)->create();
        $id = $this->postJson($this->url($scope), $body)->assertCreated()->json('data.id');
        $this->getJson($this->url($scope, '/'.$id))->assertNotFound();
        $this->getJson($this->url($scope, '/'.$id).'&department_id='.$department->id)->assertOk();
        [, $foreign, , $foreignType] = $this->fixture([]);
        $this->getJson($this->url($foreign, '/'.$id))->assertNotFound();
        $this->postJson($this->url($foreign), $this->payload($foreign, $type))->assertUnprocessable()->assertJsonValidationErrors('type_id');
        $this->getJson($this->url($foreign, '/lookups'))->assertOk()->assertJsonPath('data.0.id', $foreignType->id);
    }

    public function test_workflow_lookups_and_draft_validation_exclude_types_not_mapped_to_outgoing(): void
    {
        [, $scope, , $type] = $this->fixture();
        $incoming = RegisterConfiguration::factory()->create(['scope_id' => $scope->id, 'register_key' => 'incoming']);
        $otherType = DocumentType::factory()->create(['scope_id' => $scope->id, 'category_id' => $type->category_id]);
        $otherType->registers()->attach($incoming->id, ['scope_id' => $scope->id]);

        $this->getJson($this->url($scope, '/lookups'))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $type->id);
        $this->postJson($this->url($scope), $this->payload($scope, $otherType))->assertUnprocessable()->assertJsonPath('errors.type_id.0', 'outgoingInvalidType');
        $this->assertDatabaseCount('outgoing_correspondences', 0);
    }

    public function test_highly_confidential_access_requires_clearance_and_allowlist_while_global_administrator_is_audited(): void
    {
        [$admin, $scope, , $type] = $this->fixture();
        $role = Role::query()->where('code', 'SECURITY_ADMINISTRATOR')->sole();
        UserRoleAssignment::query()->create(['user_id' => $admin->id, 'role_id' => $role->id, 'scope_id' => AuthorizationScope::context('global')->id, 'active' => true]);
        OrganizationMembership::query()->update(['active' => false]);
        $id = $this->postJson($this->url($scope), array_replace($this->payload($scope, $type), ['classification' => 'highly_confidential']))->assertCreated()->json('data.id');
        $this->postJson($this->url($scope, '/'.$id.'/register'))->assertOk();
        $this->assertTrue(DocumentSecurityAudit::query()->where('reason', 'system_administrator')->exists());
        $reader = User::factory()->create();
        OrganizationMembership::factory()->for($reader)->atSite($scope->site)->create();
        $this->grant($reader, $scope, ['documents.metadata.view', 'outgoing.drafts.manage', 'outgoing.register', 'numbering.issue']);
        $this->signIn($reader);
        $profile = OutgoingCorrespondence::query()->findOrFail($id)->profile;
        $this->getJson($this->url($scope, '/'.$id))->assertNotFound();
        ConfidentialityClearance::factory()->forProfile($profile)->create(['user_id' => $reader->id]);
        $this->getJson($this->url($scope, '/'.$id))->assertNotFound();
        $grant = DocumentAccessGrant::factory()->create(['profile_id' => $profile->id, 'user_id' => $reader->id, 'operation' => 'metadata']);
        $this->getJson($this->url($scope, '/'.$id))->assertOk();
        $grant->update(['active' => false]);
        $this->getJson($this->url($scope))->assertOk()->assertJsonPath('meta.total', 0);
        $this->postJson($this->url($scope, '/'.$id.'/register'))->assertNotFound();
    }

    public function test_unauthenticated_and_read_only_users_cannot_create_drafts(): void
    {
        $this->getJson('/api/v1/outgoing-correspondence/contexts')->assertUnauthorized();
        [, $scope, , $type, $role] = $this->fixture();
        $role->permissions()->detach(Permission::query()->where('key', 'outgoing.drafts.manage')->value('id'));
        $this->postJson($this->url($scope), $this->payload($scope, $type))->assertForbidden();
        $this->assertDatabaseCount('outgoing_correspondences', 0);
    }

    public function test_register_search_filters_subject_and_recipient_before_counting(): void
    {
        [, $scope, , $type] = $this->fixture();
        $this->postJson($this->url($scope), array_replace($this->payload($scope, $type), ['subject' => 'Unique search subject']))->assertCreated();
        $this->postJson($this->url($scope), array_replace($this->payload($scope, $type), ['subject' => 'Different subject']))->assertCreated();

        $this->getJson($this->url($scope).'&search=Unique%20search')->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.subject', 'Unique search subject');
        $this->getJson($this->url($scope).'&search=Example%20recipient')->assertOk()->assertJsonPath('meta.total', 2);
        $this->getJson($this->url($scope).'&search=No%20matching%20document')->assertOk()->assertJsonPath('meta.total', 0)->assertJsonPath('data', []);
    }

    public function test_all_authorized_departments_listing_enforces_scope_confidentiality_and_preserves_single_department_rules(): void
    {
        [$actor, $scope, , $type] = $this->fixture();
        $site = $scope->site;
        $it = Department::factory()->for($site)->create(['code' => 'IT', 'name_en' => 'IT Department', 'name_lo' => 'ພະແນກໄອທີ']);
        $adm = Department::factory()->for($site)->create(['code' => 'ADM', 'name_en' => 'Administration', 'name_lo' => 'ພະແນກບໍລິຫານ']);
        $actor->memberships()->sole()->update(['all_departments' => true]);

        $siteDoc = $this->postJson($this->url($scope), array_replace($this->payload($scope, $type), ['subject' => 'Site-wide outgoing']))->assertCreated()->json('data');
        $itDoc = $this->postJson($this->url($scope), array_replace($this->payload($scope, $type), ['department_id' => $it->id, 'subject' => 'IT outgoing']))->assertCreated()->json('data');
        $admDoc = $this->postJson($this->url($scope), array_replace($this->payload($scope, $type), ['department_id' => $adm->id, 'subject' => 'ADM outgoing']))->assertCreated()->json('data');

        $admin = User::factory()->create();
        UserRoleAssignment::query()->create(['user_id' => $admin->id, 'role_id' => Role::query()->where('code', Role::SYSTEM_ADMINISTRATOR_CODE)->value('id'), 'scope_id' => AuthorizationScope::context('global')->id, 'active' => true]);
        $this->signIn($admin);
        $secretItDoc = $this->postJson($this->url($scope), array_replace($this->payload($scope, $type), ['department_id' => $it->id, 'subject' => 'Restricted IT outgoing', 'classification' => 'highly_confidential']))->assertCreated()->json('data');

        $foreignSite = Site::factory()->create();
        $foreignScope = AuthorizationScope::context('site', $foreignSite->company_id, $foreignSite->id)->persist();
        $foreignRegister = RegisterConfiguration::factory()->create(['scope_id' => $foreignScope->id, 'register_key' => 'outgoing']);
        $foreignCategory = DocumentCategory::factory()->create(['scope_id' => $foreignScope->id]);
        $foreignType = DocumentType::factory()->create(['scope_id' => $foreignScope->id, 'category_id' => $foreignCategory->id]);
        $foreignType->registers()->attach($foreignRegister->id, ['scope_id' => $foreignScope->id]);
        OrganizationMembership::factory()->for($admin)->atSite($foreignSite)->create();
        $this->postJson($this->url($foreignScope), array_replace($this->payload($foreignScope, $foreignType), ['subject' => 'Foreign site outgoing']))->assertCreated();

        $this->signIn($actor);
        $allUrl = $this->url($scope).'&all_departments=1';
        $all = $this->getJson($allUrl)->assertOk()->assertJsonPath('meta.total', 3)->assertDontSee('Restricted IT outgoing')->assertDontSee('Foreign site outgoing')->json('data');
        $this->assertEqualsCanonicalizing([$siteDoc['id'], $itDoc['id'], $admDoc['id']], array_column($all, 'id'));
        $byId = collect($all)->keyBy('id');
        $this->assertNull($byId[$siteDoc['id']]['department']);
        $this->assertSame('IT Department', $byId[$itDoc['id']]['department']['name_en']);
        $this->assertSame('ພະແນກໄອທີ', $byId[$itDoc['id']]['department']['name_lo']);

        // Single-department and site-wide-only queries remain exact.
        $this->getJson($this->url($scope))->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $siteDoc['id']);
        $this->getJson($this->url($scope).'&department_id='.$it->id)->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $itDoc['id']);

        // Contradictory scope parameters and sentinel mutations are rejected.
        $this->getJson($allUrl.'&department_id='.$it->id)->assertUnprocessable()->assertJsonValidationErrors('department_id');
        $this->getJson($this->url($scope, '/export').'&all_departments=1&department_id='.$it->id)->assertUnprocessable()->assertJsonValidationErrors('department_id');
        $this->getJson($this->url($scope, '/'.$itDoc['id']).'&all_departments=1')->assertUnprocessable()->assertJsonValidationErrors('all_departments');
        $this->postJson($allUrl, array_replace($this->payload($scope, $type), ['subject' => 'Must fail sentinel']))->assertUnprocessable()->assertJsonValidationErrors('all_departments');

        // Detail access requires concrete authorized department context.
        $this->getJson($this->url($scope, '/'.$itDoc['id']))->assertNotFound();
        $this->getJson($this->url($scope, '/'.$itDoc['id']).'&department_id='.$it->id)->assertOk()->assertJsonPath('data.id', $itDoc['id']);

        // Single-department user cannot broaden access using all_departments=1.
        $itUser = User::factory()->create();
        OrganizationMembership::factory()->for($itUser)->inDepartment($it)->create();
        $this->grant($itUser, $scope, ['documents.metadata.view']);
        $this->signIn($itUser);
        $this->getJson($allUrl)->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $itDoc['id'])->assertDontSee('ADM outgoing')->assertDontSee('Site-wide outgoing')->assertDontSee('Restricted IT outgoing');

        // Confidentiality clearance alone is insufficient; both clearance and metadata grant are required.
        $secretProfile = OutgoingCorrespondence::query()->findOrFail($secretItDoc['id'])->profile;
        ConfidentialityClearance::factory()->forProfile($secretProfile)->create(['user_id' => $itUser->id]);
        $this->getJson($allUrl)->assertOk()->assertJsonPath('meta.total', 1)->assertDontSee('Restricted IT outgoing');
        DocumentAccessGrant::factory()->create(['profile_id' => $secretProfile->id, 'user_id' => $itUser->id, 'operation' => 'metadata']);
        $this->getJson($allUrl)->assertOk()->assertJsonPath('meta.total', 2)->assertSee('Restricted IT outgoing');
        $this->getJson($this->url($foreignScope).'&all_departments=1')->assertForbidden();

        // Multi-department user sees only their explicitly assigned departments.
        $multiUser = User::factory()->create();
        OrganizationMembership::factory()->for($multiUser)->inDepartment($it)->create();
        OrganizationMembership::factory()->for($multiUser)->inDepartment($adm)->create();
        $this->grant($multiUser, $scope, ['documents.metadata.view']);
        $this->signIn($multiUser);
        $multiRows = $this->getJson($allUrl)->assertOk()->assertJsonPath('meta.total', 2)->assertDontSee('Site-wide outgoing')->json('data');
        $this->assertEqualsCanonicalizing([$itDoc['id'], $admDoc['id']], array_column($multiRows, 'id'));

        // Site-wide-only user sees only site-wide records; missing permission or revoked membership is forbidden.
        $siteUser = User::factory()->create();
        OrganizationMembership::factory()->for($siteUser)->atSite($site)->create();
        $siteRole = $this->grant($siteUser, $scope, ['documents.metadata.view']);
        $this->signIn($siteUser);
        $this->getJson($allUrl)->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $siteDoc['id']);
        $siteRole->permissions()->detach(Permission::query()->where('key', 'documents.metadata.view')->value('id'));
        $this->getJson($allUrl)->assertForbidden();
        $this->grant($siteUser, $scope, ['documents.metadata.view']);
        $siteUser->memberships()->sole()->update(['active' => false]);
        $this->getJson($allUrl)->assertForbidden();
    }

    public function test_all_authorized_departments_listing_and_exports_support_filters_pagination_and_authorization(): void
    {
        [$actor, $scope, $register, $type] = $this->fixture();
        $site = $scope->site;
        $it = Department::factory()->for($site)->create(['code' => 'IT', 'name_en' => 'IT Department', 'name_lo' => 'ພະແນກໄອທີ']);
        $adm = Department::factory()->for($site)->create(['code' => 'ADM', 'name_en' => 'Administration', 'name_lo' => 'ພະແນກບໍລິຫານ']);
        $actor->memberships()->sole()->update(['all_departments' => true]);

        $secondType = DocumentType::factory()->create(['scope_id' => $scope->id, 'category_id' => $type->category_id, 'name_en' => 'Official Letter', 'name_lo' => 'ໜັງສືທາງການ']);
        $secondType->registers()->attach($register->id, ['scope_id' => $scope->id]);

        $siteDoc = $this->postJson($this->url($scope), array_replace($this->payload($scope, $type), ['subject' => 'Alpha site dispatch', 'recipients' => [['kind' => 'copy', 'organization' => 'A copy'], ['kind' => 'primary', 'organization' => 'Zulu recipient'], ['kind' => 'primary', 'organization' => 'A second primary']]]))->assertCreated()->json('data');
        $itDraft = $this->postJson($this->url($scope), array_replace($this->payload($scope, $secondType), ['department_id' => $it->id, 'subject' => 'Beta IT official letter', 'recipients' => [['kind' => 'copy', 'organization' => 'A copy'], ['kind' => 'primary', 'organization' => 'Bravo recipient'], ['kind' => 'primary', 'organization' => 'A second primary']]]))->assertCreated()->json('data');
        $itDoc = $this->postJson($this->url($scope, '/'.$itDraft['id'].'/register').'&department_id='.$it->id)->assertOk()->json('data');
        $admDoc = $this->postJson($this->url($scope), array_replace($this->payload($scope, $type), ['department_id' => $adm->id, 'subject' => 'Gamma ADM memo', 'recipients' => [['kind' => 'copy', 'organization' => 'A copy'], ['kind' => 'primary', 'organization' => 'Delta recipient'], ['kind' => 'primary', 'organization' => 'A second primary']]]))->assertCreated()->json('data');

        $admin = User::factory()->create();
        UserRoleAssignment::query()->create(['user_id' => $admin->id, 'role_id' => Role::query()->where('code', Role::SYSTEM_ADMINISTRATOR_CODE)->value('id'), 'scope_id' => AuthorizationScope::context('global')->id, 'active' => true]);
        $this->signIn($admin);
        $this->postJson($this->url($scope), array_replace($this->payload($scope, $secondType), ['department_id' => $it->id, 'subject' => 'Secret IT letter', 'classification' => 'highly_confidential']))->assertCreated();

        $this->signIn($actor);
        $allUrl = $this->url($scope).'&all_departments=1';
        $page1 = $this->getJson($allUrl.'&per_page=2&page=1')->assertOk()->assertJsonPath('meta.total', 3)->assertJsonPath('meta.current_page', 1)->assertJsonCount(2, 'data')->json('data');
        $page2 = $this->getJson($allUrl.'&per_page=2&page=2')->assertOk()->assertJsonPath('meta.total', 3)->assertJsonPath('meta.current_page', 2)->assertJsonCount(1, 'data')->json('data');
        $this->assertCount(3, array_unique([...array_column($page1, 'id'), ...array_column($page2, 'id')]));

        // Search, status, and document type filters work across authorized departments.
        $this->getJson($allUrl.'&type_id='.$secondType->id)->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $itDoc['id']);
        $this->getJson($allUrl.'&filter_status=registered')->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $itDoc['id']);
        $this->getJson($allUrl.'&filter_status=draft')->assertOk()->assertJsonPath('meta.total', 2);
        $this->getJson($allUrl.'&search=Beta')->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $itDoc['id']);

        $this->assertSame([$admDoc['id'], $itDoc['id']], array_column($page1, 'id'));
        $sorted = $this->getJson($allUrl.'&per_page=2&sort_by=subject&sort_direction=asc')->assertOk()->assertJsonPath('meta.total', 3)->json('data');
        $this->assertSame([$siteDoc['id'], $itDoc['id']], array_column($sorted, 'id'));
        $this->getJson($allUrl.'&per_page=2&page=2&sort_by=subject&sort_direction=asc')->assertOk()->assertJsonPath('data.0.id', $admDoc['id']);
        $this->getJson($allUrl.'&filter_status=draft&sort_by=subject&sort_direction=desc')->assertOk()
            ->assertJsonPath('data.0.id', $admDoc['id'])->assertJsonPath('data.1.id', $siteDoc['id']);
        $this->getJson($allUrl.'&per_page=1&page=2&sort_by=document_date&sort_direction=asc')->assertOk()->assertJsonPath('data.0.id', $itDoc['id']);
        $this->getJson($allUrl.'&sort_by=department&sort_direction=asc')->assertOk()->assertJsonPath('data.0.id', $admDoc['id'])->assertJsonPath('data.2.id', $siteDoc['id']);
        $this->getJson($allUrl.'&sort_by=department&sort_direction=desc')->assertOk()->assertJsonPath('data.0.id', $itDoc['id'])->assertJsonPath('data.2.id', $siteDoc['id']);
        $this->getJson($allUrl.'&sort_by=numbers&sort_direction=desc')->assertOk()->assertJsonPath('data.0.id', $itDoc['id']);
        $this->getJson($allUrl.'&sort_by=status_label&sort_direction=desc')->assertOk()->assertJsonPath('data.0.id', $itDoc['id']);
        $this->getJson($allUrl.'&sort_by=profile_id&sort_direction=asc')->assertUnprocessable()->assertJsonValidationErrors('sort_by');
        $this->getJson($allUrl.'&sort_by=subject&sort_direction='.urlencode('desc, scope_id'))->assertUnprocessable()->assertJsonValidationErrors('sort_direction');
        $this->getJson($allUrl.'&sort_by=subject')->assertUnprocessable()->assertJsonValidationErrors('sort_direction');
        $this->getJson($allUrl.'&sort_by=recipient&sort_direction=asc')->assertOk()->assertJsonPath('meta.total', 3)
            ->assertJsonPath('data.0.id', $itDoc['id'])->assertJsonPath('data.1.id', $admDoc['id'])->assertJsonPath('data.2.id', $siteDoc['id']);

        // Excel export with all_departments=1 includes all matching authorized rows across departments and excludes confidential rows.
        $xlsxAll = $this->get($this->url($scope, '/export').'&all_departments=1&format=xlsx&sort_by=subject&sort_direction=asc')->assertOk()->getContent();
        $path = tempnam(sys_get_temp_dir(), 'dcms-out-all-');
        try {
            file_put_contents($path, $xlsxAll);
            $book = IOFactory::load($path);
            $sheet = $book->getActiveSheet();
            $this->assertSame(10, $sheet->getHighestDataRow());
            $subjects = [$sheet->getCell('C8')->getValue(), $sheet->getCell('C9')->getValue(), $sheet->getCell('C10')->getValue()];
            $this->assertSame(['Alpha site dispatch', 'Beta IT official letter', 'Gamma ADM memo'], $subjects);
            $this->assertStringContainsString('All authorized departments', (string) $sheet->getCell('A2')->getValue());
            $book->disconnectWorksheets();
        } finally {
            unlink($path);
        }

        // Filtered Excel export includes only matching applied filter rows.
        $xlsxFiltered = $this->get($this->url($scope, '/export').'&all_departments=1&type_id='.$secondType->id.'&filter_status=registered&format=xlsx')->assertOk()->getContent();
        $filteredPath = tempnam(sys_get_temp_dir(), 'dcms-out-filtered-');
        try {
            file_put_contents($filteredPath, $xlsxFiltered);
            $book = IOFactory::load($filteredPath);
            $sheet = $book->getActiveSheet();
            $this->assertSame(8, $sheet->getHighestDataRow());
            $this->assertSame('Beta IT official letter', $sheet->getCell('C8')->getValue());
            $this->assertStringContainsString('Official Letter', (string) $sheet->getCell('A4')->getValue());
            $book->disconnectWorksheets();
        } finally {
            unlink($filteredPath);
        }

        // PDF export succeeds with all_departments=1 and applied filters.
        $pdf = $this->get($this->url($scope, '/export').'&all_departments=1&type_id='.$secondType->id.'&format=pdf')->assertOk()->getContent();
        $this->assertStringStartsWith('%PDF-', $pdf);

        // Department-restricted user export with all_departments=1 includes ONLY their authorized department's non-restricted records.
        $itUser = User::factory()->create();
        OrganizationMembership::factory()->for($itUser)->inDepartment($it)->create();
        $this->grant($itUser, $scope, ['documents.metadata.view']);
        $this->signIn($itUser);
        $itXlsx = $this->get($this->url($scope, '/export').'&all_departments=1&format=xlsx')->assertOk()->getContent();
        $itPath = tempnam(sys_get_temp_dir(), 'dcms-out-it-');
        try {
            file_put_contents($itPath, $itXlsx);
            $book = IOFactory::load($itPath);
            $sheet = $book->getActiveSheet();
            $this->assertSame(8, $sheet->getHighestDataRow());
            $this->assertSame('Beta IT official letter', $sheet->getCell('C8')->getValue());
            $book->disconnectWorksheets();
        } finally {
            unlink($itPath);
        }
    }
}
