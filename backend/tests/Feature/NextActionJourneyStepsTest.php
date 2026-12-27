<?php

namespace Tests\Feature;

use App\Domain\Leads\NextBestAction;
use App\Models\Appointment;
use App\Models\Lead;
use App\Models\Project;
use App\Models\Property;
use App\Models\Reservation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The next task follows the customer through appointment, visit, reservation and sale, and each step names its evidence
 * (the record it read). A record in another workspace changes nothing. Fixed dates only: no clock arithmetic.
 */
class NextActionJourneyStepsTest extends TestCase
{
    use RefreshDatabase;

    private function lead(array $t, string $status = 'appointment'): Lead
    {
        return $this->asTenant($t['tenant'], function () use ($t, $status) {
            $lead = Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+9665'.self::uniqueDigits(8), 'assigned_to' => $t['admin']->id]);
            DB::table('leads')->where('id', $lead->id)->update(['status' => $status, 'first_contact_at' => '2026-11-20 10:00:00']);

            return $lead->fresh();
        });
    }

    private function appointment(array $t, Lead $lead, string $status): void
    {
        $this->asTenant($t['tenant'], fn () => Appointment::create(['lead_id' => $lead->id, 'assigned_to' => $t['admin']->id, 'scheduled_at' => '2027-01-10 10:00:00', 'status' => $status]));
    }

    private function reservation(array $t, Lead $lead, string $status): void
    {
        $this->asTenant($t['tenant'], function () use ($lead, $status) {
            $project = Project::create(['name' => 'مشروع']);
            $unit = Property::create(['project_id' => $project->id, 'code' => 'U-'.self::uniqueDigits(4), 'property_type' => 'apartment', 'price_minor' => 90_000_000]);
            Reservation::create(['lead_id' => $lead->id, 'property_id' => $unit->id, 'project_id' => $project->id, 'status' => $status, 'reserved_at' => '2026-12-20 10:00:00', 'expires_at' => '2027-01-20 10:00:00']);
        });
    }

    private function next(array $t, Lead $lead): string
    {
        return $this->asTenant($t['tenant'], fn () => app(NextBestAction::class)->for(Lead::query()->whereKey($lead->id)->first(), 30)['action']);
    }

    public function test_every_step_has_its_own_next_task_and_another_workspace_changes_nothing(): void
    {
        $a = $this->provisionTenant('Steps A');
        $b = $this->provisionTenant('Steps B');

        $booked = $this->lead($a);
        $this->appointment($a, $booked, 'confirmed');
        $visited = $this->lead($a);
        $this->appointment($a, $visited, 'completed');
        $pending = $this->lead($a, 'negotiation');
        $this->reservation($a, $pending, 'pending');
        $confirmed = $this->lead($a, 'negotiation');
        $this->reservation($a, $confirmed, 'confirmed');

        // The same shapes in the other workspace must not leak across.
        $foreign = $this->lead($b);
        $this->appointment($b, $foreign, 'completed');
        $bare = $this->lead($a);

        $this->assertSame('prepare_visit', $this->next($a, $booked));
        $this->assertSame('offer_reservation', $this->next($a, $visited));
        $this->assertSame('confirm_reservation', $this->next($a, $pending));
        $this->assertSame('close_sale', $this->next($a, $confirmed));
        $this->assertNotContains($this->next($a, $bare), ['prepare_visit', 'offer_reservation', 'confirm_reservation', 'close_sale']);
        $this->assertSame('offer_reservation', $this->next($b, $foreign));
    }

    public function test_a_lead_before_the_appointment_stage_costs_no_extra_lookup(): void
    {
        $a = $this->provisionTenant('Steps C');
        $lead = $this->lead($a, 'contacted');
        $this->appointment($a, $lead, 'completed');

        $this->assertNotSame('offer_reservation', $this->next($a, $lead));
    }
}
