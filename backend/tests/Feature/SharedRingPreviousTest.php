<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Campaign;
use App\Models\Lead;
use App\Models\MetricSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The ranked boards of a shared report (platforms, campaigns, team) carry each row's counts a period earlier only while the
 * report compares: with comparison off no earlier figure is in the response, a hidden metric is hidden in its earlier value
 * too, a row that did not exist then is null (never zero), and another workspace's leads are in none of it.
 */
class SharedRingPreviousTest extends TestCase
{
    use RefreshDatabase;

    private function seedLeads(array $t, int $count, int $daysAgo, string $platform, ?string $campaign = null, ?int $owner = null): void
    {
        $this->asTenant($t['tenant'], function () use ($count, $daysAgo, $platform, $campaign, $owner) {
            foreach (range(1, $count) as $i) {
                $lead = Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+9665570'.self::uniqueDigits(5), 'status' => 'new', 'platform' => $platform, 'campaign_name' => $campaign]);
                DB::table('leads')->where('id', $lead->id)->update(['created_at' => now()->subDays($daysAgo), 'assigned_to' => $owner]);
            }
        });
    }

    private function report(array $t, bool $compare, array $options = [], array $sections = ['platforms', 'campaigns', 'team', 'sources']): array
    {
        $layout = array_map(fn (string $k) => ['key' => $k, 'on' => true] + ($options && in_array($k, ['platforms', 'campaigns', 'team', 'sources'], true) ? ['options' => $options] : []), $sections);
        $share = $this->actingAs($t['admin'])->postJson('/api/v1/report-shares', ['name' => 'حلقة', 'template' => 'executive', 'layout' => $layout, 'days' => 7, 'compare' => $compare])->assertCreated()->json('data.share');

        return $this->getJson('/api/v1/shared/reports/'.basename($share['url']))->assertOk()->json('data');
    }

    private function world(): array
    {
        $a = $this->provisionTenant('Ring Prev A');
        $b = $this->provisionTenant('Ring Prev B');
        $rep = $this->makeUser($a['tenant'], Role::Sales);
        $this->seedLeads($a, 3, 2, 'meta', 'حملة س', $rep->id);
        $this->seedLeads($a, 2, 2, 'tiktok', 'حملة ص');
        $this->seedLeads($a, 1, 10, 'meta', 'حملة س', $rep->id);
        $this->seedLeads($b, 9, 10, 'meta', 'حملة س');
        $this->seedLeads($b, 9, 10, 'tiktok', 'حملة ص');

        return [$a, $b];
    }

    public function test_each_row_carries_its_earlier_counts_and_a_row_that_was_not_there_is_null(): void
    {
        [$a] = $this->world();
        $data = $this->report($a, true);

        $platforms = collect($data['platforms']);
        $this->assertSame(1, $platforms->firstWhere('key', 'meta')['previous']['leads'], "another workspace's 9 are not added");
        $this->assertNull($platforms->firstWhere('key', 'tiktok')['previous']['leads'], 'nothing came from it a period earlier: absent, not zero');

        $campaigns = collect($data['campaigns']);
        $this->assertSame(1, $campaigns->firstWhere('name', 'حملة س')['previous']['leads']);
        $this->assertNull($campaigns->firstWhere('name', 'حملة ص')['previous']['leads']);

        $this->assertSame(1, collect($data['team'])->first()['previous']['leads']);
    }

    public function test_with_comparison_off_the_response_holds_no_earlier_figure(): void
    {
        [$a] = $this->world();
        $data = $this->report($a, false);

        foreach (['platforms', 'campaigns', 'team'] as $section) {
            foreach ($data[$section] as $row) {
                $this->assertArrayNotHasKey('previous', $row);
            }
        }
        $this->assertStringNotContainsString('"previous"', json_encode([$data['platforms'], $data['campaigns'], $data['team']]));
    }

    public function test_a_metric_the_report_hides_is_hidden_in_its_earlier_value_too(): void
    {
        [$a] = $this->world();
        $data = $this->report($a, true, ['metrics' => ['leads']]);

        foreach ($data['platforms'] as $row) {
            $this->assertSame(['leads'], array_keys($row['previous']));
            $this->assertArrayNotHasKey('won', $row);
        }
    }

    public function test_an_earlier_period_with_no_leads_is_null_everywhere(): void
    {
        $a = $this->provisionTenant('Ring Prev Empty');
        $this->seedLeads($a, 2, 2, 'meta', 'حملة');

        foreach ($this->report($a, true)['platforms'] as $row) {
            $this->assertNull($row['previous']['leads']);
        }
    }

    public function test_the_sources_board_follows_the_same_rules(): void
    {
        [$a] = $this->world();
        $on = collect($this->report($a, true)['sources']);
        $this->assertSame(1, $on->firstWhere('platform', 'meta')['previous']['leads']);
        $this->assertNull($on->firstWhere('platform', 'tiktok')['previous']['leads']);

        foreach ($this->report($a, false)['sources'] as $row) {
            $this->assertArrayNotHasKey('previous', $row);
        }
    }

    public function test_money_is_compared_only_when_the_report_may_show_it(): void
    {
        [$a, $b] = $this->world();
        foreach ([[$a, 5_000, 2_000], [$b, 90_000, 90_000]] as [$t, $now, $before]) {
            $this->asTenant($t['tenant'], function () use ($now, $before) {
                $c = Campaign::create(['platform' => 'meta', 'name' => 'حملة س', 'origin' => 'manual', 'status' => 'active', 'currency' => 'SAR']);
                MetricSnapshot::create(['platform' => 'meta', 'level' => 'campaign', 'campaign_id' => $c->id, 'date' => now()->subDays(2)->toDateString(), 'spend_minor' => $now, 'currency' => 'SAR']);
                MetricSnapshot::create(['platform' => 'meta', 'level' => 'campaign', 'campaign_id' => $c->id, 'date' => now()->subDays(10)->toDateString(), 'spend_minor' => $before, 'currency' => 'SAR']);
            });
        }

        $without = collect($this->report($a, true, [], ['platforms'])['platforms']);
        foreach ($without as $row) {
            $this->assertArrayNotHasKey('spend', $row);
            $this->assertArrayNotHasKey('spend', $row['previous'], 'cost hidden now means cost hidden before');
        }

        $with = collect($this->report($a, true, [], ['kpi_cost', 'platforms'])['platforms'])->firstWhere('key', 'meta');
        $this->assertSame(50.0, (float) $with['spend']);
        $this->assertSame(20.0, (float) $with['previous']['spend'], "the other workspace's 900 is not in it");
    }

    public function test_two_campaigns_with_one_name_and_two_people_with_one_name_are_not_merged(): void
    {
        $a = $this->provisionTenant('Ring Prev Twins');
        $first = $this->makeUser($a['tenant'], Role::Sales, ['name' => 'اسم مكرر']);
        $second = $this->makeUser($a['tenant'], Role::Sales, ['name' => 'اسم مكرر']);

        $campaigns = $this->asTenant($a['tenant'], fn () => [
            Campaign::create(['platform' => 'meta', 'external_id' => 'twin-1', 'name' => 'حملة واحدة', 'origin' => 'sync', 'status' => 'active', 'currency' => 'SAR']),
            Campaign::create(['platform' => 'meta', 'external_id' => 'twin-2', 'name' => 'حملة واحدة', 'origin' => 'sync', 'status' => 'active', 'currency' => 'SAR']),
        ]);

        // [days ago, campaign, owner, how many]
        foreach ([[2, 0, $first, 3], [10, 0, $first, 1], [2, 1, $second, 1], [10, 1, $second, 4]] as [$ago, $c, $owner, $n]) {
            $this->asTenant($a['tenant'], function () use ($ago, $c, $owner, $n, $campaigns) {
                foreach (range(1, $n) as $i) {
                    $lead = Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+9665580'.self::uniqueDigits(5), 'status' => 'new', 'platform' => 'meta']);
                    DB::table('leads')->where('id', $lead->id)->update(['created_at' => now()->subDays($ago), 'campaign_ref_id' => $campaigns[$c]->id, 'assigned_to' => $owner->id]);
                }
            });
        }

        $data = $this->report($a, true);

        foreach (['campaigns', 'team'] as $section) {
            $rows = collect($data[$section])->where('leads', '>', 0)->values();
            $this->assertCount(2, $rows, "{$section}: two rows, not one merged row");
            $this->assertSame(1, $rows->firstWhere('leads', 3)['previous']['leads'], "{$section}: the row of 3 keeps its own earlier 1");
            $this->assertSame(4, $rows->firstWhere('leads', 1)['previous']['leads'], "{$section}: the row of 1 keeps its own earlier 4");
        }

        $this->assertStringNotContainsString('__ref', json_encode($data), 'the matching key never leaves the server');
        $this->assertStringNotContainsString('__ref', json_encode($this->report($a, false)));
    }
}
