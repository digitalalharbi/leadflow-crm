<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\PlatformAuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The organizations board in the platform console. A company's own users never reach it (404, as for the rest of the
 * console), and the board's counts are the lengths of the lists they open.
 */
class OrganizationBoardTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->provisionTenant('Alpha Realty');
        $this->b = $this->provisionTenant('Beta Realty');
    }

    private function leads(int $n): void
    {
        foreach (range(1, $n) as $i) {
            Lead::create(['full_name' => 'Sample '.$i, 'phone_normalized' => '+96650000000'.$i]);
        }
    }

    private function asPlatform(): void
    {
        Sanctum::actingAs($this->makePlatformOwner(), ['platform']);
    }

    public function test_a_tenant_user_cannot_reach_the_board_or_see_other_tenants(): void
    {
        foreach ([$this->a['admin'], $this->b['admin']] as $admin) {
            Sanctum::actingAs($admin, ['*']);
            $this->getJson('/api/v1/super-admin/organizations/board')->assertNotFound()->assertJsonMissing(['name' => 'Beta Realty'])->assertJsonMissing(['name' => 'Alpha Realty']);
        }
    }

    public function test_a_platform_token_without_the_platform_ability_is_refused(): void
    {
        Sanctum::actingAs($this->makePlatformOwner(), ['enrol']);
        $this->getJson('/api/v1/super-admin/organizations/board')->assertNotFound();
    }

    public function test_every_company_is_one_card_with_seats_pulse_and_a_health_state(): void
    {
        $this->asTenant($this->a['tenant'], fn () => $this->leads(3));
        $this->asPlatform();

        $json = $this->getJson('/api/v1/super-admin/organizations/board')->assertOk()->json('data');

        $this->assertCount(2, $json['cards']);
        $this->assertSame(2, $json['counts']['all']);
        $alpha = collect($json['cards'])->firstWhere('slug', $this->a['tenant']->slug);
        $this->assertSame(3, $alpha['leads_14d']);
        $this->assertCount(14, $alpha['pulse']);
        $this->assertSame(3, $alpha['pulse'][13]);
        $this->assertSame(1, $alpha['seats']['used']);
        $this->assertContains($alpha['health'], ['healthy', 'quiet', 'attention', 'suspended']);
        $this->assertArrayNotHasKey('webhook_secret', $alpha);
        $this->assertSame(3, $alpha['usage']['leads_per_month']['used']);
        $this->assertArrayHasKey('limit', $alpha['usage']['projects']);
    }

    public function test_counts_are_the_lengths_of_the_lists_they_open(): void
    {
        $this->b['tenant']->forceFill(['is_active' => false])->save();
        $this->asPlatform();

        $json = $this->getJson('/api/v1/super-admin/organizations/board')->assertOk()->json('data');
        $this->assertSame(array_sum($json['counts']['health']), $json['counts']['all']);
        $this->assertSame(array_sum($json['counts']['renewal']), $json['counts']['all']);
        $this->assertSame(1, $json['counts']['health']['suspended']);

        foreach (['suspended', 'healthy', 'quiet', 'attention'] as $health) {
            $list = $this->getJson('/api/v1/super-admin/organizations/board?health='.$health)->json('data');
            $this->assertSame($json['counts']['health'][$health], $list['meta']['total'], $health);
            $this->assertCount($list['meta']['total'], $list['cards']);
        }

        $plan = $json['cards'][0]['plan']['key'];
        $byPlan = $this->getJson('/api/v1/super-admin/organizations/board?plan='.$plan)->json('data');
        $this->assertSame($json['counts']['plans'][$plan], $byPlan['meta']['total']);
    }

    public function test_a_lapsed_trial_needs_attention_and_an_open_period_has_no_day_count(): void
    {
        $this->a['tenant']->forceFill(['subscription_status' => 'trialing', 'trial_ends_at' => now()->subDay()])->save();
        $this->b['tenant']->forceFill(['subscription_status' => 'active', 'subscription_ends_at' => null])->save();
        $this->asPlatform();

        $cards = collect($this->getJson('/api/v1/super-admin/organizations/board')->json('data.cards'));
        $a = $cards->firstWhere('slug', $this->a['tenant']->slug);
        $b = $cards->firstWhere('slug', $this->b['tenant']->slug);

        $this->assertSame('attention', $a['health']);
        $this->assertSame('lapsed', $a['renewal']['state']);
        $this->assertSame('open', $b['renewal']['state']);
        $this->assertNull($b['renewal']['days_left']);
    }

    public function test_suspending_and_resuming_from_a_card_keeps_the_audit_and_deletes_nothing(): void
    {
        $this->asTenant($this->a['tenant'], fn () => $this->leads(2));
        $this->asPlatform();
        $uuid = $this->a['tenant']->uuid;

        $this->patchJson("/api/v1/super-admin/tenants/{$uuid}", ['is_active' => false])->assertOk();
        $this->assertTrue(PlatformAuditLog::where('action', 'tenant.disabled')->exists());
        $this->assertSame(2, $this->asTenant($this->a['tenant'], fn () => Lead::count()));

        $this->patchJson("/api/v1/super-admin/tenants/{$uuid}", ['is_active' => true])->assertOk();
        $this->assertTrue(PlatformAuditLog::where('action', 'tenant.enabled')->exists());
    }
}
