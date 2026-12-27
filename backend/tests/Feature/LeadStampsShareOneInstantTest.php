<?php

namespace Tests\Feature;

use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * A new lead's stamps (arrival, stage entered, first contact, qualification, first reply) come from one instant. Reading the clock once
 * per stamp let a qualification land a second before the arrival when the reads straddled a second boundary, which is how
 * «a lead qualified at 22:45:24 arrived at 22:45:25» failed a CI run.
 */
class LeadStampsShareOneInstantTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Lead::flushEventListeners();
        parent::tearDown();
    }

    public function test_a_lead_never_qualifies_before_it_arrived_even_when_the_clock_ticks_during_the_save(): void
    {
        $t = $this->provisionTenant('One Instant');
        Carbon::setTestNow('2026-12-26 22:45:24.900000');
        // The second boundary falls between the stamps and the insert.
        Lead::creating(fn () => Carbon::setTestNow(now()->addMilliseconds(200)));

        $lead = $this->asTenant($t['tenant'], fn () => Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+966500012345', 'status' => 'qualified']));
        $lead->refresh();

        $this->assertNotNull($lead->qualified_at);
        $this->assertTrue($lead->qualified_at->greaterThanOrEqualTo($lead->created_at), "qualified at {$lead->qualified_at} arrived at {$lead->created_at}");
        $this->assertTrue($lead->stage_entered_at->equalTo($lead->created_at));
    }
}
