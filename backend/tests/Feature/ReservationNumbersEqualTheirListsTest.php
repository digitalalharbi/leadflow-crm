<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\Project;
use App\Models\Property;
use App\Models\Reservation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Reservations and sales: each number the real-estate report prints (open, converted, lapsed, sales) is the length of
 * the list that opens from it, for the manager and for a rep over their own customers, and one customer's reservations
 * are listed by `lead_id`. A second workspace with its own rows changes none of it. Fixtures use no clock arithmetic.
 */
class ReservationNumbersEqualTheirListsTest extends TestCase
{
    use RefreshDatabase;

    private function world(array $t, array $statuses, int $owner): array
    {
        $project = $this->asTenant($t['tenant'], fn () => Project::create(['name' => 'مشروع']));
        $leads = [];

        foreach ($statuses as $i => $status) {
            $leads[] = $this->asTenant($t['tenant'], function () use ($project, $status, $i, $owner) {
                $lead = Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+9665'.self::uniqueDigits(8), 'assigned_to' => $owner, 'project_id' => $project->id]);
                $unit = Property::create(['project_id' => $project->id, 'code' => 'U-'.$i.self::uniqueDigits(4), 'property_type' => 'apartment', 'price_minor' => 90_000_000]);
                Reservation::create(['lead_id' => $lead->id, 'property_id' => $unit->id, 'project_id' => $project->id, 'status' => $status, 'reserved_at' => now(), 'expires_at' => now()->addDays(3)]);

                return $lead;
            });
        }

        return $leads;
    }

    public function test_report_numbers_equal_their_lists_and_another_workspace_changes_nothing(): void
    {
        $a = $this->provisionTenant('Res A');
        $b = $this->provisionTenant('Res B');
        $this->world($a, ['pending', 'confirmed', 'converted', 'cancelled', 'expired', 'expired'], $a['admin']->id);
        $this->world($b, ['pending', 'pending', 'converted', 'cancelled'], $b['admin']->id);

        $this->actingAs($a['admin']);
        $money = $this->getJson('/api/v1/reports/real-estate?days=30')->assertOk()->json('data.real_estate.money');

        $list = fn (string $q) => count($this->getJson('/api/v1/reservations?per_page=100&'.$q)->assertOk()->json('data'));
        $this->assertSame(2, $money['reservations']['open']);
        $this->assertSame($money['reservations']['open'], $list('bucket=open'));
        $this->assertSame($money['reservations']['converted'], $list('status=converted'));
        $this->assertSame($money['reservations']['lapsed'], $list('status=cancelled') + $list('status=expired'));
    }

    public function test_a_customers_reservations_are_listed_by_lead_and_a_rep_sees_only_their_own(): void
    {
        $a = $this->provisionTenant('Res C');
        $b = $this->provisionTenant('Res D');
        $rep = $this->makeUser($a['tenant']);
        [$mine] = $this->world($a, ['pending'], $rep->id);
        [$theirs] = $this->world($a, ['confirmed'], $a['admin']->id);
        [$foreign] = $this->world($b, ['pending'], $b['admin']->id);

        $this->actingAs($a['admin']);
        $this->assertCount(1, $this->getJson("/api/v1/reservations?lead_id={$mine->uuid}")->assertOk()->json('data'));
        $this->assertCount(0, $this->getJson("/api/v1/reservations?lead_id={$foreign->uuid}")->assertOk()->json('data'));

        $this->actingAs($rep);
        $this->assertCount(1, $this->getJson('/api/v1/reservations?per_page=100')->assertOk()->json('data'));
        $this->assertCount(1, $this->getJson("/api/v1/reservations?lead_id={$mine->uuid}")->assertOk()->json('data'));
        $this->assertCount(0, $this->getJson("/api/v1/reservations?lead_id={$theirs->uuid}")->assertOk()->json('data'));
    }
}
