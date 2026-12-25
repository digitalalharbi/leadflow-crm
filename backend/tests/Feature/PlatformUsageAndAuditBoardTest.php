<?php

namespace Tests\Feature;

use App\Domain\Platform\AiQuota;
use App\Models\PlatformAuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The owner's consumption board and filterable trail. Owner only: a company user is answered 404 on both, and neither
 * ever returns a prompt, an answer or a key. Tenant A's admin cannot read tenant B's usage because they cannot read
 * the route at all.
 */
class PlatformUsageAndAuditBoardTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->makePlatformOwner();
    }

    public function test_a_company_user_gets_404_on_the_usage_board_and_the_trail(): void
    {
        $a = $this->provisionTenant('Alpha Realty');

        $this->actingAs($a['admin'])->getJson('/api/v1/super-admin/usage')->assertNotFound();
        $this->actingAs($a['admin'])->getJson('/api/v1/super-admin/audit')->assertNotFound();
    }

    public function test_usage_lists_each_company_with_its_own_ai_numbers_and_the_ceilings(): void
    {
        $a = $this->provisionTenant('Alpha Realty');
        $b = $this->provisionTenant('Beta Realty');
        $this->openPlatformAi($a['tenant'], 10);
        config(['services.anthropic.monthly_call_cap' => 500]);
        app(AiQuota::class)->record($a['tenant'], 12, 5);
        app(AiQuota::class)->record($a['tenant'], 8, 2);

        $data = $this->actingAs($this->owner)->getJson('/api/v1/super-admin/usage')->assertOk()->json('data');

        $this->assertSame('open', $data['ai']['state']);
        $this->assertSame(500, $data['ai']['monthly_call_cap']);
        $this->assertSame(2, $data['ai']['platform_calls']);

        $rows = collect($data['workspaces'])->keyBy('name');
        $this->assertSame(2, $rows['Alpha Realty']['ai']['used']);
        $this->assertSame(10, $rows['Alpha Realty']['ai']['limit']);
        $this->assertSame(20, $rows['Alpha Realty']['ai']['input_tokens']);
        // Beta is on the same plan, so the same ceiling, with its own count: nothing used, and none of Alpha's.
        $this->assertSame(10, $rows['Beta Realty']['ai']['limit']);
        $this->assertSame(0, $rows['Beta Realty']['ai']['used']);
        $this->assertArrayHasKey('leads_per_month', $rows['Alpha Realty']['meters']);
        $this->assertStringNotContainsString('test-key-not-real', json_encode($data));
    }

    public function test_the_trail_filters_by_kind_period_and_search_and_counts_each_kind(): void
    {
        $a = $this->provisionTenant('Alpha Realty');
        $row = fn (string $action, $tenantId, ?string $when = null) => tap(PlatformAuditLog::create(['actor_id' => $this->owner->id, 'tenant_id' => $tenantId, 'action' => $action, 'changes' => []]), function ($log) use ($when) {
            if ($when) {
                $log->forceFill(['created_at' => $when])->save();
            }
        });
        $row('subscription.activated', $a['tenant']->id);
        $row('subscription.extended', $a['tenant']->id);
        $row('platform.settings.updated', null);
        $row('impersonation.started', $a['tenant']->id, now()->subDays(40)->toDateTimeString());

        $all = $this->actingAs($this->owner)->getJson('/api/v1/super-admin/audit')->assertOk();
        $this->assertSame(4, $all->json('meta.total'));
        $this->assertSame(2, $all->json('meta.facets.subscription'));

        $sub = $this->actingAs($this->owner)->getJson('/api/v1/super-admin/audit?group=subscription')->json();
        $this->assertSame(2, $sub['meta']['total']);

        // A period narrows both the rows and the counts on the chips.
        $week = $this->actingAs($this->owner)->getJson('/api/v1/super-admin/audit?days=7')->json();
        $this->assertSame(3, $week['meta']['total']);
        $this->assertArrayNotHasKey('impersonation', $week['meta']['facets']);

        $found = $this->actingAs($this->owner)->getJson('/api/v1/super-admin/audit?q=Alpha')->json();
        $this->assertSame(3, $found['meta']['total']);

        $this->actingAs($this->owner)->getJson('/api/v1/super-admin/audit?days=5')->assertStatus(422);
    }
}
