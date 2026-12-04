<?php

namespace Tests\Feature;

use App\Authorization\DocumentApprovals;
use App\Authorization\ManageApprovalWorkflows;
use App\Authorization\ManageAttachments;
use App\Authorization\ManageControlledDocuments;
use App\Authorization\ManageNumbering;
use App\Authorization\TemplateCatalogue;
use App\Models\AuthorizationScope;
use App\Models\Company;
use App\Models\ConfidentialityClearance;
use App\Models\Department;
use App\Models\DocumentAccessGrant;
use App\Models\OrganizationMembership;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Site;
use App\Models\User;
use App\Models\UserRoleAssignment;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\InteractsWithDocumentStorage;
use Tests\Concerns\InteractsWithRbac;
use Tests\TestCase;

class TemplateWorkspaceAccessTest extends TestCase
{
    use InteractsWithDocumentStorage, InteractsWithRbac, LazilyRefreshDatabase;

    private function assignStandardRole(User $user, string $roleCode, AuthorizationScope $scope): void
    {
        $role = Role::query()->where('code', $roleCode)->sole();
        $persisted = $scope->persist();
        UserRoleAssignment::query()->create([
            'user_id' => $user->id,
            'role_id' => $role->id,
            'scope_id' => $persisted->id,
            'active' => true,
        ]);
    }

    private function templateUrl(AuthorizationScope $scope, string $suffix = ''): string
    {
        return $this->scopedUrl('document-templates'.$suffix, $scope);
    }

    /** @return array<string, mixed> */
    private function payload(AuthorizationScope $scope, array $overrides = []): array
    {
        return $this->scopeData($scope) + array_replace([
            'name_en' => 'Workspace Standard Template',
            'name_lo' => 'ແບບເອກະສານມາດຕະຖານ',
            'description_en' => 'Published PDF template',
            'description_lo' => 'ແບບ PDF ທີ່ເຜີຍແຜ່',
            'purpose' => 'Letter',
        ], $overrides);
    }

    /** @return array{Site, AuthorizationScope, Department, User, array<string, mixed>, string} */
    private function siteWithPublishedDirectPdf(): array
    {
        $this->definitions();
        Storage::fake('documents');
        $site = Site::factory()->create();
        $scope = AuthorizationScope::context('site', $site->company_id, $site->id)->persist();
        $department = Department::factory()->create(['company_id' => $site->company_id, 'site_id' => $site->id]);

        $controller = User::factory()->create();
        OrganizationMembership::factory()->for($controller)->atSite($site)->create();
        $this->assignStandardRole($controller, 'DOCUMENT_CONTROLLER', $scope);
        $this->signIn($controller);

        $file = $this->pdf('workspace-template.pdf');
        $bytes = file_get_contents($file->getRealPath());
        $draft = $this->post('/api/v1/document-templates', $this->payload($scope, ['file' => $file]), ['Accept' => 'application/json'])
            ->assertCreated()
            ->json('data');
        $published = $this->postJson($this->templateUrl($scope, '/'.$draft['id'].'/publish'), ['reason' => 'Initial release'])
            ->assertOk()
            ->json('data');

        return [$site, $scope, $department, $controller, $published, $bytes];
    }

    #[TestWith(['company', 'VIEWER', 'company'])]
    #[TestWith(['site', 'VIEWER', 'site'])]
    #[TestWith(['department', 'VIEWER', 'site'])]
    #[TestWith(['department', 'DEPARTMENT_USER', 'site'])]
    #[TestWith(['company', 'DEPARTMENT_USER', 'company'])]
    public function test_company_site_and_department_members_with_standard_roles_can_access_published_templates_and_see_consistent_contexts(
        string $membershipLevel,
        string $roleCode,
        string $assignmentLevel,
    ): void {
        [$site, $siteScope, $department, , $published, $bytes] = $this->siteWithPublishedDirectPdf();

        $reader = User::factory()->create();
        if ($membershipLevel === 'company') {
            OrganizationMembership::factory()->for($reader)->create(['company_id' => $site->company_id]);
        } elseif ($membershipLevel === 'site') {
            OrganizationMembership::factory()->for($reader)->atSite($site)->create();
        } else {
            OrganizationMembership::factory()->for($reader)->inDepartment($department)->create();
        }

        $roleScope = $assignmentLevel === 'company'
            ? AuthorizationScope::context('company', $site->company_id)->persist()
            : $siteScope;
        $this->assignStandardRole($reader, $roleCode, $roleScope);
        $this->signIn($reader);

        // Operational contexts used by Outgoing & Controlled Documents advertise template access.
        foreach (['outgoing-correspondence', 'controlled-documents'] as $module) {
            $contexts = $this->getJson("/api/v1/{$module}/contexts")->assertOk()->json('data');
            $this->assertNotEmpty($contexts);
            $matching = collect($contexts)->firstWhere('site_id', $site->id);
            $this->assertNotNull($matching);
            $this->assertTrue($matching['can_access_templates']);
            $this->assertNotContains('templates.manage', $matching['permissions']);
            $this->assertNotContains('templates.publish', $matching['permissions']);
        }

        $this->withoutVite();
        $this->get('/document-templates')->assertOk();

        $this->getJson('/api/v1/document-templates/contexts')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.site_id', $site->id)
            ->assertJsonPath('data.0.key', $siteScope->scope_key)
            ->assertJsonPath('data.0.can_access_templates', true)
            ->assertJsonPath('data.0.can_manage_templates', false)
            ->assertJsonPath('data.0.can_publish_templates', false)
            ->assertJsonPath('data.0.permissions', ['templates.view']);

        // Standard operational roles remain outside unrelated Administration modules.
        $this->get('/administration')->assertForbidden();

        // Can list, view details, preview PDF, and download the published template.
        $this->getJson($this->templateUrl($siteScope).'&status=current')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $published['id'])
            ->assertJsonPath('data.0.previewable', true);

        $this->getJson($this->templateUrl($siteScope, '/'.$published['id']))
            ->assertOk()
            ->assertJsonPath('data.id', $published['id'])
            ->assertJsonPath('data.previewable', true);

        $preview = $this->get($this->templateUrl($siteScope, '/'.$published['id'].'/preview'))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('inline;', (string) $preview->headers->get('Content-Disposition'));
        $this->assertSame($bytes, $preview->streamedContent());

        $download = $this->get($this->templateUrl($siteScope, '/'.$published['id'].'/download'))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
        $this->assertSame($bytes, $download->streamedContent());

        // Ordinary readers cannot mutate templates.
        $this->postJson('/api/v1/document-templates', $this->payload($siteScope))->assertForbidden();
        $this->postJson($this->templateUrl($siteScope, '/'.$published['id'].'/versions'), $this->payload($siteScope))->assertForbidden();
        $this->postJson($this->templateUrl($siteScope, '/'.$published['id'].'/retire'), $this->scopeData($siteScope) + ['reason' => 'Not allowed'])->assertForbidden();
        $this->getJson($this->templateUrl($siteScope, '/sources').'&q=workspace')->assertForbidden();
    }

    public function test_site_document_controller_retains_full_management_and_global_admin_retains_site_free_access(): void
    {
        [$site, $siteScope, , $controller, $v1] = $this->siteWithPublishedDirectPdf();

        $this->signIn($controller);
        $this->getJson('/api/v1/document-templates/contexts')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.can_manage_templates', true)
            ->assertJsonPath('data.0.can_publish_templates', true);

        // Site-authorized Document Controller can prepare V2 replacement draft, preview draft, publish, and retire.
        $this->signIn($controller);
        $v2 = $this->post($this->templateUrl($siteScope, '/'.$v1['id'].'/versions'), $this->payload($siteScope, [
            'file' => $this->pdf('v2-controller.pdf'),
        ]), ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.version_label', 'V2')
            ->assertJsonPath('data.previewable', true)
            ->json('data');

        $this->get($this->templateUrl($siteScope, '/'.$v2['id'].'/preview'))->assertOk();
        $this->postJson($this->templateUrl($siteScope, '/'.$v2['id'].'/publish'), ['reason' => 'Controller V2 release'])->assertOk();
        $this->postJson($this->templateUrl($siteScope, '/'.$v2['id'].'/retire'), $this->scopeData($siteScope) + ['reason' => 'Controller retirement'])->assertOk();

        // Global System Administrator retains full access across active sites without any site membership.
        $admin = User::factory()->create();
        $this->assignStandardRole($admin, Role::SYSTEM_ADMINISTRATOR_CODE, AuthorizationScope::context('global'));
        $this->signIn($admin);

        $adminContexts = $this->getJson('/api/v1/authorization/contexts?administration=1')->assertOk()->json('data');
        $siteContext = collect($adminContexts)->firstWhere('scope_key', $siteScope->scope_key);
        $this->assertNotNull($siteContext);
        $this->assertTrue($siteContext['can_access_templates']);
        $this->assertTrue($siteContext['can_manage_templates']);
        $this->assertTrue($siteContext['can_publish_templates']);

        $this->withoutVite();
        $this->get('/document-templates')->assertOk();

        $this->getJson('/api/v1/document-templates/contexts')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.site_id', $site->id)
            ->assertJsonPath('data.0.can_manage_templates', true)
            ->assertJsonPath('data.0.can_publish_templates', true);

        $adminDraft = $this->post('/api/v1/document-templates', $this->payload($siteScope, [
            'file' => $this->pdf('admin-v1.pdf'),
        ]), ['Accept' => 'application/json'])->assertCreated()->json('data');
        $this->get($this->templateUrl($siteScope, '/'.$adminDraft['id'].'/preview'))->assertOk();
        $this->postJson($this->templateUrl($siteScope, '/'.$adminDraft['id'].'/publish'), ['reason' => 'Admin publish'])->assertOk();
        $this->get($this->templateUrl($siteScope, '/'.$adminDraft['id'].'/download'))->assertOk();
    }

    public function test_company_membership_does_not_override_narrower_role_assignment_scope_and_authorization_contexts_agree(): void
    {
        [$siteA, $scopeA, , , $publishedA] = $this->siteWithPublishedDirectPdf();
        $siteB = Site::factory()->create(['company_id' => $siteA->company_id]);
        $scopeB = AuthorizationScope::context('site', $siteB->company_id, $siteB->id)->persist();

        // Company member whose VIEWER role is assigned ONLY to Site A.
        $user = User::factory()->create();
        OrganizationMembership::factory()->for($user)->create(['company_id' => $siteA->company_id]);
        $this->assignStandardRole($user, 'VIEWER', $scopeA);
        $this->signIn($user);

        // Authorized at Site A.
        $this->getJson($this->templateUrl($scopeA))->assertOk()->assertJsonPath('meta.total', 1);
        $this->get($this->templateUrl($scopeA, '/'.$publishedA['id'].'/download'))->assertOk();

        $this->getJson('/api/v1/document-templates/contexts')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.site_id', $siteA->id);

        // Denied at Site B despite company-wide membership.
        $this->getJson($this->templateUrl($scopeB))->assertForbidden();

        // Authorization contexts API agrees: Site A has can_access_templates=true + templates.view (without manage/publish), Site B is not granted.
        $authContexts = $this->getJson('/api/v1/authorization/contexts')->assertOk()->json('data');
        $ctxA = collect($authContexts)->firstWhere('scope_key', $scopeA->scope_key);
        $this->assertNotNull($ctxA);
        $this->assertTrue($ctxA['can_access_templates']);
        $this->assertContains('templates.view', $ctxA['permissions']);
        $this->assertNotContains('templates.manage', $ctxA['permissions']);
        $this->assertNotContains('templates.publish', $ctxA['permissions']);
        $this->assertNull(collect($authContexts)->firstWhere('scope_key', $scopeB->scope_key));
    }

    public function test_department_membership_cannot_access_unrelated_sites_or_other_companies(): void
    {
        [$siteA, $scopeA, $deptA, , $publishedA] = $this->siteWithPublishedDirectPdf();
        $siteB = Site::factory()->create(['company_id' => $siteA->company_id]);
        $scopeB = AuthorizationScope::context('site', $siteB->company_id, $siteB->id)->persist();

        $otherCompany = Company::factory()->create();
        $otherSite = Site::factory()->create(['company_id' => $otherCompany->id]);
        $otherScope = AuthorizationScope::context('site', $otherCompany->id, $otherSite->id)->persist();

        // Department-only member in Site A with company-wide VIEWER role assignment.
        $deptUser = User::factory()->create();
        OrganizationMembership::factory()->for($deptUser)->inDepartment($deptA)->create();
        $this->assignStandardRole($deptUser, 'VIEWER', AuthorizationScope::context('company', $siteA->company_id));
        $this->signIn($deptUser);

        // Allowed in containing Site A, denied in sibling Site B and in foreign company's site.
        $this->getJson($this->templateUrl($scopeA))->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson($this->templateUrl($scopeB))->assertForbidden();
        $this->getJson($this->templateUrl($otherScope))->assertForbidden();

        // Foreign company member cannot access Site A templates.
        $foreignUser = User::factory()->create();
        OrganizationMembership::factory()->for($foreignUser)->create(['company_id' => $otherCompany->id]);
        $this->assignStandardRole($foreignUser, 'VIEWER', AuthorizationScope::context('company', $otherCompany->id));
        $this->signIn($foreignUser);

        $this->getJson($this->templateUrl($scopeA))->assertForbidden();
        $this->getJson($this->templateUrl($otherScope, '/'.$publishedA['id']))->assertNotFound();
        $this->getJson($this->templateUrl($otherScope, '/'.$publishedA['id'].'/download'))->assertNotFound();
    }

    public function test_revoked_inactive_memberships_inactive_org_units_and_missing_permission_are_denied(): void
    {
        [$site, $scope, $department, , $published] = $this->siteWithPublishedDirectPdf();

        // 1. Active membership without templates.view permission is denied.
        $noPerm = User::factory()->create();
        OrganizationMembership::factory()->for($noPerm)->inDepartment($department)->create();
        $this->grant($noPerm, $scope, ['organization.access', 'documents.metadata.view']);
        $this->signIn($noPerm);
        $this->get('/document-templates')->assertForbidden();
        $this->getJson('/api/v1/document-templates/contexts')
            ->assertOk()->assertExactJson(['data' => []]);
        $this->getJson($this->templateUrl($scope))->assertForbidden();
        $opCtx = $this->getJson('/api/v1/outgoing-correspondence/contexts')->assertOk()->json('data.0');
        $this->assertFalse($opCtx['can_access_templates']);

        // 2. Role with templates.view but NO membership is denied.
        $noMember = User::factory()->create();
        $this->assignStandardRole($noMember, 'VIEWER', $scope);
        $this->signIn($noMember);
        $this->get('/document-templates')->assertForbidden();
        $this->getJson('/api/v1/document-templates/contexts')
            ->assertOk()->assertExactJson(['data' => []]);
        $this->getJson($this->templateUrl($scope))->assertForbidden();

        // 3. Department membership: revoked, inactive membership, inactive department, inactive site, inactive company, inactive user.
        $deptMember = User::factory()->create();
        $membership = OrganizationMembership::factory()->for($deptMember)->inDepartment($department)->create();
        $this->assignStandardRole($deptMember, 'DEPARTMENT_USER', $scope);
        $this->signIn($deptMember);
        $this->getJson($this->templateUrl($scope))->assertOk()->assertJsonPath('meta.total', 1);

        // Inactive membership
        $membership->update(['active' => false]);
        $this->get('/document-templates')->assertForbidden();
        $this->getJson('/api/v1/document-templates/contexts')
            ->assertOk()->assertExactJson(['data' => []]);
        $this->getJson($this->templateUrl($scope))->assertForbidden();
        $membership->update(['active' => true]);

        // Revoked membership (separate user since revoked memberships are immutable)
        $revokedUser = User::factory()->create();
        $revokedMembership = OrganizationMembership::factory()->for($revokedUser)->inDepartment($department)->create();
        $revokedMembership->forceFill([
            'active' => false,
            'revoked_by' => $revokedMembership->created_by,
            'revoked_at' => now(),
        ])->save();
        $this->assignStandardRole($revokedUser, 'DEPARTMENT_USER', $scope);
        $this->signIn($revokedUser);
        $this->getJson($this->templateUrl($scope))->assertForbidden();
        $this->signIn($deptMember);

        // Inactive department
        $department->update(['active' => false]);
        $this->getJson($this->templateUrl($scope))->assertForbidden();
        $department->update(['active' => true]);

        // Inactive site
        $site->update(['active' => false]);
        $this->getJson($this->templateUrl($scope))->assertForbidden();
        $site->update(['active' => true]);

        // Inactive company
        $site->company->update(['active' => false]);
        $this->getJson($this->templateUrl($scope))->assertForbidden();
        $site->company->update(['active' => true]);

        // Inactive user
        $deptMember->forceFill(['active' => false])->save();
        $this->assertFalse(app(TemplateCatalogue::class)->canRead($deptMember->fresh(), $scope));
        $this->assertFalse(app(TemplateCatalogue::class)->hasReadMembership($deptMember->fresh(), $scope));
        $deptMember->forceFill(['active' => true])->save();
        $this->signIn($deptMember->fresh());

        // Restored active state works again.
        $this->getJson($this->templateUrl($scope, '/'.$published['id']))->assertOk();
    }

    public function test_ordinary_readers_cannot_access_unpublished_drafts_and_historical_or_retired_restrictions_remain_intact(): void
    {
        [$site, $scope, $department, $controller, $v1, $v1Bytes] = $this->siteWithPublishedDirectPdf();

        // Create a standalone unpublished draft AND a V2 replacement draft on V1.
        $this->signIn($controller);
        $standaloneDraft = $this->post('/api/v1/document-templates', $this->payload($scope, [
            'name_en' => 'Secret Unpublished Draft',
            'file' => $this->pdf('secret-draft.pdf'),
        ]), ['Accept' => 'application/json'])->assertCreated()->json('data');

        $v2Draft = $this->post($this->templateUrl($scope, '/'.$v1['id'].'/versions'), $this->payload($scope, [
            'file' => $this->pdf('v2-draft.pdf'),
        ]), ['Accept' => 'application/json'])->assertCreated()->json('data');

        // Department User (ordinary reader) cannot access unpublished drafts via listing, status=inactive, detail, preview, download, or version history.
        $reader = User::factory()->create();
        OrganizationMembership::factory()->for($reader)->inDepartment($department)->create();
        $this->assignStandardRole($reader, 'DEPARTMENT_USER', $scope);
        $this->signIn($reader);

        $list = $this->getJson($this->templateUrl($scope))->assertOk();
        $list->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $v1['id'])->assertDontSee('Secret Unpublished Draft');
        $this->getJson($this->templateUrl($scope).'&status=inactive')->assertOk()->assertJsonPath('meta.total', 0);

        foreach ([$standaloneDraft['id'], $v2Draft['id']] as $draftId) {
            $this->getJson($this->templateUrl($scope, '/'.$draftId))->assertNotFound();
            $this->getJson($this->templateUrl($scope, '/'.$draftId.'/preview'))->assertNotFound();
            $this->getJson($this->templateUrl($scope, '/'.$draftId.'/download'))->assertNotFound();
        }

        // Viewing published V1 does not leak pending V2 draft ID or V2 entry in version history.
        $v1Show = $this->getJson($this->templateUrl($scope, '/'.$v1['id']))->assertOk();
        $v1Show->assertJsonPath('data.pending_replacement_id', null)->assertJsonCount(1, 'versions');

        // Publish V2 and retire V2: V1 historical version remains previewable/downloadable, retired V2 blocks preview & download.
        $this->signIn($controller);
        $this->postJson($this->templateUrl($scope, '/'.$v2Draft['id'].'/publish'), ['reason' => 'Release V2'])->assertOk();
        $this->postJson($this->templateUrl($scope, '/'.$v2Draft['id'].'/retire'), $this->scopeData($scope) + ['reason' => 'Retire V2'])->assertOk();

        $this->signIn($reader);
        $this->assertSame($v1Bytes, $this->get($this->templateUrl($scope, '/'.$v1['id'].'/preview'))->assertOk()->streamedContent());
        $this->assertSame($v1Bytes, $this->get($this->templateUrl($scope, '/'.$v1['id'].'/download'))->assertOk()->streamedContent());
        $this->getJson($this->templateUrl($scope, '/'.$v2Draft['id'].'/preview'))->assertNotFound();
        $this->getJson($this->templateUrl($scope, '/'.$v2Draft['id'].'/download'))->assertNotFound();
        $this->postJson($this->templateUrl($scope, '/'.$v2Draft['id'].'/publish'), ['reason' => 'Cannot reactivate'])->assertForbidden();
    }

    #[TestWith(['department'])]
    #[TestWith(['company'])]
    public function test_department_only_and_company_only_memberships_do_not_grant_site_wide_template_administration(string $membershipLevel): void
    {
        [$site, $scope, $department, $controller, $published] = $this->siteWithPublishedDirectPdf();

        // Create an unpublished draft as site Document Controller.
        $this->signIn($controller);
        $draft = $this->post('/api/v1/document-templates', $this->payload($scope, [
            'name_en' => 'Admin Only Draft',
            'file' => $this->pdf('admin-draft.pdf'),
        ]), ['Accept' => 'application/json'])->assertCreated()->json('data');

        // Even when assigned the full DOCUMENT_CONTROLLER role, department-only and company-only memberships cannot administer site templates.
        $nonSiteController = User::factory()->create();
        if ($membershipLevel === 'department') {
            OrganizationMembership::factory()->for($nonSiteController)->inDepartment($department)->create();
        } else {
            OrganizationMembership::factory()->for($nonSiteController)->create(['company_id' => $site->company_id]);
        }
        $this->assignStandardRole($nonSiteController, 'DOCUMENT_CONTROLLER', AuthorizationScope::context('company', $site->company_id));
        $this->signIn($nonSiteController);
        $this->getJson('/api/v1/document-templates/contexts')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.can_access_templates', true)
            ->assertJsonPath('data.0.can_manage_templates', false)
            ->assertJsonPath('data.0.can_publish_templates', false)
            ->assertJsonPath('data.0.permissions', ['templates.view']);

        // Reading published templates is allowed; drafts remain hidden.
        $this->getJson($this->templateUrl($scope))->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $published['id']);
        $this->getJson($this->templateUrl($scope, '/'.$draft['id']))->assertNotFound();
        $this->getJson($this->templateUrl($scope, '/'.$draft['id'].'/preview'))->assertNotFound();

        // All administrative mutation & source-discovery endpoints are denied (403).
        $this->postJson('/api/v1/document-templates', $this->payload($scope))->assertForbidden();
        $this->patchJson($this->templateUrl($scope, '/'.$draft['id']), $this->scopeData($scope) + ['purpose' => 'Tamper'])->assertForbidden();
        $this->postJson($this->templateUrl($scope, '/'.$published['id'].'/versions'), $this->payload($scope))->assertForbidden();
        $this->postJson($this->templateUrl($scope, '/'.$draft['id'].'/publish'), ['reason' => 'Unauthorized publish'])->assertForbidden();
        $this->postJson($this->templateUrl($scope, '/'.$published['id'].'/retire'), $this->scopeData($scope) + ['reason' => 'Unauthorized retire'])->assertForbidden();
        $this->getJson($this->templateUrl($scope, '/sources').'&q=workspace')->assertForbidden();
    }

    public function test_linked_confidential_and_other_department_controlled_document_templates_remain_protected(): void
    {
        [$record, $author, $role] = $this->fixture('controlled', 'confidential');
        $scope = $record->profile->documentScope()->authorizationScope();
        $site = Site::findOrFail($scope->site_id);
        $deptA = Department::factory()->create(['company_id' => $site->company_id, 'site_id' => $site->id]);

        $role->permissions()->syncWithoutDetaching(Permission::whereIn('key', [
            'templates.view', 'templates.manage', 'templates.publish', 'master-data.view', 'master-data.manage', 'roles.view', 'controlled.approvals.record',
        ])->pluck('id'));
        ConfidentialityClearance::factory()->forProfile($record->profile)->create(['user_id' => $author->id]);
        foreach (['metadata', 'preview', 'download'] as $op) {
            DocumentAccessGrant::factory()->create(['profile_id' => $record->profile_id, 'user_id' => $author->id, 'operation' => $op]);
        }

        $revision = $record->revisions()->sole();
        $attachment = app(ManageAttachments::class)->upload($author, $record->profile->documentScope(), 'controlled', (string) $record->id, $revision->id, $this->pdf('confidential-source.pdf'), 'Confidential PDF');
        $version = $attachment->versions()->sole();

        $approver = User::factory()->create();
        OrganizationMembership::factory()->for($approver)->atSite($site)->create();
        $approverRole = $this->grant($approver, $scope, ['documents.metadata.view', 'controlled.approvals.record']);
        ConfidentialityClearance::factory()->forProfile($record->profile)->create(['user_id' => $approver->id]);
        DocumentAccessGrant::factory()->create(['profile_id' => $record->profile_id, 'user_id' => $approver->id, 'operation' => 'metadata']);
        app(ManageApprovalWorkflows::class)->save($author, $scope, 'controlled', ['enabled' => true, 'sequence' => 'sequential', 'role_ids' => [$approverRole->id], 'expected_version' => 0, 'change_reason' => 'Workflow']);

        $manager = app(ManageControlledDocuments::class);
        foreach ([$author, $approver] as $idx => $actor) {
            $state = app(DocumentApprovals::class)->state($actor, $record->fresh(), $revision->fresh());
            $record = $manager->recordApproval($actor, $record->profile->documentScope(), (string) $record->id, (string) $revision->id, ['decision' => $idx === 0 ? 'submitted' : 'approved', 'lock_version' => $state['lock_version'], 'content_hash' => $state['content_hash'], 'expected_event_id' => $state['expected_event_id']]);
        }
        app(ManageNumbering::class)->save($author, $scope, ['register_id' => $record->register_id, 'purpose' => 'internal_register', 'reset_policy' => 'annual', 'prefix' => 'CONF/TPL', 'padding' => 4, 'active' => true]);
        $record = $manager->register($author, $record->profile->documentScope(), (string) $record->id, ['lock_version' => $record->lock_version]);
        $record = $manager->release($author, $record->profile->documentScope(), (string) $record->id, ['lock_version' => $record->lock_version, 'revision_id' => $revision->id, 'reason' => 'Release confidential']);

        $catalogue = app(TemplateCatalogue::class);
        $entry = $catalogue->create($author, $scope, [
            'name_en' => 'Confidential Linked Template',
            'name_lo' => 'ແບບເອກະສານລັບ',
            'purpose' => 'Policy',
            'attachment_version_id' => $version->id,
        ]);
        $entry = $catalogue->publish($author, $scope, (string) $entry->id, ['reason' => 'Publish confidential linked']);

        // Company, site, and department standard Viewers WITHOUT confidentiality clearance cannot discover, preview, or download the linked template.
        foreach (['company', 'site', 'department'] as $level) {
            $viewer = User::factory()->create();
            if ($level === 'company') {
                OrganizationMembership::factory()->for($viewer)->create(['company_id' => $site->company_id]);
            } elseif ($level === 'site') {
                OrganizationMembership::factory()->for($viewer)->atSite($site)->create();
            } else {
                OrganizationMembership::factory()->for($viewer)->inDepartment($deptA)->create();
            }
            $this->assignStandardRole($viewer, 'VIEWER', AuthorizationScope::context('company', $site->company_id));
            $this->signIn($viewer);

            $this->getJson($this->templateUrl($scope))->assertOk()->assertJsonPath('meta.total', 0);
            $this->getJson($this->templateUrl($scope, '/'.$entry->id))->assertNotFound();
            $this->getJson($this->templateUrl($scope, '/'.$entry->id.'/preview'))->assertNotFound();
            $this->getJson($this->templateUrl($scope, '/'.$entry->id.'/download'))->assertNotFound();
        }
    }
}
