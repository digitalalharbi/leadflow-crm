<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\FollowUp;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\LeadMessage;
use App\Models\Project;
use App\Models\Task;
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
        '/api/v1/tracking/links', '/api/v1/message-campaigns',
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
                Appointment::create(['lead_id' => $lead->id, 'project_id' => $project->id, 'assigned_to' => $rep->id, 'created_by' => $rep->id, 'scheduled_at' => now()->addDay(), 'status' => 'scheduled']);
            }
        });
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
