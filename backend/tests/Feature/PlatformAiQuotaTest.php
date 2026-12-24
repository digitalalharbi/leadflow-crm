<?php

namespace Tests\Feature;

use App\Domain\Agents\Brain\BrainFactory;
use App\Domain\Platform\AiQuota;
use App\Models\AiUsage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The platform's AI key: closed until the owner opens it, then served to each workspace inside its plan's monthly
 * quota, counted per workspace, and invisible to every workspace except as its own numbers.
 */
class PlatformAiQuotaTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.anthropic.key' => 'sk-platform-SECRET-9999', 'services.anthropic.enabled' => false, 'services.anthropic.plan_quotas' => null, 'services.anthropic.monthly_call_cap' => null]);
        $this->a = $this->provisionTenant('Alpha AI');
        $this->b = $this->provisionTenant('Beta AI');
    }

    private function reason(array $workspace): ?string
    {
        return app(AiQuota::class)->refusal($workspace['tenant']);
    }

    private function brainState(array $workspace): array
    {
        return $this->asTenant($workspace['tenant'], fn () => app(BrainFactory::class)->make()->status());
    }

    public function test_it_is_closed_by_default_even_with_a_key(): void
    {
        $this->assertSame(AiQuota::CLOSED, $this->reason($this->a));
        $this->assertSame(['state' => 'blocked', 'reason' => AiQuota::CLOSED], $this->brainState($this->a));
    }

    public function test_open_but_a_plan_without_a_quota_gets_nothing(): void
    {
        config(['services.anthropic.enabled' => true, 'services.anthropic.plan_quotas' => json_encode(['some-other-plan' => 50])]);

        $this->assertSame(AiQuota::NO_PLAN_QUOTA, $this->reason($this->a));
    }

    public function test_a_plan_with_a_quota_is_served_and_counted_until_it_is_used_up(): void
    {
        $this->openPlatformAi($this->a['tenant'], 2);
        Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => 'ok']], 'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 11, 'output_tokens' => 4]])]);

        $brain = $this->asTenant($this->a['tenant'], fn () => app(BrainFactory::class)->make());
        $this->assertSame('ready', $brain->status()['state']);
        $brain->think('leads', [['type' => 'text', 'text' => 's']], [['role' => 'user', 'content' => [['type' => 'text', 'text' => 'hi']]]], []);
        $brain->think('leads', [['type' => 'text', 'text' => 's']], [['role' => 'user', 'content' => [['type' => 'text', 'text' => 'hi']]]], []);

        $usage = AiUsage::withoutGlobalScopes()->where('tenant_id', $this->a['tenant']->id)->first();
        $this->assertSame(2, $usage->calls);
        $this->assertSame(22, (int) $usage->input_tokens);
        $this->assertSame(AiQuota::PLAN_REACHED, $this->reason($this->a));
        $this->assertSame('blocked', $this->brainState($this->a)['state']);

        $this->expectExceptionMessage('plan_quota_reached');
        $brain->think('leads', [], [], []);
    }

    public function test_the_platforms_own_monthly_ceiling_stops_every_workspace(): void
    {
        $this->openPlatformAi($this->a['tenant'], 100);
        config(['services.anthropic.monthly_call_cap' => 3]);
        $quota = app(AiQuota::class);
        $quota->record($this->b['tenant']);
        $quota->record($this->b['tenant']);
        $quota->record($this->a['tenant']);

        $this->assertSame(AiQuota::PLATFORM_REACHED, $this->reason($this->a));
    }

    public function test_a_key_a_workspace_saved_earlier_keeps_working_without_a_quota(): void
    {
        $this->asTenant($this->a['tenant'], fn () => $this->a['tenant']->settings->forceFill(['ai_api_key' => 'sk-own-key-0000000000000000'])->save());

        $data = $this->actingAs($this->a['admin'])->getJson('/api/v1/agents/ai')->assertOk()->json('data');
        $this->assertSame('ready', $data['status']['state']);
        $this->assertSame('workspace', $data['source']);
        $this->assertNull($data['quota']);
    }

    /** The isolation test of this change. */
    public function test_one_workspaces_use_and_the_platforms_key_are_never_visible_to_another_workspace(): void
    {
        $this->openPlatformAi($this->a['tenant'], 100);
        config(['services.anthropic.plan_quotas' => json_encode([($this->a['tenant']->subscriptionPlan?->key ?? $this->a['tenant']->plan) => 100, ($this->b['tenant']->subscriptionPlan?->key ?? $this->b['tenant']->plan) => 100])]);
        $quota = app(AiQuota::class);
        $quota->record($this->a['tenant']);
        $quota->record($this->a['tenant']);

        $mine = $this->actingAs($this->b['admin'])->getJson('/api/v1/agents/ai')->assertOk()->json('data');
        $this->assertSame(0, $mine['quota']['used'], 'workspace B sees only its own count');
        $this->assertStringNotContainsString('SECRET-9999', json_encode($mine));

        // The scope hides another workspace's counter even with its tenant id in hand.
        $this->assertSame(0, $this->asTenant($this->b['tenant'], fn () => AiUsage::query()->where('tenant_id', $this->a['tenant']->id)->count()));
        $this->assertSame(2, $this->asTenant($this->a['tenant'], fn () => (int) AiUsage::query()->sum('calls')));

        // And a company user gets no part of the console, where the platform's usage and key live.
        $this->actingAs($this->b['admin'])->getJson('/api/v1/super-admin/oauth-apps')->assertNotFound();
    }

    public function test_the_console_shows_the_ai_service_with_counts_only_and_never_the_key(): void
    {
        $owner = $this->makePlatformOwner();
        $this->openPlatformAi($this->a['tenant'], 100);
        app(AiQuota::class)->record($this->a['tenant'], 5, 6);

        $data = $this->actingAs($owner)->getJson('/api/v1/super-admin/oauth-apps')->assertOk()->json('data');
        $ai = collect($data['services'])->firstWhere('service', 'ai');

        $this->assertSame(1, $ai['usage']['calls']);
        $this->assertSame(1, $ai['usage']['workspaces']);
        $this->assertStringNotContainsString('test-key-not-real', json_encode($data));
        $this->assertStringNotContainsString('Alpha AI', json_encode($ai));
    }
}
