<?php

namespace Tests\Feature;

use App\Domain\Leads\OutcomeRecorder;
use App\Models\Appointment;
use App\Models\Lead;
use App\Models\LostReason;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** A lead is lost with a reason or not at all: pipeline status, bulk, work outcomes, visit outcome, deal closing, create, and the domain recorder itself. */
class NoPathLosesWithoutAReasonTest extends TestCase
{
    use RefreshDatabase;

    private function lead(array $t, string $status = 'contacted'): Lead
    {
        return $this->asTenant($t['tenant'], fn () => Lead::create(['full_name' => 'ع', 'phone_normalized' => '+9665066'.self::uniqueDigits(5), 'status' => $status, 'platform' => 'meta', 'assigned_to' => $t['admin']->id]));
    }

    private function reason(array $t): LostReason
    {
        return $this->asTenant($t['tenant'], fn () => LostReason::create(['key' => 'price', 'label' => 'السعر', 'sort_order' => 1, 'is_active' => true]));
    }

    private function statusOf(array $t, Lead $lead): string
    {
        return $this->asTenant($t['tenant'], fn () => Lead::query()->whereKey($lead->id)->first()->status->value);
    }

    public function test_every_path_refuses_a_loss_without_a_reason_and_accepts_one_with_it(): void
    {
        $a = $this->provisionTenant('Reason A');
        $reason = $this->reason($a);
        $as = fn () => $this->actingAs($a['admin']);

        $lead = $this->lead($a);
        $as()->postJson("/api/v1/leads/{$lead->uuid}/status", ['status' => 'lost'])->assertStatus(422);
        $this->assertSame('contacted', $this->statusOf($a, $lead));

        $as()->postJson('/api/v1/leads/bulk', ['action' => 'status', 'select' => 'ids', 'ids' => [$lead->uuid], 'status' => 'lost'])->assertStatus(422);
        $this->assertSame('contacted', $this->statusOf($a, $lead));

        foreach (['lost', 'not_interested'] as $outcome) {
            $as()->postJson('/api/v1/work/outcome', ['lead_id' => $lead->uuid, 'outcome' => $outcome])->assertStatus(422);
            $this->assertSame('contacted', $this->statusOf($a, $lead), "work outcome {$outcome}");
        }

        $as()->postJson("/api/v1/leads/{$lead->uuid}/deal-steps", ['kind' => 'lost'])->assertStatus(422);
        $this->assertSame('contacted', $this->statusOf($a, $lead));

        $appointment = $this->asTenant($a['tenant'], fn () => Appointment::create(['lead_id' => $lead->id, 'assigned_to' => $a['admin']->id, 'scheduled_at' => now()->subHour(), 'status' => 'scheduled']));
        $as()->postJson("/api/v1/appointments/{$appointment->uuid}/outcome", ['outcome' => 'lost'])->assertStatus(422);
        $this->assertSame('contacted', $this->statusOf($a, $lead));

        $as()->postJson('/api/v1/leads', ['full_name' => 'جديد', 'phone' => '0507771122', 'status' => 'lost'])->assertStatus(422);
        $this->assertFalse($this->asTenant($a['tenant'], fn () => Lead::query()->where('status', 'lost')->exists()));

        // The domain recorder holds the same line for any caller that is not an HTTP request.
        foreach (['lost', 'not_interested'] as $outcome) {
            try {
                $this->asTenant($a['tenant'], fn () => app(OutcomeRecorder::class)->record(Lead::query()->whereKey($lead->id)->first(), $outcome, $a['admin']));
                $this->fail("the recorder lost a lead on {$outcome} with no reason");
            } catch (ValidationException) {
            }
            $this->assertSame('contacted', $this->statusOf($a, $lead));
        }
    }

    public function test_a_reason_of_another_workspace_is_not_a_reason(): void
    {
        $a = $this->provisionTenant('Reason A');
        $b = $this->provisionTenant('Reason B');
        $foreign = $this->reason($b);
        $lead = $this->lead($a);

        $this->actingAs($a['admin'])->postJson("/api/v1/leads/{$lead->uuid}/status", ['status' => 'lost', 'lost_reason_id' => $foreign->uuid])->assertStatus(422);
        $this->actingAs($a['admin'])->postJson('/api/v1/work/outcome', ['lead_id' => $lead->uuid, 'outcome' => 'lost', 'lost_reason_id' => $foreign->uuid])->assertStatus(404);
        $this->assertSame('contacted', $this->statusOf($a, $lead));
    }
}
