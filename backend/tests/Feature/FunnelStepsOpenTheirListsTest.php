<?php

namespace Tests\Feature;

use App\Domain\Analytics\LeadFunnel;
use App\Models\Appointment;
use App\Models\Lead;
use App\Models\Project;
use App\Models\Property;
use App\Models\Reservation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Lead to opportunity to booking to reservation to sale: every step of the full funnel (contacted, replied, qualified,
 * interested, appointment, visit, reservation, negotiation, won) is a number whose card opens `/leads?funnel=<step>`, and the
 * list has exactly that many rows. A second workspace with its own journey changes none of them. No clock arithmetic.
 */
class FunnelStepsOpenTheirListsTest extends TestCase
{
    use RefreshDatabase;

    private function journey(array $t, int $unitsOffset = 0): void
    {
        $project = $this->asTenant($t['tenant'], fn () => Project::create(['name' => 'مشروع']));
        $mk = fn (string $status, array $extra = []) => $this->asTenant($t['tenant'], function () use ($t, $status, $extra) {
            $lead = Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+9665'.self::uniqueDigits(8), 'assigned_to' => $t['admin']->id]);
            DB::table('leads')->where('id', $lead->id)->update(['status' => $status] + $extra);

            return $lead->fresh();
        });

        $mk('new');
        $mk('contacted', ['first_contact_at' => now()->subDays(2)]);
        $mk('replied', ['first_contact_at' => now()->subDays(2), 'first_response_at' => now()->subDay()]);
        $mk('qualified', ['first_contact_at' => now()->subDays(2), 'qualification_status' => 'qualified']);
        $mk('negotiation', ['first_contact_at' => now()->subDays(2)]);
        $mk('won', ['first_contact_at' => now()->subDays(5), 'won_at' => now()->subDay()]);
        $booked = $mk('contacted', ['first_contact_at' => now()->subDays(2)]);
        $this->asTenant($t['tenant'], fn () => Appointment::create(['lead_id' => $booked->id, 'assigned_to' => $t['admin']->id, 'scheduled_at' => now()->addDays(3), 'status' => 'confirmed']));
        $visited = $mk('contacted', ['first_contact_at' => now()->subDays(3)]);
        $this->asTenant($t['tenant'], fn () => Appointment::create(['lead_id' => $visited->id, 'assigned_to' => $t['admin']->id, 'scheduled_at' => now()->subDays(1), 'status' => 'completed']));
        $reserved = $mk('contacted', ['first_contact_at' => now()->subDays(3)]);
        $unit = $this->asTenant($t['tenant'], fn () => Property::create(['project_id' => $project->id, 'code' => 'U-'.$unitsOffset, 'property_type' => 'apartment', 'price_minor' => 90_000_000]));
        $this->asTenant($t['tenant'], fn () => Reservation::create(['lead_id' => $reserved->id, 'property_id' => $unit->id, 'project_id' => $project->id, 'status' => 'pending', 'reserved_at' => now(), 'expires_at' => now()->addDays(3)]));
    }

    public function test_every_funnel_step_equals_the_list_it_opens_and_another_workspace_changes_nothing(): void
    {
        $a = $this->provisionTenant('Funnel A');
        $b = $this->provisionTenant('Funnel B');
        $this->journey($a);
        $this->journey($b, 1);
        $this->journey($b, 2);

        $this->actingAs($a['admin']);
        $counts = $this->asTenant($a['tenant'], fn () => LeadFunnel::full(Lead::query()));

        $drift = [];
        foreach (LeadFunnel::FULL_STEPS as $step) {
            if ($step === 'leads') {
                continue;
            }
            $rows = count($this->getJson("/api/v1/leads?funnel={$step}&per_page=100")->assertOk()->json('data'));
            if ($rows !== $counts[$step]) {
                $drift[] = "{$step}: card {$counts[$step]} list {$rows}";
            }
        }

        $this->assertSame([], $drift, 'a funnel card and the list it opens disagree');
        $this->assertSame(1, $counts['won']);
        $this->assertSame(2, $counts['reservation'], 'a won lead is past reservation');
        $this->assertSame(9, $counts['leads']);
    }
}
