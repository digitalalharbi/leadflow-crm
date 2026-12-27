<?php

namespace Tests\Feature;

use App\Domain\Leads\LeadViews;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Every named rule behind a chip (qualified, not qualified, needs review, unassessed, hot, overdue, ...): the number
 * `/leads/segments` shows equals the length of the list `/leads?view=<rule>` opens, for a workspace with a varied set of
 * leads, and a second workspace with its own leads changes none of them.
 */
class EveryLeadRuleEqualsItsListTest extends TestCase
{
    use RefreshDatabase;

    private function populate(array $t, int $n): void
    {
        $statuses = ['new', 'contacted', 'qualified', 'negotiation', 'won', 'new', 'new', 'contacted'];
        $quals = [null, 'qualified', 'not_qualified', 'needs_review', 'qualified', null];
        $temps = [null, 'hot', 'warm', 'cold'];

        for ($i = 0; $i < $n; $i++) {
            $lead = $this->asTenant($t['tenant'], fn () => Lead::create([
                'full_name' => 'عميل '.$i,
                'phone_normalized' => '+9665'.self::uniqueDigits(8),
                'assigned_to' => $i % 4 === 0 ? null : $t['admin']->id,
            ]));
            $status = $statuses[$i % count($statuses)];
            DB::table('leads')->where('id', $lead->id)->update(array_filter([
                'status' => $status,
                'won_at' => $status === 'won' ? now()->subDay() : null,
                'qualification_status' => $quals[$i % count($quals)],
                'temperature' => $temps[$i % count($temps)],
                'is_priority' => $i % 7 === 0,
                'wrong_fit' => $i % 11 === 0,
                'first_contact_at' => ($i % 3 === 0 || $status !== 'new') ? now()->subDays(3) : null,
                'first_response_at' => $i % 5 === 0 ? now()->subDays(2) : null,
                'last_customer_message_at' => $i % 6 === 0 ? now()->subHours(60) : null,
                'next_follow_up_at' => [now()->subDay(), now()->addHours(2), now()->addDays(5), null][$i % 4],
                'history_imported_at' => $i % 13 === 0 ? now()->subDays(40) : null,
                'created_at' => $i % 9 === 0 ? now()->subDays(20) : now()->subHours($i),
            ], fn ($v) => $v !== null));
        }
    }

    public function test_each_segment_number_equals_the_list_it_opens_and_another_workspace_changes_nothing(): void
    {
        $a = $this->provisionTenant('Rules A');
        $b = $this->provisionTenant('Rules B');
        $this->populate($a, 60);
        $this->populate($b, 45);

        $this->actingAs($a['admin']);
        $segments = $this->getJson('/api/v1/leads/segments')->assertOk()->json('data');
        $this->assertSame(60, $segments['all']);

        $drift = [];
        foreach (LeadViews::KEYS as $key) {
            $list = $this->getJson("/api/v1/leads?view={$key}&per_page=100")->assertOk();
            $rows = count($list->json('data'));
            if ($rows !== $segments[$key]) {
                $drift[] = "{$key}: number {$segments[$key]} list {$rows}";
            }
        }

        $this->assertSame([], $drift, 'a chip number and the list it opens disagree');
        $this->assertGreaterThanOrEqual(15, collect(LeadViews::KEYS)->filter(fn ($k) => $segments[$k] > 0)->count(), 'the seed must exercise most rules');
    }
}
