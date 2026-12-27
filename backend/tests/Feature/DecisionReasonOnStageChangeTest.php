<?php

namespace Tests\Feature;

use App\Events\LeadAssigned;
use App\Events\LeadCreated;
use App\Events\LeadSignal;
use App\Events\LeadStageChanged;
use App\Events\LeadWon;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * "Why" on a stage change: kept on the change itself, read back on the journey, absent when nobody wrote one. A rep reads it
 * for their own customers only, and nothing crosses a workspace. Fixed dates: no clock arithmetic.
 */
class DecisionReasonOnStageChangeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Listeners are not under test, and a queued listener's event cannot be rebuilt on PHP 8.3 (CI runs 8.4).
        Event::fake([LeadCreated::class, LeadSignal::class, LeadAssigned::class, LeadStageChanged::class, LeadWon::class]);
    }

    private function lead(array $t, int $owner): Lead
    {
        return $this->asTenant($t['tenant'], function () use ($owner) {
            $lead = Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+9665'.self::uniqueDigits(8), 'assigned_to' => $owner]);
            DB::table('leads')->where('id', $lead->id)->update(['first_contact_at' => '2026-11-20 10:00:00', 'last_contact_at' => '2026-11-20 10:00:00']);

            return $lead->fresh();
        });
    }

    private function reasons(Lead $lead): array
    {
        $entries = $this->getJson("/api/v1/leads/{$lead->uuid}/journey")->assertOk()->json('data.entries');

        return array_values(array_filter(array_map(fn ($e) => ($e['type'] ?? null) === 'status_changed' ? ($e['meta']['to'] ?? '').':'.($e['meta']['decision_reason'] ?? '') : null, $entries)));
    }

    public function test_the_reason_is_kept_with_the_change_and_absent_when_not_given(): void
    {
        $a = $this->provisionTenant('Reason A');
        $lead = $this->lead($a, $a['admin']->id);

        $this->actingAs($a['admin']);
        $this->postJson("/api/v1/leads/{$lead->uuid}/status", ['status' => 'appointment', 'decision_reason' => 'طلب زيارة الموقع يوم الخميس'])->assertOk();
        $this->postJson("/api/v1/leads/{$lead->uuid}/status", ['status' => 'negotiation'])->assertOk();
        $this->postJson("/api/v1/leads/{$lead->uuid}/status", ['status' => 'won', 'decision_reason' => str_repeat('س', 600)])->assertUnprocessable();
        $this->postJson("/api/v1/leads/{$lead->uuid}/status", ['status' => 'won', 'decision_reason' => 'وقّع العقد'])->assertOk();

        $this->assertEqualsCanonicalizing(['appointment:طلب زيارة الموقع يوم الخميس', 'negotiation:', 'won:وقّع العقد'], $this->reasons($lead));
    }

    public function test_a_rep_reads_the_reason_of_their_own_customers_only_and_another_workspace_never(): void
    {
        $a = $this->provisionTenant('Reason B');
        $b = $this->provisionTenant('Reason C');
        $rep = $this->makeUser($a['tenant']);
        $mine = $this->lead($a, $rep->id);
        $theirs = $this->lead($a, $a['admin']->id);
        $foreign = $this->lead($b, $b['admin']->id);

        foreach ([[$a['admin'], $mine], [$a['admin'], $theirs], [$b['admin'], $foreign]] as [$who, $lead]) {
            $this->actingAs($who)->postJson("/api/v1/leads/{$lead->uuid}/status", ['status' => 'appointment', 'decision_reason' => 'سبب '.$lead->id])->assertOk();
        }

        $this->actingAs($rep);
        $this->assertSame(['appointment:سبب '.$mine->id], $this->reasons($mine));
        $this->getJson("/api/v1/leads/{$theirs->uuid}/journey")->assertForbidden()->assertJsonMissing(['decision_reason' => 'سبب '.$theirs->id]);
        $this->getJson("/api/v1/leads/{$foreign->uuid}/journey")->assertNotFound();
    }

    public function test_the_migration_adds_one_nullable_column_and_rolls_back(): void
    {
        $this->assertTrue(\Schema::hasColumn('lead_activities', 'decision_reason'));
        $migration = require base_path('database/migrations/2026_12_31_300000_add_decision_reason_to_lead_activities.php');
        $migration->down();
        $this->assertFalse(\Schema::hasColumn('lead_activities', 'decision_reason'));
        $migration->up();
        $this->assertTrue(\Schema::hasColumn('lead_activities', 'decision_reason'));
    }
}
