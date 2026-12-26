<?php

namespace Tests\Feature;

use App\Enums\LeadStatus;
use App\Enums\MessageChannel;
use App\Enums\MessageDirection;
use App\Enums\MessageStatus;
use App\Enums\Role;
use App\Models\AttentionSnapshot;
use App\Models\Lead;
use App\Models\LeadMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The decision loop of the home: each conversation says what to do next, every attention number opens a list as long as
 * the number, and the day says whether a row moved.
 * Tenant isolation: `test_another_workspaces_failures_and_snapshots_never_reach_this_one`.
 */
class DecisionLoopTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->provisionTenant('Loop A');
        $this->b = $this->provisionTenant('Loop B');
    }

    private function lead(array $t, array $over = []): Lead
    {
        return $this->asTenant($t['tenant'], fn () => Lead::create($over + [
            'full_name' => 'عميل '.self::uniqueDigits(3), 'phone_normalized' => '+9665'.self::uniqueDigits(8), 'status' => LeadStatus::New,
            'assigned_to' => $t['admin']->id,
        ]));
    }

    private function message(array $t, Lead $lead, MessageDirection $dir, MessageStatus $status, int $daysAgo = 0): void
    {
        $this->asTenant($t['tenant'], function () use ($lead, $dir, $status, $daysAgo) {
            $m = LeadMessage::create([
                'lead_id' => $lead->id, 'direction' => $dir, 'channel' => MessageChannel::Whatsapp, 'provider' => 'mock',
                'message_type' => 'text', 'body' => 'نص', 'status' => $status,
            ]);
            $m->forceFill(['created_at' => now()->subDays($daysAgo), 'updated_at' => now()->subDays($daysAgo)])->saveQuietly();
        });
    }

    private function attention(array $t, $as = null): array
    {
        return collect($this->actingAs($as ?? $t['admin'])->getJson('/api/v1/dashboard/command')->assertOk()->json('data.attention'))->keyBy('key')->all();
    }

    public function test_a_conversation_carries_the_next_step_and_why(): void
    {
        $lead = $this->lead($this->a);
        $this->message($this->a, $lead, MessageDirection::Inbound, MessageStatus::Received);

        $item = $this->actingAs($this->a['admin'])->getJson('/api/v1/inbox')->assertOk()->json('data.0');

        $this->assertNotEmpty($item['next_action']['action']);
        $this->assertNotEmpty($item['next_action']['reason']);
        $this->assertContains($item['next_action']['urgency'], ['critical', 'high', 'medium', 'low', 'none']);
    }

    public function test_the_message_failure_row_counts_customers_and_opens_exactly_that_list(): void
    {
        $one = $this->lead($this->a);
        $two = $this->lead($this->a);
        $old = $this->lead($this->a);
        // Two failures for one customer are one customer; a failure from a month ago is history.
        $this->message($this->a, $one, MessageDirection::Outbound, MessageStatus::Failed);
        $this->message($this->a, $one, MessageDirection::Outbound, MessageStatus::Failed, 1);
        $this->message($this->a, $two, MessageDirection::Outbound, MessageStatus::Failed, 2);
        $this->message($this->a, $old, MessageDirection::Outbound, MessageStatus::Failed, 30);

        $row = $this->attention($this->a)['message_failures'];
        $list = $this->actingAs($this->a['admin'])->getJson('/api/v1/leads?view=message_failed&per_page=100')->assertOk()->json('data');

        $this->assertSame(2, $row['count']);
        $this->assertSame('/leads?view=message_failed', $row['href']);
        $this->assertCount($row['count'], $list);
    }

    public function test_the_day_says_whether_a_row_moved(): void
    {
        $leads = collect(range(1, 4))->map(fn () => $this->lead($this->a, ['assigned_to' => null]));

        $first = $this->attention($this->a)['unassigned'];
        $this->assertSame(['before' => 4, 'after' => 4, 'status' => 'pending'], $first['impact'], 'too early to say, and said so');

        // The baseline is hours old and two customers were given an owner.
        AttentionSnapshot::withoutGlobalScopes()->where('tenant_id', $this->a['tenant']->id)->update(['seen_at' => now()->subHours(3)]);
        $this->asTenant($this->a['tenant'], fn () => $leads->take(2)->each(fn (Lead $l) => $l->forceFill(['assigned_to' => $this->a['admin']->id])->save()));

        $later = $this->attention($this->a)['unassigned'];
        $this->assertSame(['before' => 4, 'after' => 2, 'status' => 'improved'], $later['impact']);
        $this->assertSame(1, AttentionSnapshot::withoutGlobalScopes()->where('tenant_id', $this->a['tenant']->id)->where('key', 'unassigned')->count(), 'one baseline per row per day');
    }

    public function test_a_rep_gets_no_workspace_baseline(): void
    {
        $rep = $this->makeUser($this->a['tenant'], Role::Sales);
        $this->lead($this->a, ['assigned_to' => $rep->id, 'status' => LeadStatus::New]);
        $this->lead($this->a)->forceFill(['is_priority' => true])->save();

        $rows = $this->attention($this->a, $rep);

        foreach ($rows as $row) {
            $this->assertArrayNotHasKey('impact', $row);
        }
        $this->assertSame(0, AttentionSnapshot::withoutGlobalScopes()->where('tenant_id', $this->a['tenant']->id)->count());
    }

    public function test_another_workspaces_failures_and_snapshots_never_reach_this_one(): void
    {
        $theirs = $this->lead($this->b, ['assigned_to' => null]);
        $this->message($this->b, $theirs, MessageDirection::Outbound, MessageStatus::Failed);
        $this->attention($this->b);

        $mine = $this->attention($this->a);

        $this->assertArrayNotHasKey('message_failures', $mine);
        $this->assertArrayNotHasKey('unassigned', $mine);
        $this->asTenant($this->a['tenant'], fn () => $this->assertSame(0, AttentionSnapshot::query()->count(), 'workspace A sees none of B\'s baselines'));
        $this->actingAs($this->a['admin'])->getJson('/api/v1/leads?view=message_failed')->assertOk()->assertJsonCount(0, 'data');
    }
}
