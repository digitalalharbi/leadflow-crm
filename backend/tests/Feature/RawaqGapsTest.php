<?php

namespace Tests\Feature;

use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Gaps read off a real workspace that has leads and no synced ad account: campaigns named by the leads themselves, one
 * platform count on home and on tracking, and a setup list that does not ask for a project the workspace never made.
 * Isolation: the second tenant's lead never reaches the first one's rows.
 */
class RawaqGapsTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = $this->provisionTenant('Gaps Co');
    }

    private function lead(array $tenant, array $attributes): Lead
    {
        return $this->asTenant($tenant['tenant'], fn () => Lead::create(array_merge([
            'full_name' => 'عميل '.random_int(100, 999),
            'phone_normalized' => '+9665001'.self::uniqueDigits(5),
            'status' => 'new',
        ], $attributes)));
    }

    public function test_campaigns_are_read_from_the_leads_when_none_is_synced_and_never_from_another_workspace(): void
    {
        $this->lead($this->t, ['platform' => 'snapchat', 'campaign_name' => ' حملة الصيف ']);
        $this->lead($this->t, ['platform' => 'snapchat', 'campaign_name' => 'حملة الصيف']);
        $this->lead($this->t, ['platform' => 'meta', 'campaign_name' => 'حملة الصيف']);
        $this->lead($this->t, ['platform' => 'meta', 'campaign_name' => null]);

        $other = $this->provisionTenant('Elsewhere Co');
        $this->lead($other, ['platform' => 'snapchat', 'campaign_name' => 'حملة غريبة']);

        $data = $this->actingAs($this->t['admin'])->getJson('/api/v1/campaigns')->assertOk()->json('data');

        $this->assertSame([], $data['campaigns']);
        $rows = collect($data['derived']);
        $this->assertSame(['snapchat' => 2, 'meta' => 1], $rows->pluck('leads', 'platform')->all());
        $this->assertNotContains('حملة غريبة', $rows->pluck('name')->all());
    }

    public function test_home_platform_counts_merge_aliases_like_the_tracking_screen(): void
    {
        $this->lead($this->t, ['platform' => 'snapchat']);
        $this->lead($this->t, ['platform' => 'snap']);
        $this->lead($this->t, ['platform' => 'facebook']);
        $this->lead($this->t, ['platform' => 'meta']);

        $counts = collect($this->actingAs($this->t['admin'])->getJson('/api/v1/dashboard')->assertOk()->json('data.charts.by_platform'))
            ->pluck('count', 'key')->all();

        $this->assertSame(2, $counts['snapchat']);
        $this->assertSame(2, $counts['meta']);
        $this->assertArrayNotHasKey('snap', $counts);

        // The number and the list it opens are the same leads.
        foreach ($this->getJson('/api/v1/dashboard')->json('data.charts.by_platform') as $row) {
            $list = $this->getJson('/api/v1/leads?'.http_build_query(['platform' => $row['values']]))->assertOk();
            $this->assertSame($row['count'], $list->json('meta.total'), $row['key']);
        }
    }

    public function test_leads_without_a_project_do_not_block_the_setup_list(): void
    {
        $empty = $this->actingAs($this->t['admin'])->getJson('/api/v1/onboarding/checklist')->assertOk()->json('data');
        $this->assertFalse(collect($empty['steps'])->firstWhere('key', 'projects')['optional'] ?? false);

        $this->lead($this->t, ['platform' => 'snapchat']);
        $withLeads = $this->actingAs($this->t['admin'])->getJson('/api/v1/onboarding/checklist')->assertOk()->json('data');
        $this->assertTrue(collect($withLeads['steps'])->firstWhere('key', 'projects')['optional']);
    }
}
