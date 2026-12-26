<?php

namespace Tests\Feature;

use App\Domain\Digest\DigestComposer;
use App\Enums\Role;
use App\Models\Campaign;
use App\Models\Lead;
use App\Models\MetricSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Every summary is built inside one workspace. Workspace B holds leads, a campaign and spend with names and numbers
 * that appear nowhere in A; none of the four summaries composed for A's admin may carry any of it, and the figures
 * must equal what A alone would show.
 */
class DigestsTwoWorkspaceIsolationTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-10-23 05:00:00');
        $this->a = $this->provisionTenant('Alpha Co');
        $this->b = $this->provisionTenant('Beta Co');
        $this->makeUser($this->b['tenant'], Role::Sales);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function fill(array $tenant, string $name, string $campaignName, int $leads): void
    {
        $this->asTenant($tenant['tenant'], function () use ($name, $campaignName, $leads) {
            $campaign = Campaign::create(['platform' => 'meta', 'name' => $campaignName, 'origin' => 'manual', 'status' => 'active', 'currency' => 'SAR']);
            MetricSnapshot::create(['platform' => 'meta', 'level' => 'campaign', 'campaign_id' => $campaign->id, 'date' => now()->subDays(2)->toDateString(), 'spend_minor' => 100_000, 'impressions' => 1000, 'clicks' => 100, 'currency' => 'SAR']);
            for ($i = 0; $i < $leads; $i++) {
                $lead = Lead::create(['full_name' => "{$name} {$i}", 'phone_normalized' => '+9665512'.self::uniqueDigits(5), 'status' => 'new']);
                $lead->forceFill(['created_at' => now()->subHours(3), 'campaign_ref_id' => $campaign->id, 'platform' => 'meta'])->saveQuietly();
            }
        });
    }

    private function compose(array $tenant, string $kind): string
    {
        return json_encode($this->asTenant($tenant['tenant'], fn () => app(DigestComposer::class)->compose($kind, $tenant['admin'])), JSON_UNESCAPED_UNICODE);
    }

    public function test_no_summary_for_workspace_a_carries_anything_of_workspace_b(): void
    {
        $this->fill($this->a, 'عميل ألفا', 'حملة ألفا', 2);
        $this->fill($this->b, 'عميل بيتا', 'حملة بيتا', 7);

        foreach (['daily_sales', 'weekly_marketing', 'weekly_executive', 'monthly_executive'] as $kind) {
            $forA = $this->compose($this->a, $kind);
            $this->assertStringNotContainsString('بيتا', $forA, "{$kind} leaked a name from the other workspace");
            $this->assertStringNotContainsString('Beta', $forA, "{$kind} leaked the other workspace's name");
        }
    }

    public function test_the_figures_for_a_do_not_change_when_b_has_more_data(): void
    {
        $this->fill($this->a, 'عميل ألفا', 'حملة ألفا', 2);
        $before = array_map(fn ($kind) => $this->compose($this->a, $kind), ['daily_sales', 'weekly_marketing', 'weekly_executive', 'monthly_executive']);

        $this->fill($this->b, 'عميل بيتا', 'حملة بيتا', 9);
        $after = array_map(fn ($kind) => $this->compose($this->a, $kind), ['daily_sales', 'weekly_marketing', 'weekly_executive', 'monthly_executive']);

        $this->assertSame($before, $after);
    }
}
