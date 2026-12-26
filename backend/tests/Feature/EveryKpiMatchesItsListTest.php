<?php

namespace Tests\Feature;

use App\Domain\Analytics\KpiRegistry;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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

    /** Figures the fixture below cannot reach: they depend on messages, automation hand-over or counted history. */
    private const NOT_REACHED = ['needs_human', 'message_failed', 'attempted_in_target', 'attention', 'attention_all', 'stalled', 'high_value', 'mine_today', 'unreachable'];

    /** A rep sees only leads assigned to them, so "no owner" is empty for them by design. */
    private function fill(array $t, int $rounds, ?int $rep = null): void
    {
        $this->asTenant($t['tenant'], function () use ($t, $rounds, $rep) {
            for ($i = 0; $i < $rounds; $i++) {
                $status = ['new', 'contacted', 'qualified', 'appointment', 'won', 'lost'][$i % 6];
                $owner = ($i % 4 === 0) ? null : ($rep ?? $t['admin']->id);
                $lead = Lead::create(['full_name' => 'ع', 'phone_normalized' => '+9665070'.self::uniqueDigits(5), 'status' => $status, 'assigned_to' => $owner, 'deal_value_minor' => $status === 'won' ? 100000 + $i : null]);
                $contacted = $status !== 'new';
                DB::table('leads')->where('id', $lead->id)->update([
                    'created_at' => $i % 5 === 0 ? now()->subMinutes(2) : now()->subDays($i % 5)->subHours(3),
                    'first_attempt_at' => $i % 4 === 1 ? now()->subDays(2) : null,
                    'first_reached_at' => $i % 8 === 1 ? now()->subDays(2) : null,
                    'temperature' => ['cold', 'warm', 'hot'][$i % 3],
                    'interest_level' => ['none', 'interested', 'hot', 'visit_ready', 'reservation_ready'][$i % 5],
                    'qualification_status' => ['unqualified', 'partially_qualified', 'qualified', 'not_qualified', 'needs_review'][$i % 5],
                    'is_priority' => $i % 7 === 0,
                    'wrong_fit' => $i % 11 === 0,
                    'next_follow_up_at' => [null, now()->subDay(), now()->addMinutes(20), now()->addDays(2)][$i % 4],
                    'first_contact_at' => $contacted ? now()->subDays(3) : null,
                    'last_contact_at' => $contacted ? now()->subDays(3) : null,
                    'first_response_at' => $i % 6 === 0 ? now()->subDays(2) : null,
                    'last_customer_message_at' => $i % 5 === 0 ? now()->subHours(2) : null,
                ]);
            }
        });
    }

    public function test_every_figure_is_the_length_of_its_list_for_a_manager_and_for_a_rep(): void
    {
        $a = $this->provisionTenant('Every Kpi A');
        $b = $this->provisionTenant('Every Kpi B');
        $rep = $this->makeUser($a['tenant']);

        $this->fill($a, 60, $rep->id);
        $this->fill($b, 120);

        foreach ([['manager', $a['admin']], ['rep', $rep]] as [$who, $user]) {
            $this->actingAs($user);
            $kpis = $this->getJson('/api/v1/kpis')->assertOk()->json('data.kpis');
            $this->assertCount(count(KpiRegistry::all()), $kpis, 'the 41 figures are all served');
            $zero = [];

            foreach ($kpis as $k) {
                $list = (int) $this->getJson('/api/v1'.$k['href'].'&per_page=100')->assertOk()->json('meta.total');
                $this->assertSame($k['count'], $list, "{$who}: {$k['key']} on the card is not the list it opens");
                $k['count'] === 0 && $zero[] = $k['key'];
            }

            $unexpected = array_values(array_diff($zero, self::NOT_REACHED, $who === 'rep' ? ['unassigned', 'hot_unassigned'] : []));
            $this->assertSame([], $unexpected, "{$who}: these figures are 0 on both sides, so the data proves nothing for them");
        }
    }
}
