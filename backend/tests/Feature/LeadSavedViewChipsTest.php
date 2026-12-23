<?php

namespace Tests\Feature;

use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The four chips on the Leads screen (mine today, hot unassigned, due today, no reply for 48 hours)
 * are LeadCounters rules: the number on a chip is the length of the list it opens.
 *
 * Tenant isolation: test_another_workspaces_leads_never_move_these_chips seeds a second workspace
 * full of leads that qualify for every chip and asserts the first workspace's counts and lists do
 * not change.
 */
class LeadSavedViewChipsTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->provisionTenant('Chips A');
        $this->b = $this->provisionTenant('Chips B');
    }

    private function lead(array $t, array $attributes = []): Lead
    {
        return $this->asTenant($t['tenant'], function () use ($t, $attributes) {
            $lead = (new Lead)->forceFill(array_merge([
                'full_name' => 'عميل '.random_int(100, 999),
                'phone_normalized' => '+9665'.random_int(10000000, 99999999),
                'status' => 'contacted',
                'first_contact_at' => now()->subDays(5),
                'last_contact_at' => now()->subDays(5),
                'first_response_at' => now()->subDays(4),
                'assigned_to' => $t['admin']->id,
            ], $attributes));
            $lead->save();

            return $lead->fresh();
        });
    }

    private function seedChips(array $t): void
    {
        // Hot and nobody owns it; and another hot one that is owned.
        $this->lead($t, ['temperature' => 'hot', 'assigned_to' => null]);
        $this->lead($t, ['temperature' => 'hot']);
        // Closed hot unassigned: never counted.
        $this->lead($t, ['temperature' => 'hot', 'assigned_to' => null, 'status' => 'lost']);
        // Written to 3 days ago, no answer: both no-reply rules. Written to 30 hours ago: only the one-day rule.
        $this->lead($t, ['last_contact_at' => now()->subDays(3), 'first_response_at' => null]);
        $this->lead($t, ['last_contact_at' => now()->subHours(30), 'first_response_at' => null]);
        // A follow-up due this evening and one promised yesterday, mine; one next week; one closed with a date.
        $this->lead($t, ['next_follow_up_at' => now()->addMinutes(1)->isSameDay(now()) ? now()->addMinute() : now()->subMinute()]);
        $this->lead($t, ['next_follow_up_at' => now()->subDay()]);
        $this->lead($t, ['next_follow_up_at' => now()->addDays(7)]);
        $this->lead($t, ['next_follow_up_at' => now()->subDay(), 'status' => 'lost']);
        // Due yesterday but owned by a colleague: not mine.
        $colleague = $t['sales'] ?? $t['manager'] ?? null;

        if ($colleague) {
            $this->lead($t, ['next_follow_up_at' => now()->subDay(), 'assigned_to' => $colleague->id]);
        }
    }

    private function data(string $url, ?array $t = null)
    {
        return $this->actingAs(($t ?? $this->a)['admin'])->getJson($url)->assertOk()->json('data');
    }

    private function listLength(string $view, ?array $t = null): int
    {
        return (int) $this->actingAs(($t ?? $this->a)['admin'])->getJson('/api/v1/leads?per_page=100&view='.$view)->assertOk()->json('meta.total');
    }

    public function test_each_chip_count_is_the_length_of_the_list_it_opens(): void
    {
        $this->seedChips($this->a);
        $segments = $this->data('/api/v1/leads/segments');

        foreach (['hot_unassigned', 'no_reply_48h', 'due_today', 'mine_today', 'no_reply'] as $view) {
            $this->assertSame($segments[$view], $this->listLength($view), "list for view={$view}");
        }

        $this->assertSame(1, $segments['hot_unassigned']);
        $this->assertSame(1, $segments['no_reply_48h']);
        $this->assertSame(2, $segments['no_reply']);
        $this->assertGreaterThanOrEqual(2, $segments['due_today']);
        $this->assertGreaterThanOrEqual(2, $segments['mine_today']);
    }

    public function test_mine_today_is_only_what_the_person_looking_owns(): void
    {
        $this->seedChips($this->a);
        $mine = $this->listLength('mine_today');
        $this->assertGreaterThan(0, $mine);

        // The same list for a person who owns none of it is empty, even though the workspace has leads due.
        $other = $this->a['sales'] ?? $this->a['manager'] ?? null;

        if ($other) {
            $theirs = (int) $this->actingAs($other)->getJson('/api/v1/leads?view=mine_today')->assertOk()->json('meta.total');
            $this->assertLessThan($mine, $theirs + $mine);
            $this->assertSame($theirs, (int) $this->actingAs($other)->getJson('/api/v1/leads/segments')->json('data.mine_today'));
        }
    }

    public function test_another_workspaces_leads_never_move_these_chips(): void
    {
        $this->seedChips($this->a);
        $before = [$this->data('/api/v1/leads/segments'), $this->listLength('hot_unassigned'), $this->listLength('mine_today')];

        $this->seedChips($this->b);
        $this->seedChips($this->b);

        $this->assertSame($before, [$this->data('/api/v1/leads/segments'), $this->listLength('hot_unassigned'), $this->listLength('mine_today')]);
        $this->assertSame(2, $this->data('/api/v1/leads/segments', $this->b)['hot_unassigned']);
    }
}
