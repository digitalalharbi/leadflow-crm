<?php

namespace Tests\Feature;

use App\Enums\LeadStatus;
use App\Enums\MessageChannel;
use App\Enums\MessageDirection;
use App\Enums\MessageStatus;
use App\Enums\Role;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The "we are late" chip: customers whose last message has waited longer than the centre's late limit. The chip's
 * number must equal the list it opens.
 * Tenant isolation: `test_another_workspaces_waits_are_not_counted` proves workspace A never counts workspace B's customers.
 */
class InboxLateChipTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->provisionTenant('Late A');
        $this->b = $this->provisionTenant('Late B');
    }

    private function customerWrote(array $t, int $hoursAgo): void
    {
        $this->asTenant($t['tenant'], function () use ($hoursAgo) {
            $lead = Lead::create([
                'full_name' => 'عميل تجريبي', 'phone' => '0551234567', 'phone_normalized' => '+9665'.self::uniqueDigits(8),
                'email' => self::uniqueDigits(6).'@customer.test', 'status' => LeadStatus::New,
            ]);
            $m = LeadMessage::create([
                'lead_id' => $lead->id, 'direction' => MessageDirection::Inbound, 'channel' => MessageChannel::Whatsapp, 'provider' => 'mock',
                'message_type' => 'text', 'body' => 'نص', 'status' => MessageStatus::Received,
            ]);
            $at = now()->subHours($hoursAgo);
            $m->forceFill(['created_at' => $at, 'updated_at' => $at])->saveQuietly();
        });
    }

    public function test_the_late_chip_counts_exactly_what_its_list_shows(): void
    {
        $this->customerWrote($this->a, 30);
        $this->customerWrote($this->a, 26);
        $this->customerWrote($this->a, 2);

        $counts = $this->actingAs($this->a['admin'])->getJson('/api/v1/inbox/counts')->assertOk()->json('data');
        $list = $this->actingAs($this->a['admin'])->getJson('/api/v1/inbox?late=1')->assertOk()->json('data');

        $this->assertSame(2, $counts['show']['late']);
        $this->assertSame(3, $counts['show']['awaiting']);
        $this->assertCount($counts['show']['late'], $list);
    }

    public function test_the_about_to_be_late_chip_is_its_own_slice_and_equals_its_list(): void
    {
        $this->customerWrote($this->a, 14);
        $this->customerWrote($this->a, 20);
        $this->customerWrote($this->a, 30);
        $this->customerWrote($this->a, 2);
        $this->customerWrote($this->b, 15);

        $counts = $this->actingAs($this->a['admin'])->getJson('/api/v1/inbox/counts')->assertOk()->json('data');
        $list = $this->actingAs($this->a['admin'])->getJson('/api/v1/inbox?soon=1')->assertOk()->json('data');

        $this->assertSame(2, $counts['show']['soon']);
        $this->assertSame(1, $counts['show']['late']);
        $this->assertCount(2, $list);
        $this->assertSame(0, $counts['approvals']);
    }

    public function test_a_rep_has_nothing_to_approve(): void
    {
        $rep = $this->makeUser($this->a['tenant'], Role::Sales);

        $this->assertSame(0, $this->actingAs($rep)->getJson('/api/v1/inbox/counts')->assertOk()->json('data.approvals'));
    }

    public function test_another_workspaces_waits_are_not_counted(): void
    {
        $this->customerWrote($this->b, 40);

        $this->assertSame(0, $this->actingAs($this->a['admin'])->getJson('/api/v1/inbox/counts')->json('data.show.late'));
        $this->assertCount(0, $this->actingAs($this->a['admin'])->getJson('/api/v1/inbox?late=1')->json('data'));
    }

    private function inProject(array $t, int $hoursAgo, string $name): string
    {
        return $this->asTenant($t['tenant'], function () use ($hoursAgo, $name) {
            $project = Project::create(['name' => $name]);
            $lead = Lead::create([
                'full_name' => 'عميل تجريبي', 'phone' => '0551234567', 'phone_normalized' => '+9665'.self::uniqueDigits(8),
                'email' => self::uniqueDigits(6).'@customer.test', 'status' => LeadStatus::New, 'project_id' => $project->id,
            ]);
            $m = LeadMessage::create([
                'lead_id' => $lead->id, 'direction' => MessageDirection::Inbound, 'channel' => MessageChannel::Whatsapp, 'provider' => 'mock',
                'message_type' => 'text', 'body' => 'نص', 'status' => MessageStatus::Received,
            ]);
            $m->forceFill(['created_at' => now()->subHours($hoursAgo)])->saveQuietly();

            return $project->uuid;
        });
    }

    public function test_project_and_period_narrow_the_list_and_every_chip_count(): void
    {
        $one = $this->inProject($this->a, 2, 'مشروع أ');
        $this->inProject($this->a, 24 * 20, 'مشروع ب');

        $inProject = $this->actingAs($this->a['admin'])->getJson('/api/v1/inbox/counts?project='.$one)->json('data.show.all');
        $recent = $this->actingAs($this->a['admin'])->getJson('/api/v1/inbox/counts?period=7')->json('data.show.all');
        $list = $this->actingAs($this->a['admin'])->getJson('/api/v1/inbox?period=7')->json('data');

        $this->assertSame(1, $inProject);
        $this->assertSame(1, $recent);
        $this->assertCount(1, $list);
    }

    public function test_another_workspaces_project_id_matches_nothing(): void
    {
        $foreign = $this->inProject($this->b, 2, 'مشروع غريب');

        $this->assertSame(0, $this->actingAs($this->a['admin'])->getJson('/api/v1/inbox/counts?project='.$foreign)->json('data.show.all'));
    }

    private function ownedBy(array $t, User $owner): void
    {
        $this->asTenant($t['tenant'], function () use ($owner) {
            $lead = Lead::create([
                'full_name' => 'عميل مسند', 'phone' => '0551234567', 'phone_normalized' => '+9665'.self::uniqueDigits(8),
                'email' => self::uniqueDigits(6).'@customer.test', 'status' => LeadStatus::New, 'assigned_to' => $owner->id,
            ]);
            LeadMessage::create([
                'lead_id' => $lead->id, 'direction' => MessageDirection::Inbound, 'channel' => MessageChannel::Whatsapp, 'provider' => 'mock',
                'message_type' => 'text', 'body' => 'نص', 'status' => MessageStatus::Received,
            ]);
        });
    }

    public function test_the_owner_filter_narrows_list_and_counts_and_names_only_this_workspaces_owners(): void
    {
        $rep = $this->makeUser($this->a['tenant'], Role::Sales);
        $this->ownedBy($this->a, $rep);
        $this->ownedBy($this->a, $rep);
        $this->ownedBy($this->a, $this->a['admin']);
        $foreignRep = $this->makeUser($this->b['tenant'], Role::Sales);
        $this->ownedBy($this->b, $foreignRep);

        $counts = $this->actingAs($this->a['admin'])->getJson('/api/v1/inbox/counts')->assertOk()->json('data');
        $this->assertSame(3, $counts['show']['all']);
        $this->assertEqualsCanonicalizing([2, 1], array_column($counts['owners'], 'n'));
        $this->assertNotContains($foreignRep->uuid, array_column($counts['owners'], 'id'));

        $mine = $this->actingAs($this->a['admin'])->getJson('/api/v1/inbox/counts?owner='.$rep->uuid)->json('data');
        $this->assertSame(2, $mine['show']['all']);
        $this->assertCount(2, $this->actingAs($this->a['admin'])->getJson('/api/v1/inbox?owner='.$rep->uuid)->json('data'));
        $this->assertCount(2, $mine['owners'], 'every name stays pickable while one is chosen');

        // Another workspace's colleague, by exact id, lists nothing here.
        $this->assertSame(0, $this->actingAs($this->a['admin'])->getJson('/api/v1/inbox/counts?owner='.$foreignRep->uuid)->json('data.show.all'));

        // A rep is not offered colleagues.
        $this->assertSame([], $this->actingAs($rep)->getJson('/api/v1/inbox/counts')->json('data.owners'));
    }

    public function test_every_conversation_carries_the_next_step_and_why_without_a_query_per_row(): void
    {
        $this->customerWrote($this->a, 30);
        $this->customerWrote($this->a, 26);

        $rows = $this->actingAs($this->a['admin'])->getJson('/api/v1/inbox')->assertOk()->json('data');
        $this->assertCount(2, $rows);
        foreach ($rows as $row) {
            $this->assertNotEmpty($row['next_action']['action']);
            $this->assertNotEmpty($row['next_action']['reason']);
            $this->assertContains($row['next_action']['urgency'], ['critical', 'high', 'medium', 'low']);
        }

        // Ten more conversations must not add a query each.
        $count = fn () => collect(\DB::getQueryLog())->count();
        \DB::flushQueryLog();
        \DB::enableQueryLog();
        $this->actingAs($this->a['admin'])->getJson('/api/v1/inbox')->assertOk();
        $few = $count();
        for ($i = 0; $i < 10; $i++) {
            $this->customerWrote($this->a, 3 + $i);
        }
        \DB::flushQueryLog();
        $this->actingAs($this->a['admin'])->getJson('/api/v1/inbox')->assertOk();
        $this->assertLessThanOrEqual($few + 2, $count(), 'the next step is read for the page, not per row');
    }

    public function test_another_workspaces_conversation_never_appears_with_a_next_step_here(): void
    {
        $this->customerWrote($this->b, 30);

        $rows = $this->actingAs($this->a['admin'])->getJson('/api/v1/inbox')->assertOk()->json('data');
        $this->assertSame([], $rows);
    }
}
