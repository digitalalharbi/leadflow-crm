<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Events\LeadAssigned;
use App\Events\LeadCreated;
use App\Events\LeadLost;
use App\Events\LeadOutcomeRecorded;
use App\Events\LeadQualified;
use App\Events\LeadReplied;
use App\Events\LeadSignal;
use App\Events\LeadStageChanged;
use App\Events\LeadWon;
use App\Models\Lead;
use App\Models\LostReason;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Ten leads at once go through the same rules as one: policy, stage logic, history, and a reason for every loss. */
class LeadBulkActionsTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        // What follows a stage change (automation, live updates) is not under test here.
        Event::fake([LeadSignal::class, LeadAssigned::class, LeadQualified::class, LeadWon::class, LeadLost::class, LeadStageChanged::class, LeadReplied::class, LeadCreated::class, LeadOutcomeRecorded::class]);
        $this->a = $this->provisionTenant('Bulk A');
        $this->b = $this->provisionTenant('Bulk B');
    }

    private function lead(array $t, array $attributes = []): Lead
    {
        return $this->asTenant($t['tenant'], fn () => Lead::create(array_merge([
            'full_name' => 'عميل '.random_int(100, 999),
            'phone_normalized' => '+9665'.random_int(10000000, 99999999),
            'status' => 'new',
        ], $attributes)));
    }

    private function bulk($as, array $payload)
    {
        return $this->actingAs($as)->postJson('/api/v1/leads/bulk', $payload);
    }

    public function test_another_company_cannot_touch_or_learn_of_these_leads_in_bulk(): void
    {
        $mine = $this->lead($this->a);
        $theirs = $this->lead($this->b);

        $res = $this->bulk($this->a['admin'], ['action' => 'status', 'status' => 'contacted', 'ids' => [$mine->uuid, $theirs->uuid]])
            ->assertOk();

        $this->assertSame(1, $res->json('data.done'));
        $this->assertSame([['id' => $theirs->uuid, 'reason' => 'not_found']], $res->json('data.skipped'));
        $this->assertSame('new', $this->asTenant($this->b['tenant'], fn () => $theirs->fresh()->status->value));

        $this->bulk($this->a['admin'], ['action' => 'delete', 'confirm' => true, 'ids' => [$theirs->uuid]])->assertOk()->assertJsonPath('data.done', 0);
        $this->assertNotNull($this->asTenant($this->b['tenant'], fn () => Lead::find($theirs->id)));
    }

    public function test_stage_is_moved_with_its_history_and_a_loss_needs_a_reason(): void
    {
        $one = $this->lead($this->a);
        $two = $this->lead($this->a);
        $ids = [$one->uuid, $two->uuid];

        $this->bulk($this->a['admin'], ['action' => 'status', 'status' => 'qualified', 'ids' => $ids])->assertOk()->assertJsonPath('data.done', 2);
        $this->assertDatabaseHas('lead_activities', ['lead_id' => $one->id, 'type' => 'status_changed']);

        $this->bulk($this->a['admin'], ['action' => 'status', 'status' => 'lost', 'ids' => $ids])
            ->assertStatus(422)->assertJsonValidationErrors('lost_reason_id');
        $this->assertSame('qualified', $this->asTenant($this->a['tenant'], fn () => $one->fresh()->status->value));

        $reason = $this->asTenant($this->a['tenant'], fn () => LostReason::where('key', 'budget')->first());
        $this->bulk($this->a['admin'], ['action' => 'status', 'status' => 'lost', 'lost_reason_id' => $reason->uuid, 'ids' => $ids])
            ->assertOk()->assertJsonPath('data.done', 2);

        $fresh = $this->asTenant($this->a['tenant'], fn () => $one->fresh());
        $this->assertSame($reason->id, $fresh->lost_reason_id);
        $this->assertNotNull($fresh->lost_at);
    }

    public function test_assign_needs_the_assign_right_and_an_active_person_of_the_same_company(): void
    {
        $lead = $this->lead($this->a);
        $rep = $this->makeUser($this->a['tenant'], Role::Sales);
        $foreign = $this->makeUser($this->b['tenant'], Role::Sales);

        $this->bulk($this->a['admin'], ['action' => 'assign', 'assigned_to' => $foreign->uuid, 'ids' => [$lead->uuid]])->assertStatus(422);

        $this->bulk($this->a['admin'], ['action' => 'assign', 'assigned_to' => $rep->uuid, 'ids' => [$lead->uuid]])->assertOk()->assertJsonPath('data.done', 1);
        $this->assertSame($rep->id, $this->asTenant($this->a['tenant'], fn () => $lead->fresh()->assigned_to));

        // A rep sees only their own leads and may not reassign: the one they own is skipped, not moved.
        $other = $this->makeUser($this->a['tenant'], Role::Sales);
        $res = $this->bulk($rep, ['action' => 'assign', 'assigned_to' => $other->uuid, 'ids' => [$lead->uuid]])->assertOk();
        $this->assertSame('forbidden', $res->json('data.skipped.0.reason'));
        $this->assertSame($rep->id, $this->asTenant($this->a['tenant'], fn () => $lead->fresh()->assigned_to));
    }

    public function test_tags_are_added_and_removed_without_touching_the_others(): void
    {
        $lead = $this->lead($this->a);
        $this->asTenant($this->a['tenant'], fn () => $lead->forceFill(['tags' => ['vip', 'old']])->save());

        $this->bulk($this->a['admin'], ['action' => 'tags', 'add_tags' => ['new'], 'remove_tags' => ['old'], 'ids' => [$lead->uuid]])
            ->assertOk()->assertJsonPath('data.done', 1);

        $tags = $this->asTenant($this->a['tenant'], fn () => $lead->fresh()->tags);
        $this->assertEqualsCanonicalizing(['vip', 'new'], $tags);

        $this->bulk($this->a['admin'], ['action' => 'tags', 'ids' => [$lead->uuid]])->assertStatus(422);
    }

    public function test_delete_needs_confirmation_and_the_admin_right_and_is_soft(): void
    {
        $lead = $this->lead($this->a);
        $manager = $this->makeUser($this->a['tenant'], Role::Manager);

        $this->bulk($this->a['admin'], ['action' => 'delete', 'ids' => [$lead->uuid]])->assertStatus(422)->assertJsonValidationErrors('confirm');

        $res = $this->bulk($manager, ['action' => 'delete', 'confirm' => true, 'ids' => [$lead->uuid]])->assertOk();
        $this->assertSame('forbidden', $res->json('data.skipped.0.reason'));

        $this->bulk($this->a['admin'], ['action' => 'delete', 'confirm' => true, 'ids' => [$lead->uuid]])->assertOk()->assertJsonPath('data.done', 1);
        $this->assertSoftDeleted('leads', ['id' => $lead->id]);
    }

    public function test_the_batch_is_capped(): void
    {
        $ids = array_map(fn () => (string) Str::uuid(), range(1, 201));

        $this->bulk($this->a['admin'], ['action' => 'temperature', 'temperature' => 'hot', 'ids' => $ids])->assertStatus(422)->assertJsonValidationErrors('ids');
    }
}
