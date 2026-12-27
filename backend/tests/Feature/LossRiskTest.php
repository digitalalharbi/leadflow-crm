<?php

namespace Tests\Feature;

use App\Domain\Insights\LossRisk;
use App\Models\Appointment;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Loss-risk signals: each count is the length of the list it links to, absent means absent, and one workspace never reads another. */
class LossRiskTest extends TestCase
{
    use RefreshDatabase;

    private function lead(array $t, array $attrs = [], array $raw = []): Lead
    {
        return $this->asTenant($t['tenant'], function () use ($attrs, $raw) {
            $l = Lead::create($attrs + ['full_name' => 'ع', 'phone_normalized' => '+9665'.self::uniqueDigits(8), 'status' => 'new']);
            if ($raw) {
                DB::table('leads')->where('id', $l->id)->update($raw);
            }

            return $l->fresh();
        });
    }

    private function signals(array $t): array
    {
        return collect($this->asTenant($t['tenant'], fn () => app(LossRisk::class)->detect($t['admin'])))->keyBy('kind')->all();
    }

    public function test_a_quiet_workspace_has_no_signals_and_no_zero(): void
    {
        $a = $this->provisionTenant('Risk A');

        $this->assertSame([], $this->signals($a));

        $this->lead($a, ['status' => 'contacted'], ['first_contact_at' => now(), 'created_at' => now()]);
        $this->assertSame([], $this->signals($a), 'a healthy lead raises nothing');
    }

    public function test_each_count_is_the_length_of_the_list_its_link_opens_with_a_reason_a_confidence_and_no_automatic_action(): void
    {
        $a = $this->provisionTenant('Risk A');
        foreach (range(1, 4) as $i) {
            $this->lead($a, [], ['created_at' => now()->subDays(2)]);                                   // first reply late
        }
        foreach (range(1, 3) as $i) {
            $this->lead($a, ['status' => 'contacted'], ['first_contact_at' => now()->subDays(1), 'next_follow_up_at' => now()->subDay()]); // follow-up overdue
        }
        $this->lead($a, ['status' => 'contacted'], ['first_contact_at' => now()->subDays(5), 'last_contact_at' => now()->subDays(4)]);   // no answer 48h

        $s = $this->signals($a);

        $this->assertSame(4, $s['first_reply_late']['evidence']['count']);
        $this->assertSame(3, $s['follow_up_overdue']['evidence']['count']);
        $this->assertSame(1, $s['no_answer_48h']['evidence']['count']);

        foreach ($s as $kind => $signal) {
            $list = $this->actingAs($a['admin'])->getJson('/api/v1'.$signal['link'])->assertOk();
            $this->assertSame($signal['evidence']['count'], $list->json('meta.total'), "{$kind} equals its list");
            $this->assertSame($signal['evidence']['open'], $signal['sample']);
            $this->assertSame('low', $signal['confidence']);
            $this->assertFalse($signal['automatic']);
            $this->assertNotSame('', $signal['reason']);
        }
    }

    public function test_a_missed_visit_counts_and_opens_the_visits_it_counted(): void
    {
        $a = $this->provisionTenant('Risk A');
        $lead = $this->lead($a, ['status' => 'appointment']);
        $this->asTenant($a['tenant'], function () use ($lead, $a) {
            Appointment::create(['lead_id' => $lead->id, 'assigned_to' => $a['admin']->id, 'scheduled_at' => now()->subDays(2), 'status' => 'no_show']);
            Appointment::create(['lead_id' => $lead->id, 'assigned_to' => $a['admin']->id, 'scheduled_at' => now()->subDays(40), 'status' => 'no_show']);
            Appointment::create(['lead_id' => $lead->id, 'assigned_to' => $a['admin']->id, 'scheduled_at' => now()->subDay(), 'status' => 'completed']);
        });

        $s = $this->signals($a)['visit_missed'];

        $this->assertSame(1, $s['evidence']['count']);
        $this->assertSame(1, $this->actingAs($a['admin'])->getJson('/api/v1'.$s['link'])->assertOk()->json('meta.total'));
    }

    public function test_a_lead_is_in_a_signal_exactly_when_it_is_in_its_list(): void
    {
        $a = $this->provisionTenant('Risk A');
        $late = $this->lead($a, [], ['created_at' => now()->subDays(2)]);
        $fine = $this->lead($a, ['status' => 'contacted'], ['first_contact_at' => now(), 'created_at' => now()]);

        $svc = app(LossRisk::class);
        $this->assertSame(['first_reply_late'], $this->asTenant($a['tenant'], fn () => $svc->forLead($late, $a['admin'])));
        $this->assertSame([], $this->asTenant($a['tenant'], fn () => $svc->forLead($fine, $a['admin'])));
    }

    public function test_another_workspaces_leads_and_visits_never_count(): void
    {
        $a = $this->provisionTenant('Risk A');
        $b = $this->provisionTenant('Risk B');
        $this->lead($a, [], ['created_at' => now()->subDays(2)]);
        foreach (range(1, 9) as $i) {
            $this->lead($b, [], ['created_at' => now()->subDays(2)]);
        }
        $bl = $this->lead($b, ['status' => 'appointment']);
        $this->asTenant($b['tenant'], fn () => Appointment::create(['lead_id' => $bl->id, 'assigned_to' => $b['admin']->id, 'scheduled_at' => now()->subDay(), 'status' => 'no_show']));

        $s = $this->signals($a);

        $this->assertSame(1, $s['first_reply_late']['evidence']['count']);
        $this->assertSame(1, $s['first_reply_late']['evidence']['open']);
        $this->assertArrayNotHasKey('visit_missed', $s);
        $this->assertSame(9, $this->signals($b)['first_reply_late']['evidence']['count']);
    }

    public function test_confidence_follows_the_open_sample(): void
    {
        $this->assertSame('low', LossRisk::confidence(14));
        $this->assertSame('medium', LossRisk::confidence(15));
        $this->assertSame('high', LossRisk::confidence(50));
    }
}
