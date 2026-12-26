<?php

namespace Tests\Feature;

use App\Domain\Queues\StaleJobsReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The dry run classifies by name and reads nothing but names; only the platform owner reaches it, and a company
 * administrator is answered with not-found, like every other console route.
 */
class StaleJobsReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_class_is_a_sender_a_reader_or_unknown_by_its_name(): void
    {
        $this->assertSame('sender', StaleJobsReport::classify('SendQueuedEmail'));
        $this->assertSame('sender', StaleJobsReport::classify('NotifyManagers'));
        $this->assertSame('safe', StaleJobsReport::classify('SyncSheetRows'));
        $this->assertSame('safe', StaleJobsReport::classify('RecomputeScores'));
        $this->assertSame('unknown', StaleJobsReport::classify('Frobnicate'));
    }

    public function test_only_the_platform_owner_reaches_the_dry_run_and_a_company_admin_gets_not_found(): void
    {
        $company = $this->provisionTenant('Queue Co');
        $other = $this->provisionTenant('Queue Other');

        $this->actingAs($company['admin'])->getJson('/api/v1/super-admin/queue-health/default/stale')->assertNotFound();
        $this->app['auth']->forgetGuards();
        $this->actingAs($other['admin'])->getJson('/api/v1/super-admin/queue-health/default/stale')->assertNotFound();
    }
}
