<?php

namespace Tests\Feature;

use App\Events\LeadAssigned;
use App\Events\LeadCreated;
use App\Events\LeadSignal;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * The manager's team screen: every person's open, stalled and overdue number is the length of the list that number opens
 * (`/leads?assigned_to=<person>&open=1|stalled=1|overdue=1`, the links the team board uses), the unassigned number opens the unassigned open list, and the team total is
 * the sum of the rows. A second workspace with its own team changes none of it, and a rep is refused the colleagues' view.
 * Fixtures use fixed far-past dates, never now() arithmetic.
 */
class SalesTeamNumbersEqualTheirListsTest extends TestCase
{
    use RefreshDatabase;

    private function lead(array $t, ?int $owner, array $columns = []): void
    {
        $this->asTenant($t['tenant'], function () use ($owner, $columns) {
            $lead = Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+9665'.self::uniqueDigits(8), 'assigned_to' => $owner]);
            if ($columns !== []) {
                DB::table('leads')->where('id', $lead->id)->update($columns);
            }
        });
    }

    private function team(array $t, int $scale): array
    {
        $one = $this->makeUser($t['tenant']);
        $two = $this->makeUser($t['tenant']);
        $old = '2026-01-01 10:00:00';

        for ($i = 0; $i < 2 * $scale; $i++) {
            $this->lead($t, $one->id);
        }
        $this->lead($t, $one->id, ['next_follow_up_at' => $old, 'first_contact_at' => $old, 'last_contact_at' => $old]);
        $this->lead($t, $one->id, ['status' => 'contacted', 'first_contact_at' => $old, 'last_contact_at' => $old]);
        $this->lead($t, $two->id, ['next_follow_up_at' => $old, 'status' => 'contacted', 'first_contact_at' => $old, 'last_contact_at' => $old]);
        $this->lead($t, $two->id);
        $this->lead($t, $two->id, ['status' => 'lost', 'lost_at' => $old, 'first_contact_at' => $old]);
        $this->lead($t, null);
        $this->lead($t, null);

        return [$one, $two];
    }

    public function test_every_team_number_equals_the_list_it_opens_and_another_workspace_changes_nothing(): void
    {
        Event::fake([LeadCreated::class, LeadSignal::class, LeadAssigned::class]);
        $a = $this->provisionTenant('Team A');
        $b = $this->provisionTenant('Team B');
        $this->team($a, 2);
        $this->team($b, 5);

        $this->actingAs($a['admin']);
        $cap = $this->getJson('/api/v1/sales/capacity')->assertOk()->json('data');
        $list = fn (string $q) => count($this->getJson('/api/v1/leads?per_page=100&'.$q)->assertOk()->json('data'));

        $this->assertCount(2, $cap['people']);

        foreach ($cap['people'] as $row) {
            foreach (['open', 'stalled', 'overdue'] as $key) {
                $this->assertSame($row[$key], $list("assigned_to={$row['user']['id']}&{$key}=1"), "{$row['user']['name']} {$key}");
            }
        }

        $this->assertSame($cap['unassigned'], $list('unassigned=1&open=1'));
        $this->assertSame(array_sum(array_column($cap['people'], 'open')), $cap['team']['open']);
        $this->assertGreaterThan(0, array_sum(array_column($cap['people'], 'stalled')));
        $this->assertGreaterThan(0, array_sum(array_column($cap['people'], 'overdue')));
    }

    public function test_a_rep_is_refused_the_colleagues_view(): void
    {
        $a = $this->provisionTenant('Team C');
        $rep = $this->makeUser($a['tenant']);

        $this->actingAs($rep)->getJson('/api/v1/sales/capacity')->assertForbidden();
    }
}
