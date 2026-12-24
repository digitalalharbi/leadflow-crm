<?php

namespace Tests\Feature;

use App\Enums\IntegrationProvider;
use App\Models\Appointment;
use App\Models\ConversionExport;
use App\Models\EmailDelivery;
use App\Models\FollowUp;
use App\Models\Integration;
use App\Models\IntegrationSyncRun;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\LeadMessage;
use App\Models\Project;
use App\Models\PullFailure;
use App\Models\SheetSource;
use App\Models\SheetSyncRun;
use App\Models\Task;
use App\Models\WebhookDelivery;
use App\Models\WebhookSubscription;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A list endpoint costs the same number of queries for ten rows as for two. A lead per project, a rep per lead and
 * a row in every child table is the shape that exposes a query-per-row: the leads list once read each lead's project
 * on its own.
 */
class ListQueryCountTest extends TestCase
{
    use RefreshDatabase;

    private const LISTS = [
        '/api/v1/leads', '/api/v1/inbox', '/api/v1/follow-ups', '/api/v1/tasks', '/api/v1/appointments', '/api/v1/reservations',
        '/api/v1/projects', '/api/v1/companies', '/api/v1/users', '/api/v1/notifications', '/api/v1/pipeline', '/api/v1/work/next',
        '/api/v1/campaigns', '/api/v1/message-templates', '/api/v1/email-messages', '/api/v1/partners', '/api/v1/automation/rules',
        '/api/v1/leads/overview', '/api/v1/dashboard', '/api/v1/audit', '/api/v1/report-shares', '/api/v1/properties',
        '/api/v1/tracking/links', '/api/v1/message-campaigns', '/api/v1/data-quality',
        // Boards and hubs: each one reads a handful of aggregates and must not grow with the rows behind them.
        '/api/v1/integrations/sync-health', '/api/v1/integrations/hub', '/api/v1/integrations/hub/failures', '/api/v1/my-day', '/api/v1/my-day/team',
        '/api/v1/tasks/board', '/api/v1/pipeline/forecast', '/api/v1/reports/boards?sections[]=platforms&sections[]=campaigns&sections[]=sources&sections[]=loss_reasons&sections[]=team&sections[]=funnel', '/api/v1/reports/insights', '/api/v1/reports/drivers',
        '/api/v1/reports/marketing-sales', '/api/v1/reports/quality', '/api/v1/reports/campaign-quality', '/api/v1/reports/performance',
        '/api/v1/reports/sales-performance', '/api/v1/reports/sales-intelligence', '/api/v1/reports/sales-team',
        '/api/v1/conversions/ledger', '/api/v1/conversions/health',
    ];

    private int $seq = 0;

    private function grow(array $t, int $rows): void
    {
        $this->asTenant($t['tenant'], function () use ($t, $rows) {
            for ($i = 0; $i < $rows; $i++) {
                $n = ++$this->seq;
                $rep = $this->makeUser($t['tenant']);
                $project = Project::create(['name' => 'Project '.$n]);
                $lead = Lead::create(['full_name' => 'Lead '.$n, 'phone_normalized' => '+96655'.str_pad((string) $n, 7, '0', STR_PAD_LEFT), 'status' => 'contacted', 'assigned_to' => $rep->id, 'project_id' => $project->id, 'platform' => 'meta', 'campaign_name' => 'c'.$n]);
                FollowUp::create(['lead_id' => $lead->id, 'assigned_to' => $rep->id, 'created_by' => $rep->id, 'due_at' => now()->addHour(), 'status' => 'pending']);
                LeadMessage::create(['lead_id' => $lead->id, 'direction' => 'inbound', 'channel' => 'whatsapp', 'provider' => 'x', 'provider_message_id' => 'm'.$n, 'message_type' => 'text', 'body' => 'hi', 'status' => 'delivered']);
                LeadActivity::create(['lead_id' => $lead->id, 'user_id' => $rep->id, 'type' => 'called', 'description' => 'x']);
                Task::create(['lead_id' => $lead->id, 'assigned_to' => $rep->id, 'created_by' => $rep->id, 'title' => 't', 'due_at' => now()->addDay(), 'status' => 'open']);
                ConversionExport::create(['lead_id' => $lead->id, 'project_id' => $project->id, 'platform' => 'meta', 'event' => 'won', 'event_id' => ConversionExport::eventIdFor((int) $t['tenant']->id, (int) $lead->id, 'meta', 'won'), 'occurred_at' => now(), 'status' => 'sent']);
                Appointment::create(['lead_id' => $lead->id, 'project_id' => $project->id, 'assigned_to' => $rep->id, 'created_by' => $rep->id, 'scheduled_at' => now()->addDay(), 'status' => 'scheduled']);
                $this->growChannels($n);
            }
        });
    }

    /** A channel in trouble per row: a source with runs and stuck rows, a sheet whose last pass failed, a subscriber and an email that bounced. */
    private function growChannels(int $n): void
    {
        $providers = [IntegrationProvider::Meta, IntegrationProvider::TikTok, IntegrationProvider::Snapchat, IntegrationProvider::GoogleAds, IntegrationProvider::LinkedIn, IntegrationProvider::X];
        $source = Integration::create(['provider' => $providers[$n % count($providers)], 'name' => 'Source '.$n, 'is_active' => true, 'last_error' => 'HTTP 500 timeout', 'consecutive_failures' => 1, 'last_synced_at' => now()->subHour()]);
        IntegrationSyncRun::create(['integration_id' => $source->id, 'fetched' => 3, 'created' => 1, 'ran_at' => now()->subMinutes($n)]);
        PullFailure::create(['integration_id' => $source->id, 'row_key' => 'row'.$n, 'error' => 'phone missing', 'first_failed_at' => now(), 'last_failed_at' => now()]);

        $sheets = Integration::create(['provider' => IntegrationProvider::GoogleSheets, 'name' => 'Sheets '.$n, 'is_active' => true]);
        $sheet = SheetSource::create(['integration_id' => $sheets->id, 'spreadsheet_id' => 'x'.$n, 'sheet_name' => 'Leads', 'is_active' => true]);
        SheetSyncRun::create(['sheet_source_id' => $sheet->id, 'trigger' => 'schedule', 'status' => SheetSyncRun::FAILED, 'error' => 'header missing', 'started_at' => now(), 'finished_at' => now()]);

        $hook = WebhookSubscription::create(['name' => 'Hook '.$n, 'url' => 'https://example.test/hook'.$n, 'secret' => 'whsec_test', 'events' => ['lead.created'], 'is_active' => true]);
        WebhookDelivery::create(['tenant_id' => $hook->tenant_id, 'subscription_id' => $hook->id, 'event' => 'lead.created', 'event_id' => (string) str()->uuid(), 'payload' => [], 'status' => WebhookDelivery::FAILED, 'attempts' => 3, 'error' => 'HTTP 500']);

        EmailDelivery::create(['kind' => 'alert', 'to_email' => 'n'.$n.'@example.test', 'subject' => 's', 'html' => '<p>x</p>', 'provider' => 'smtp', 'status' => EmailDelivery::FAILED, 'attempts' => 3, 'max_attempts' => 3, 'last_error' => 'timeout', 'idempotency_key' => 'k'.$n, 'failed_at' => now()]);
    }

    private function queries(string $url, $admin): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $status = $this->actingAs($admin)->getJson($url)->status();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame(200, $status, "{$url} answered {$status}");

        return $count;
    }

    public function test_no_list_costs_more_queries_for_more_rows(): void
    {
        $t = $this->provisionTenant('Query Count Co');
        $this->grow($t, 2);
        $few = [];

        foreach (self::LISTS as $url) {
            $few[$url] = $this->queries($url, $t['admin']);
        }

        $this->grow($t, 8);
        $grew = [];

        foreach (self::LISTS as $url) {
            $many = $this->queries($url, $t['admin']);

            if ($many > $few[$url]) {
                $grew[] = "{$url}: {$few[$url]} -> {$many}";
            }
        }

        $this->assertSame([], $grew, 'a query per row: '.implode('; ', $grew));
    }
}
