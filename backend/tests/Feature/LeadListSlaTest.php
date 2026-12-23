<?php

namespace Tests\Feature;

use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The first-contact ring on a lead card reads the same rule as the "first contact overdue" list, and one workspace's
 * leads never appear in another's list.
 */
class LeadListSlaTest extends TestCase
{
    use RefreshDatabase;

    private function row(array $t, string $name, array $attributes = []): void
    {
        $this->asTenant($t['tenant'], function () use ($name, $attributes) {
            $lead = Lead::create(['full_name' => $name, 'phone_normalized' => '+9665'.random_int(10000000, 99999999), 'status' => 'new']);
            if ($attributes !== []) {
                Lead::withoutGlobalScopes()->whereKey($lead->id)->update($attributes);
            }
        });
    }

    public function test_a_waiting_lead_carries_its_clock_and_a_contacted_one_does_not(): void
    {
        $t = $this->provisionTenant('Sla Co');
        $this->row($t, 'Late Lead', ['created_at' => now()->subHours(3)]);
        $this->row($t, 'Fresh Lead', ['created_at' => now()->subMinutes(2)]);
        $this->row($t, 'Reached Lead', ['status' => 'contacted', 'first_contact_at' => now()->subHour()]);

        $rows = collect($this->actingAs($t['admin'])->getJson('/api/v1/leads?per_page=50')->assertOk()->json('data'))->keyBy('full_name');

        $this->assertTrue($rows['Late Lead']['sla']['breached']);
        $this->assertGreaterThan(170, $rows['Late Lead']['sla']['elapsed_minutes']);
        $this->assertFalse($rows['Fresh Lead']['sla']['breached']);
        $this->assertNull($rows['Reached Lead']['sla']);
    }

    public function test_another_workspace_never_sees_the_lead_or_its_clock(): void
    {
        $a = $this->provisionTenant('Sla A');
        $b = $this->provisionTenant('Sla B');
        $this->row($a, 'Only In A', ['created_at' => now()->subHours(2)]);

        $names = collect($this->actingAs($b['admin'])->getJson('/api/v1/leads?per_page=50')->assertOk()->json('data'))->pluck('full_name');

        $this->assertNotContains('Only In A', $names->all());
    }

    public function test_the_lead_screen_carries_the_same_clock(): void
    {
        $t = $this->provisionTenant('Sla Detail');
        $this->row($t, 'Waiting', ['created_at' => now()->subHours(1)]);
        $id = $this->asTenant($t['tenant'], fn () => Lead::query()->where('full_name', 'Waiting')->value('uuid'));

        $this->actingAs($t['admin'])->getJson("/api/v1/leads/{$id}")->assertOk()->assertJsonPath('data.lead.sla.breached', true);
    }
}
