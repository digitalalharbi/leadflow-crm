<?php

namespace Tests\Feature;

use App\Domain\Agents\Analyst;
use App\Domain\Agents\CampaignAgent;
use App\Models\ActionProposal;
use App\Models\Campaign;
use App\Models\Integration;
use App\Models\MetricSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A campaign that reaches its total budget is found by the product's own count and a pause waits for a person. */
class CampaignAtItsLimitTest extends TestCase
{
    use RefreshDatabase;

    private function campaign(array $t, int $lifetime, int $spentPerDay): Campaign
    {
        return $this->asTenant($t['tenant'], function () use ($lifetime, $spentPerDay) {
            Integration::firstOrCreate(['provider' => 'meta'], ['name' => 'Meta', 'status' => 'connected', 'credentials' => ['access_token' => 't'], 'is_active' => true]);
            $c = Campaign::create(['platform' => 'meta', 'external_id' => 'lim'.self::uniqueDigits(5), 'name' => 'حملة', 'origin' => 'sync', 'status' => 'active', 'daily_budget_minor' => 10000, 'lifetime_budget_minor' => $lifetime]);
            foreach (range(1, 5) as $d) {
                MetricSnapshot::create(['campaign_id' => $c->id, 'platform' => 'meta', 'level' => 'campaign', 'date' => now()->subDays($d)->toDateString(), 'spend_minor' => $spentPerDay, 'impressions' => 1000, 'clicks' => 20]);
            }

            return $c;
        });
    }

    public function test_a_campaign_at_its_limit_gets_a_pause_proposal_that_waits_and_another_workspace_gets_none(): void
    {
        $a = $this->provisionTenant('Limit A');
        $b = $this->provisionTenant('Limit B');
        $at = $this->campaign($a, 50000, 10000);   // 5 x 10000 = 100% of its total
        $this->campaign($b, 500000, 10000);        // 10% of its total

        $found = $this->asTenant($a['tenant'], fn () => collect(app(Analyst::class)->analyze())->filter(fn ($f) => $f->key === 'budget_reached')->values());
        $this->assertCount(1, $found);
        $this->assertSame(100, $found[0]->figures['spent_share_pct']);

        $proposals = $this->asTenant($a['tenant'], fn () => app(CampaignAgent::class)->act($found->all()));
        $this->assertCount(1, $proposals);
        $this->assertSame('pause', $proposals[0]->action);
        $this->assertNotSame('executed', $proposals[0]->status);
        $this->assertSame('active', $at->fresh()->status, 'nothing stops before a person approves');

        $this->assertSame([], $this->asTenant($b['tenant'], fn () => collect(app(Analyst::class)->analyze())->filter(fn ($f) => $f->key === 'budget_reached')->all()));
        $this->assertSame(0, $this->asTenant($b['tenant'], fn () => ActionProposal::query()->count()));
    }
}
