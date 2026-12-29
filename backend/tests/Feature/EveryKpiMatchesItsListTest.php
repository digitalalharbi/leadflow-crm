<?php

namespace Tests\Feature;

use App\Domain\Analytics\KpiRegistry;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The equivalence test for the whole registry: on data that makes (nearly) every figure non-zero, for a manager and for a sales rep
 * who sees only their own leads, each figure on its card is the length of the list its link opens. A figure that is zero on both
 * sides proves nothing, so the data is built to leave only a named few at zero, and the test fails if more than those do.
 * Workspace B holds more of everything and is in no figure.
 */
class EveryKpiMatchesItsListTest extends TestCase
{
    use RefreshDatabase;

    /** Figures that stay empty on both sides by design for the person named (a rep sees no unowned lead); every other figure must be non-zero. */
    private const NOT_REACHED = [];

    /** A rep sees only leads assigned to them, so "no owner" is empty for them by design. */
    private function fill(array $t, int $rounds, ?int $rep = null): void
    {
        $this->asTenant($t['tenant'], function () use ($t, $rounds, $rep) {
            for ($i = 0; $i < $rounds; $i++) {
                // Each attribute is drawn on its own, so no two of them move together and every combination turns up.
                $h = fn (string $salt, int $mod): int => crc32($salt.'-'.$i) % $mod;
                $status = ['new', 'contacted', 'qualified', 'appointment', 'won', 'lost'][$h('status', 6)];
                $owner = $h('owner', 4) === 0 ? null : ($rep !== null && $h('rep', 2) === 0 ? $rep : $t['admin']->id);
                $lead = Lead::create(['full_name' => 'ع', 'phone_normalized' => '+9665070'.self::uniqueDigits(5), 'status' => $status, 'assigned_to' => $owner, 'deal_value_minor' => $status === 'won' ? 100000 + $i : null]);
                $contacted = $status !== 'new';
                $handed = $h('handed', 9) === 0;
                DB::table('leads')->where('id', $lead->id)->update([
                    'created_at' => $h('fresh', 5) === 0 ? now()->subMinutes(2) : now()->subDays($h('age', 6))->subHours(3),
                    'first_attempt_at' => $h('attempt', 4) === 1 ? now()->subDays(2) : null,
                    'first_reached_at' => $h('reached', 8) === 1 ? now()->subDays(2) : null,
                    'temperature' => ['cold', 'warm', 'hot'][$h('temp', 3)],
                    'interest_level' => ['none', 'interested', 'hot', 'visit_ready', 'reservation_ready'][$h('interest', 5)],
                    'qualification_status' => $h('unreach', 13) === 0 ? 'unreachable' : ['unqualified', 'partially_qualified', 'qualified', 'not_qualified', 'needs_review'][$h('qual', 5)],
                    'budget_max' => $h('value', 10) === 0 ? 900000000 : null,
                    'automation_state' => $handed ? 'handed_off' : ($h('nurture', 5) === 0 ? Lead::AUTOMATION_NURTURING : null),
                    'handed_off_at' => $handed ? now()->subDay() : null,
                    'is_priority' => $h('prio', 7) === 0,
                    'wrong_fit' => $h('fit', 11) === 0,
                    'next_follow_up_at' => [null, now()->subDay(), now()->addMinutes(20), now()->addDays(2)][$h('follow', 4)],
                    'first_contact_at' => $contacted ? now()->subDays(3) : null,
                    'last_contact_at' => $contacted ? now()->subDays(3) : null,
                    'first_response_at' => $h('answer', 6) === 0 ? now()->subDays(2) : null,
                    'last_customer_message_at' => $h('inbound', 5) === 0 ? now()->subHours(2) : null,
                ]);

                // What the team did, from the activity log: some leads were called, some written to on WhatsApp, some both.
                foreach (['called' => $h('call', 3) === 0, 'whatsapp_sent' => $h('wa', 4) === 0] as $type => $did) {
                    $did && DB::table('lead_activities')->insert(['uuid' => (string) Str::uuid(), 'tenant_id' => $lead->tenant_id, 'lead_id' => $lead->id, 'type' => $type, 'created_at' => now(), 'updated_at' => now()]);
                }

                if ($h('failed', 10) === 3) {
                    DB::table('lead_messages')->insert(['uuid' => (string) Str::uuid(), 'tenant_id' => $lead->tenant_id, 'lead_id' => $lead->id, 'direction' => 'outbound', 'channel' => 'whatsapp', 'status' => 'failed', 'failed_at' => now()->subDay(), 'created_at' => now()->subDay(), 'updated_at' => now()->subDay()]);
                }
            }
        });
    }

    public function test_every_figure_is_the_length_of_its_list_for_a_manager_and_for_a_rep(): void
    {
        $a = $this->provisionTenant('Every Kpi A');
        $b = $this->provisionTenant('Every Kpi B');
        $rep = $this->makeUser($a['tenant']);

        $this->fill($a, 180, $rep->id);
        $this->fill($b, 240);

        foreach ([['manager', $a['admin']], ['rep', $rep]] as [$who, $user]) {
            $this->actingAs($user);
            $kpis = $this->getJson('/api/v1/kpis')->assertOk()->json('data.kpis');
            $this->assertCount(count(KpiRegistry::all()), $kpis, 'the 41 figures are all served');
            $zero = [];

            foreach ($kpis as $k) {
                // Ad figures open the campaigns screen, not a lead list: ExternalAdFiguresEqualInternalEqualListTest proves them.
                if (! str_starts_with($k['href'], '/leads')) {
                    continue;
                }

                $list = (int) $this->getJson('/api/v1'.$k['href'].'&per_page=100')->assertOk()->json('meta.total');
                $this->assertSame($k['count'], $list, "{$who}: {$k['key']} on the card is not the list it opens");
                $k['count'] === 0 && $zero[] = $k['key'];
            }

            $unexpected = array_values(array_diff($zero, self::NOT_REACHED, $who === 'rep' ? ['unassigned', 'hot_unassigned'] : []));
            $this->assertSame([], $unexpected, "{$who}: these figures are 0 on both sides, so the data proves nothing for them");
        }
    }
}
