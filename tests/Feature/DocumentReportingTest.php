<?php

namespace Tests\Feature;

use App\Authorization\CorrespondenceContexts;
use App\Authorization\DocumentReporting;
use App\Authorization\DocumentScope;
use App\Authorization\ManageControlledDocuments;
use App\Authorization\ManageIncomingCorrespondence;
use App\Authorization\ManageNumbering;
use App\Authorization\ManageOutgoingCorrespondence;
use App\Authorization\ManagePhysicalCustody;
use App\Models\ConfidentialityClearance;
use App\Models\Department;
use App\Models\DocumentAccessGrant;
use App\Models\DocumentSecurityAudit;
use App\Models\OrganizationMembership;
use App\Models\OutgoingRecipient;
use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\InteractsWithDocumentStorage;
use Tests\Concerns\InteractsWithRbac;
use Tests\TestCase;

class DocumentReportingTest extends TestCase
{
    use InteractsWithDocumentStorage, InteractsWithRbac, LazilyRefreshDatabase;

    #[TestWith(['membership'])]
    #[TestWith(['role'])]
    #[TestWith(['permission'])]
    #[TestWith(['user'])]
    #[TestWith(['site'])]
    #[TestWith(['company'])]
    public function test_previously_discovered_contexts_are_rejected_after_authority_changes(string $change): void
    {
        [$record, $actor, $role] = $this->fixture();
        $reports = app(DocumentReporting::class);
        $contexts = app(CorrespondenceContexts::class)->forUser($actor);
        $this->assertCount(1, $contexts);
        $this->assertSame(1, $reports->documents($actor, [], $contexts)->count());
        match ($change) {
            'membership' => OrganizationMembership::query()->where('user_id', $actor->id)->sole()->forceFill(['active' => false, 'revoked_by' => $actor->id, 'revoked_at' => now()])->save(),
            'role' => $role->update(['active' => false]),
            'permission' => $role->permissions()->detach(),
            'user' => $actor->deactivate(),
            'site' => Site::findOrFail($record->profile->site_id)->update(['active' => false]),
            'company' => Site::findOrFail($record->profile->site_id)->company->update(['active' => false]),
        };

        try {
            $reports->documents($actor, [], $contexts)->get();
            $this->fail('Stale reporting contexts must not confer authority.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
    }

    public function test_multi_context_clearances_match_the_exact_department_and_current_grants(): void
    {
        [$record, $actor] = $this->fixture('incoming', 'highly_confidential');
        $this->freezeTime();
        $site = Site::findOrFail($record->profile->site_id);
        $department = Department::factory()->for($site)->create();
        OrganizationMembership::factory()->for($actor)->inDepartment($department)->create();
        $departmentRecord = app(ManageIncomingCorrespondence::class)->save($actor, new DocumentScope($site->company_id, $site->id, $department->id), [
            'type_id' => $record->type_id, 'subject' => 'Restricted department record', 'priority' => 'normal', 'classification' => 'highly_confidential',
            'sender_organization' => 'Synthetic sender', 'correspondence_date' => '2026-10-25', 'received_date' => '2026-10-26', 'channel' => 'email',
        ]);
        $reader = User::factory()->create();
        OrganizationMembership::factory()->for($reader)->atSite($site)->create();
        OrganizationMembership::factory()->for($reader)->inDepartment($department)->create();
        $this->grant($reader, $record->profile->documentScope()->authorizationScope(), ['documents.metadata.view', 'reports.view']);
        ConfidentialityClearance::factory()->forProfile($record->profile)->create(['user_id' => $reader->id]);
        DocumentAccessGrant::factory()->create(['profile_id' => $record->profile_id, 'user_id' => $reader->id]);
        $departmentGrant = DocumentAccessGrant::factory()->create(['profile_id' => $departmentRecord->profile_id, 'user_id' => $reader->id]);
        $this->signIn($reader);
        $url = $this->reportUrl($record, 'reports', ['all_departments' => 1]);

        $this->getJson($url)->assertOk()->assertJsonPath('summary.total', 1)->assertJsonPath('data.0.id', $record->id)->assertJsonCount(1, 'data');
        $clearance = ConfidentialityClearance::factory()->forProfile($departmentRecord->profile)->expired()->create(['user_id' => $reader->id]);
        $this->getJson($url)->assertOk()->assertJsonPath('summary.total', 1);
        $clearance->update(['expires_at' => now()->addHour()]);
        $this->getJson($url)->assertOk()->assertJsonPath('summary.total', 2)->assertJsonPath('meta.total', 2);
        $departmentGrant->forceFill(['active' => false, 'revoked_by' => $actor->id, 'revoked_at' => now()])->save();
        $this->getJson($url)->assertOk()->assertJsonPath('summary.total', 1)->assertJsonPath('meta.total', 1);
    }

    public function test_multi_site_reporting_combines_only_explicitly_authorized_companies_and_registers(): void
    {
        [$incoming, $reader] = $this->fixture();
        [$outgoing] = $this->fixture('outgoing');
        $this->fixture('controlled');
        $this->grant($reader, $incoming->profile->documentScope()->authorizationScope(), ['reports.view']);
        $otherSite = Site::findOrFail($outgoing->profile->site_id);
        OrganizationMembership::factory()->for($reader)->atSite($otherSite)->create();
        $this->grant($reader, $outgoing->profile->documentScope()->authorizationScope(), ['documents.metadata.view', 'reports.view']);
        $this->signIn($reader);
        $filters = ['all_sites' => 1, 'all_departments' => 1];

        $result = $this->getJson($this->reportUrl($incoming, 'reports', $filters))->assertOk()->assertJsonPath('summary.total', 2)
            ->assertJsonPath('summary.incoming', 1)->assertJsonPath('summary.outgoing', 1)->assertJsonPath('summary.controlled', 0)->assertJsonCount(2, 'scope')->json();
        $this->assertEqualsCanonicalizing([$incoming->profile->company_id, $outgoing->profile->company_id], array_column($result['data'], 'company_id'));
        $this->getJson($this->reportUrl($incoming, 'reports', $filters + ['register' => 'outgoing']))->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $outgoing->id);
    }

    private function reportUrl(object $record, string $path = 'dashboard', array $filters = []): string
    {
        return '/api/v1/'.$path.'?'.http_build_query($filters + ['company_id' => $record->profile->company_id, 'site_id' => $record->profile->site_id]);
    }

    public function test_requested_breakdown_preserves_rows_summary_and_the_default_report_contract(): void
    {
        [$record, $actor] = $this->fixture();
        $this->grant($actor, $record->profile->documentScope()->authorizationScope(), ['reports.view']);
        $results = [];
        $groupQueries = [];
        foreach (['default' => [], 'selected' => ['trend_group' => 'category_en']] as $mode => $filters) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            try {
                $results[$mode] = $this->getJson($this->reportUrl($record, 'reports', $filters))->assertOk()->json();
                $groupQueries[$mode] = count(array_filter(DB::getQueryLog(), fn (array $query): bool => str_contains(strtolower($query['query']), 'group by')));
            } finally {
                DB::disableQueryLog();
            }
        }

        $this->assertSame(['register', 'type_en', 'category_en', 'department_en', 'site_en', 'company_en', 'status', 'owner_name', 'monthly'], array_keys($results['default']['trends']));
        $this->assertSame(['category_en'], array_keys($results['selected']['trends']));
        foreach (['data', 'meta', 'summary', 'scope'] as $key) {
            $this->assertSame($results['default'][$key], $results['selected'][$key]);
        }
        $this->assertSame($results['default']['trends']['category_en'], $results['selected']['trends']['category_en']);
        $this->assertSame(['default' => 9, 'selected' => 1], $groupQueries);
        $this->getJson($this->reportUrl($record, 'reports', ['trend_group' => 'untrusted_column']))->assertUnprocessable()->assertJsonValidationErrors('trend_group');
    }

    public function test_dashboard_lifecycle_totals_do_not_count_physical_copies_as_documents(): void
    {
        [$record, $actor] = $this->fixture();
        $this->freezeTime();
        $scope = $record->profile->documentScope();
        $this->grant($actor, $scope->authorizationScope(), ['incoming.register', 'incoming.operations.manage', 'incoming.operations.reopen']);
        app(ManageNumbering::class)->save($actor, $scope->authorizationScope(), ['register_id' => $record->register_id, 'purpose' => 'internal_register', 'reset_policy' => 'annual', 'prefix' => 'REPORT/IN', 'padding' => 6, 'active' => true]);
        $records = [$record];
        for ($i = 0; $i < 2; $i++) {
            $records[] = app(ManageIncomingCorrespondence::class)->save($actor, $scope, ['type_id' => $record->type_id, 'classification' => 'normal', 'subject' => 'Synthetic report '.$i, 'sender_organization' => 'Example', 'correspondence_date' => '2026-10-25', 'received_date' => '2026-10-26', 'channel' => 'email', 'priority' => 'normal']);
        }
        foreach ($records as $index => $item) {
            app(ManageIncomingCorrespondence::class)->register($actor, $scope, (string) $item->id);
            $this->postJson('/api/v1/incoming-correspondence/'.$item->id.'/operations', ['company_id' => $scope->companyId, 'site_id' => $scope->siteId, 'action' => 'update', 'revision' => 0, 'due_date' => ($index === 1 ? today()->addDays(7) : today()->subDay())->format('Y-m-d'), 'response_required' => $index === 0])->assertOk();
            if ($index === 2) {
                $this->postJson('/api/v1/incoming-correspondence/'.$item->id.'/operations', ['company_id' => $scope->companyId, 'site_id' => $scope->siteId, 'action' => 'close', 'revision' => 1])->assertOk();
            }
        }
        $custody = app(ManagePhysicalCustody::class);
        $location = $custody->location($actor, $scope, 'incoming', (string) $record->id, ['room' => 'Synthetic reporting room']);
        foreach (['original', 'copy'] as $kind) {
            $copy = $custody->create($actor, $scope, 'incoming', (string) $record->id, null, ['identifier' => 'REPORT/'.$kind, 'kind' => $kind, 'location_id' => $location->id, 'reason' => 'Synthetic reporting fixture']);
            if ($kind === 'original') {
                $custody->change($actor, $scope, 'incoming', (string) $record->id, null, $copy->id, ['action' => 'checkout', 'lock_version' => 1, 'custodian_id' => $actor->id, 'checkout_date' => today()->subDays(2)->format('Y-m-d'), 'expected_return_date' => today()->subDay()->format('Y-m-d'), 'reason' => 'Synthetic checkout']);
            }
        }

        $this->getJson($this->reportUrl($record))->assertOk()->assertJsonPath('totals.incoming', 3)->assertJsonPath('totals.open_incoming', 2)->assertJsonPath('totals.registered_incoming', 3)
            ->assertJsonPath('totals.pending_response', 1)->assertJsonPath('totals.overdue', 1)->assertJsonPath('totals.due_soon', 1)->assertJsonPath('totals.closed', 1)
            ->assertJsonPath('totals.physical_copies', 2)->assertJsonPath('totals.checkout_overdue', 1)->assertJsonPath('totals.originals', 1)->assertJsonPath('totals.stored', 1);
        $this->postJson('/api/v1/incoming-correspondence/'.$records[2]->id.'/operations', ['company_id' => $scope->companyId, 'site_id' => $scope->siteId, 'action' => 'reopen', 'revision' => 2, 'note' => 'Reopen for synthetic review'])->assertOk();
        $this->getJson($this->reportUrl($record))->assertOk()->assertJsonPath('totals.open_incoming', 3)->assertJsonPath('totals.closed', 0)->assertJsonPath('totals.overdue', 2);
    }

    public function test_aggregate_visibility_follows_document_metadata_grants_and_clearances(): void
    {
        [$record] = $this->fixture('incoming', 'highly_confidential');
        $reader = User::factory()->create();
        $site = Site::findOrFail($record->profile->site_id);
        OrganizationMembership::factory()->for($reader)->atSite($site)->create();
        $this->grant($reader, $record->profile->documentScope()->authorizationScope(), ['documents.metadata.view']);
        $this->signIn($reader);

        $hidden = $this->getJson($this->reportUrl($record))->assertOk()->assertJsonPath('totals.total', 0)->assertJsonCount(0, 'recent')->json();
        $this->assertSame([], $hidden['trends']['monthly']);
        ConfidentialityClearance::factory()->forProfile($record->profile)->create(['user_id' => $reader->id]);
        $this->getJson($this->reportUrl($record))->assertOk()->assertJsonPath('totals.total', 0);
        DocumentAccessGrant::factory()->create(['profile_id' => $record->profile_id, 'user_id' => $reader->id, 'operation' => 'metadata']);
        $this->getJson($this->reportUrl($record))->assertOk()->assertJsonPath('totals.total', 1);
    }

    public function test_review_metrics_use_current_authoritative_revision_and_ignore_later_draft(): void
    {
        [$record, $actor] = $this->fixture('controlled');
        $this->travelTo('2026-10-30 12:00:00');
        $this->grant($actor, $record->profile->documentScope()->authorizationScope(), ['reports.view']);
        $scope = $record->profile->documentScope();
        $manager = app(ManageControlledDocuments::class);
        $record->revisions->first()->update(['review_date' => '2026-10-29']);
        app(ManageNumbering::class)->save($actor, $scope->authorizationScope(), ['register_id' => $record->register_id, 'purpose' => 'internal_register', 'reset_policy' => 'annual', 'prefix' => 'REPORT/CD', 'padding' => 6, 'active' => true]);
        $record = $manager->register($actor, $scope, (string) $record->id, ['lock_version' => $record->lock_version]);
        $record = $manager->release($actor, $scope, (string) $record->id, ['lock_version' => $record->lock_version, 'revision_id' => $record->revisions->first()->id, 'reason' => 'Synthetic release']);
        $record = $manager->revise($actor, $scope, (string) $record->id, ['lock_version' => $record->lock_version, 'revision_reason' => 'Synthetic annual review', 'change_description' => 'Prepare future review']);
        $record->revisions->last()->update(['review_date' => '2027-10-30']);
        $this->getJson($this->reportUrl($record, 'reports', ['view' => 'revisions', 'register' => 'controlled']))->assertOk()->assertJsonPath('meta.total', 2)->assertJsonPath('summary.total', 1)->assertJsonPath('summary.draft_revisions', 1);

        $sorted = ['view' => 'revisions', 'register' => 'controlled', 'sort_by' => 'revision_identifier', 'sort_direction' => 'desc', 'per_page' => 1];
        $this->getJson($this->reportUrl($record, 'reports', $sorted))->assertOk()->assertJsonPath('data.0.revision_identifier', 'R01');
        $this->getJson($this->reportUrl($record, 'reports', $sorted + ['page' => 2]))->assertOk()->assertJsonPath('data.0.revision_identifier', 'R00');
        $this->getJson($this->reportUrl($record, 'reports', array_replace($sorted, ['view' => 'documents'])))
            ->assertUnprocessable()->assertJsonValidationErrors('sort_by');

        $this->getJson($this->reportUrl($record))->assertOk()->assertJsonPath('totals.controlled', 1)->assertJsonPath('totals.authoritative', 1)->assertJsonPath('totals.draft_documents', 1)->assertJsonPath('totals.review_overdue', 1)->assertJsonPath('totals.review_soon', 0)->assertJsonCount(1, 'reviews');
        $record = $manager->release($actor, $scope, (string) $record->id, ['lock_version' => $record->lock_version, 'revision_id' => $record->revisions->last()->id, 'reason' => 'Release reviewed procedure']);
        $this->getJson($this->reportUrl($record))->assertOk()->assertJsonPath('totals.controlled', 1)->assertJsonPath('totals.authoritative', 1)->assertJsonPath('totals.draft_documents', 0)->assertJsonPath('totals.review_overdue', 0);
        $this->getJson($this->reportUrl($record, 'reports', ['view' => 'revisions', 'register' => 'controlled', 'revision' => 'R00', 'revision_state' => 'superseded']))->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.revision_identifier', 'R00')->assertJsonPath('data.0.revision_status', 'superseded');
    }

    public function test_report_access_is_explicit_and_totals_reconcile_with_dashboard(): void
    {
        [$record, $actor] = $this->fixture();
        $this->getJson($this->reportUrl($record, 'reports'))->assertForbidden();
        $this->grant($actor, $record->profile->documentScope()->authorizationScope(), ['reports.view']);
        $report = $this->getJson($this->reportUrl($record, 'reports'))->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('summary.total', 1)->assertJsonCount(1, 'data')->json();
        $dashboard = $this->getJson($this->reportUrl($record))->assertOk()->json();
        $this->assertSame($dashboard['totals']['incoming'], $report['summary']['incoming']);
        $this->getJson($this->reportUrl($record, 'reports', ['date_from' => '2026-10-27']))->assertOk()->assertJsonPath('meta.total', 0)->assertJsonPath('summary.total', 0);
        $this->getJson($this->reportUrl($record, 'reports', ['sort' => 'id; DROP TABLE users']))->assertUnprocessable();
        $this->getJson($this->reportUrl($record, 'reports/export', ['format' => 'csv']))->assertUnprocessable();
    }

    #[TestWith(['en', 'xlsx'])]
    #[TestWith(['lo', 'xlsx'])]
    #[TestWith(['en', 'pdf'])]
    #[TestWith(['lo', 'pdf'])]
    public function test_authorized_management_exports_reuse_formats_and_record_access(string $language, string $format): void
    {
        [$record, $actor] = $this->fixture();
        $record->update(['subject' => '=HYPERLINK("https://example.test", "Synthetic")']);
        $this->grant($actor, $record->profile->documentScope()->authorizationScope(), ['reports.view']);
        $response = $this->get($this->reportUrl($record, 'reports/export', ['format' => $format, 'language' => $language, 'register' => 'incoming', 'date_from' => '2026-10-01', 'sort_by' => 'title', 'sort_direction' => 'desc']))->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        if ($format === 'xlsx') {
            $path = tempnam(sys_get_temp_dir(), 'dcms-report-');
            try {
                file_put_contents($path, $response->getContent());
                $book = IOFactory::load($path);
                $sheet = $book->getActiveSheet();
                $this->assertSame('DCMS', $sheet->getTitle());
                $this->assertSame($record->subject, $sheet->getCell('C8')->getValue());
                $this->assertSame(DataType::TYPE_STRING, $sheet->getCell('C8')->getDataType());
                $this->assertSame('dd/mm/yyyy', $sheet->getCell('D8')->getStyle()->getNumberFormat()->getFormatCode());
                $this->assertNotEmpty($sheet->getAutoFilter()->getRange());
                $book->disconnectWorksheets();
            } finally {
                unlink($path);
            }
        } else {
            $this->assertStringStartsWith('%PDF-', $response->getContent());
            file_put_contents('/tmp/dcms-phase9-report-'.$language.'.pdf', $response->getContent());
            $response->assertHeader('Content-Type', 'application/pdf');
            $this->assertGreaterThanOrEqual(1, (int) $response->headers->get('X-PDF-Pages'));
        }
        $this->assertDatabaseHas('document_security_audits', ['actor_id' => $actor->id, 'profile_id' => $record->profile_id, 'event' => 'access.allowed', 'operation' => 'metadata']);
        $this->assertTrue(DocumentSecurityAudit::query()->where('actor_id', $actor->id)->where('after->surface', 'report.export.'.$format)->exists());
    }

    public function test_physical_reports_use_copy_grain_and_latest_inventory_observation(): void
    {
        [$record, $actor] = $this->fixture();
        $scope = $record->profile->documentScope();
        $this->grant($actor, $scope->authorizationScope(), ['reports.view']);
        $custody = app(ManagePhysicalCustody::class);
        $location = $custody->location($actor, $scope, 'incoming', (string) $record->id, ['room' => 'Synthetic reporting room']);
        $copy = $custody->create($actor, $scope, 'incoming', (string) $record->id, null, ['identifier' => 'REPORT/ORIGINAL', 'kind' => 'original', 'location_id' => $location->id, 'reason' => 'Synthetic fixture']);
        $custody->change($actor, $scope, 'incoming', (string) $record->id, null, $copy->id, ['action' => 'inventory', 'lock_version' => 1, 'observation' => 'discrepancy', 'reason' => 'Synthetic discrepancy']);
        $this->getJson($this->reportUrl($record, 'reports', ['view' => 'physical', 'metric' => 'inventory_discrepancy']))->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('summary.total', 1)->assertJsonPath('summary.outstanding_discrepancies', 1)->assertJsonPath('data.0.room', 'Synthetic reporting room');
        $custody->change($actor, $scope, 'incoming', (string) $record->id, null, $copy->id, ['action' => 'inventory', 'lock_version' => $copy->refresh()->lock_version, 'observation' => 'verified', 'reason' => 'Synthetic verified check']);
        $this->getJson($this->reportUrl($record, 'reports', ['view' => 'physical', 'metric' => 'inventory_discrepancy']))->assertOk()->assertJsonPath('meta.total', 0)->assertJsonPath('summary.outstanding_discrepancies', 0);
    }

    #[TestWith(['incoming'])]
    #[TestWith(['outgoing'])]
    #[TestWith(['controlled'])]
    public function test_report_rows_counts_groups_and_exports_do_not_reveal_restricted_documents(string $register): void
    {
        [$record] = $this->fixture($register, 'highly_confidential');
        $reader = User::factory()->create();
        $scope = $record->profile->documentScope();
        OrganizationMembership::factory()->for($reader)->atSite(Site::findOrFail($scope->siteId))->create();
        $this->grant($reader, $scope->authorizationScope(), ['documents.metadata.view', 'reports.view']);
        $this->signIn($reader);
        $result = $this->getJson($this->reportUrl($record, 'reports', ['all_sites' => 1, 'all_departments' => 1, 'search' => $record->document_code ?? $record->subject]))->assertOk()->assertJsonPath('meta.total', 0)->assertJsonPath('summary.total', 0)->assertJsonCount(0, 'data')->json();
        $this->assertSame([], $result['trends']['category_en']);
        $response = $this->get($this->reportUrl($record, 'reports/export', ['format' => 'xlsx']))->assertOk();
        $path = tempnam(sys_get_temp_dir(), 'dcms-empty-report-');
        try {
            file_put_contents($path, $response->getContent());
            $book = IOFactory::load($path);
            $this->assertStringContainsString('0', $book->getActiveSheet()->getCell('A5')->getValue());
            $this->assertSame('No authorized records match these filters.', $book->getActiveSheet()->getCell('A8')->getValue());
            $book->disconnectWorksheets();
        } finally {
            unlink($path);
        }
    }

    public function test_all_workspace_reporting_never_expands_beyond_exact_authorized_contexts(): void
    {
        [$record, $actor] = $this->fixture();
        $this->grant($actor, $record->profile->documentScope()->authorizationScope(), ['reports.view']);
        [$other] = $this->fixture('outgoing');
        $this->signIn($actor);

        $this->getJson($this->reportUrl($record, 'reports', ['all_sites' => 1, 'all_departments' => 1]))->assertOk()->assertJsonPath('summary.total', 1)->assertJsonPath('meta.total', 1)->assertJsonCount(1, 'scope');
        $this->getJson($this->reportUrl($other, 'reports'))->assertForbidden();
        $department = Department::factory()->create(['company_id' => $record->profile->company_id, 'site_id' => $record->profile->site_id]);
        $this->getJson($this->reportUrl($record, 'reports', ['department_id' => $department->id]))->assertForbidden();
    }

    public function test_outgoing_delivery_metrics_count_documents_once_across_primary_and_copy_recipients(): void
    {
        [$record, $actor] = $this->fixture('outgoing');
        $scope = $record->profile->documentScope();
        $this->grant($actor, $scope->authorizationScope(), ['reports.view', 'outgoing.register', 'outgoing.operations.manage']);
        foreach (['internal_register' => 'REPORT/OUT', 'official_outgoing' => 'REPORT/OFFICIAL'] as $purpose => $prefix) {
            app(ManageNumbering::class)->save($actor, $scope->authorizationScope(), ['register_id' => $record->register_id, 'purpose' => $purpose, 'reset_policy' => 'annual', 'prefix' => $prefix, 'padding' => 6, 'active' => true]);
        }
        OutgoingRecipient::create(['correspondence_id' => $record->id, 'kind' => 'primary', 'organization' => 'Second synthetic recipient']);
        OutgoingRecipient::create(['correspondence_id' => $record->id, 'kind' => 'copy', 'organization' => 'Synthetic copy recipient']);
        $record = app(ManageOutgoingCorrespondence::class)->register($actor, $scope, (string) $record->id);
        $url = '/api/v1/outgoing-correspondence/'.$record->id.'/operations?'.http_build_query(['company_id' => $scope->companyId, 'site_id' => $scope->siteId]);
        $this->postJson($url, ['action' => 'dispatch', 'revision' => 0, 'dispatch_date' => '2026-10-26', 'dispatch_channel' => 'email'])->assertOk();
        $revision = 1;
        foreach ($record->recipients()->where('kind', 'primary')->orderBy('id')->get() as $recipient) {
            $this->postJson($url, ['action' => 'delivery', 'revision' => $revision++, 'recipient_id' => $recipient->id, 'delivery_date' => '2026-10-26', 'acknowledged_by' => 'Synthetic receiver', 'acknowledgment_date' => '2026-10-26'])->assertOk();
            $this->getJson($this->reportUrl($record, 'reports'))->assertOk()->assertJsonPath('summary.total', 1)->assertJsonPath('summary.dispatched', 1)->assertJsonPath('summary.acknowledged', 1)->assertJsonPath('summary.delivered', $revision === 2 ? 0 : 1);
        }
        $this->getJson($this->reportUrl($record, 'reports', ['metric' => 'delivered']))->assertOk()->assertJsonPath('meta.total', 1);
    }
}
