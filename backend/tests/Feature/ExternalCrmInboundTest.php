<?php

namespace Tests\Feature;

use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * An external CRM that posts customers through the API-key path (docs/redesign/M3_EXTERNAL_CRM_INBOUND.md):
 * the same person written five ways is one lead, a name alone never merges two people, a re-delivery of the same
 * record adds nothing, and a second workspace's lead is never touched by the first one's key.
 */
class ExternalCrmInboundTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->provisionTenant('Alpha CRM');
        $this->b = $this->provisionTenant('Beta CRM');
    }

    private function key(array $tenant): string
    {
        return $this->actingAs($tenant['admin'])->postJson('/api/v1/api-keys', ['name' => 'CRM', 'scopes' => ['leads:write']])->assertCreated()->json('data.plain');
    }

    private function crm(string $key, array $body)
    {
        app('auth')->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.$key)->postJson('/api/v1/public/leads', $body + ['source' => 'external_crm']);
    }

    private function leadsOf(array $tenant): int
    {
        return $this->asTenant($tenant['tenant'], fn () => Lead::count());
    }

    public function test_the_same_phone_written_five_ways_is_one_lead(): void
    {
        $key = $this->key($this->a);

        foreach (['0512345678', '512345678', '966512345678', '+966 51 234 5678', '٠٥١٢٣٤٥٦٧٨'] as $i => $phone) {
            $this->crm($key, ['full_name' => 'Customer '.$i, 'phone' => $phone, 'external_id' => 'crm-'.$i]);
        }

        $this->assertSame(1, $this->leadsOf($this->a));
    }

    public function test_a_redelivery_of_the_same_record_adds_nothing(): void
    {
        $key = $this->key($this->a);

        $this->crm($key, ['full_name' => 'Sara', 'phone' => '0551234567', 'external_id' => 'rec-9'])->assertCreated();
        $this->crm($key, ['full_name' => 'Sara', 'phone' => '0551234567', 'external_id' => 'rec-9'])->assertOk()->assertJsonPath('data.duplicate', true);

        $this->assertSame(1, $this->leadsOf($this->a));
    }

    public function test_the_same_name_with_different_phones_is_two_people(): void
    {
        $key = $this->key($this->a);

        $this->crm($key, ['full_name' => 'Mohammed Ali', 'phone' => '0551111111', 'external_id' => 'n-1'])->assertCreated();
        $this->crm($key, ['full_name' => 'Mohammed Ali', 'phone' => '0552222222', 'external_id' => 'n-2'])->assertCreated();

        $this->assertSame(2, $this->leadsOf($this->a));
    }

    /** Two workspaces posting the same customer each keep their own lead; one key never reaches the other's. */
    public function test_one_workspaces_key_never_touches_another_workspaces_lead(): void
    {
        $keyA = $this->key($this->a);
        $keyB = $this->key($this->b);

        $this->crm($keyA, ['full_name' => 'Sara', 'phone' => '0551234567', 'external_id' => 'same'])->assertCreated();
        $this->crm($keyB, ['full_name' => 'Sara', 'phone' => '0551234567', 'external_id' => 'same'])->assertCreated()->assertJsonPath('data.duplicate', false);

        $this->assertSame(1, $this->leadsOf($this->a));
        $this->assertSame(1, $this->leadsOf($this->b));
    }
}
