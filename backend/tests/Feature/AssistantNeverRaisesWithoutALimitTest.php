<?php

namespace Tests\Feature;

use App\Domain\Actions\ActionGateway;
use App\Models\ActionProposal;
use App\Models\Campaign;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AssistantNeverRaisesWithoutALimitTest extends TestCase
{
    use RefreshDatabase;

    private function campaign(array $t, ?int $lifetime): Campaign
    {
        return $this->asTenant($t['tenant'], fn () => Campaign::create(['platform' => 'meta', 'external_id' => 'nl'.self::uniqueDigits(5), 'name' => 'حملة', 'origin' => 'sync', 'status' => 'active', 'daily_budget_minor' => 10000, 'lifetime_budget_minor' => $lifetime]));
    }

    private function raise(array $t, Campaign $c, int $to, ?string $agent): ActionProposal
    {
        return $this->asTenant($t['tenant'], fn () => app(ActionGateway::class)->propose([
            'action' => 'update_budget', 'platform' => 'meta', 'campaign_id' => $c->id, 'payload' => ['daily_budget_minor' => $to], 'reason' => 'اختبار',
        ], $agent ? null : $t['admin'], $agent));
    }

    public function test_an_assistants_raise_without_a_total_limit_is_blocked_and_with_one_it_waits(): void
    {
        $a = $this->provisionTenant('Cap A');

        $none = $this->raise($a, $this->campaign($a, null), 11000, 'campaign');
        $this->assertSame('blocked', $none->status);
        $this->assertContains('no_lifetime_cap', $none->policy['blocks']);

        $capped = $this->raise($a, $this->campaign($a, 500000), 11000, 'campaign');
        $this->assertSame('pending', $capped->status);
        $this->assertNotContains('no_lifetime_cap', $capped->policy['blocks']);
    }

    public function test_lowering_a_budget_and_a_persons_own_raise_are_not_blocked_by_it(): void
    {
        $a = $this->provisionTenant('Cap A');
        $c = $this->campaign($a, null);

        $this->assertNotContains('no_lifetime_cap', $this->raise($a, $c, 9000, 'campaign')->policy['blocks']);
        $this->assertNotContains('no_lifetime_cap', $this->raise($a, $c, 11000, null)->policy['blocks']);
    }

    public function test_another_workspaces_limit_does_not_count(): void
    {
        $a = $this->provisionTenant('Cap A');
        $b = $this->provisionTenant('Cap B');
        $this->campaign($b, 500000);

        $this->assertContains('no_lifetime_cap', $this->raise($a, $this->campaign($a, null), 11000, 'campaign')->policy['blocks']);
    }
}
