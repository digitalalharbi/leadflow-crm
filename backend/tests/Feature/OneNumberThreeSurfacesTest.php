<?php

namespace Tests\Feature;

use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * One source, three surfaces: the internal breakdown, the shared (external) report and the leads list a number opens must
 * give the same count for the same slice, on two workspaces' data, and the other workspace is in none of them.
 */
class OneNumberThreeSurfacesTest extends TestCase
{
    use RefreshDatabase;

    private function seedLeads(array $t, string $platform, string $status, int $count): void
    {
        $this->asTenant($t['tenant'], function () use ($platform, $status, $count) {
            foreach (range(1, $count) as $i) {
                $lead = Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+9665560'.self::uniqueDigits(5), 'status' => $status, 'platform' => $platform]);
                DB::table('leads')->where('id', $lead->id)->update(['created_at' => now()->subDay()]);
            }
        });
    }

    public function test_the_same_platform_count_is_the_same_in_the_breakdown_the_shared_report_and_the_list(): void
    {
        $a = $this->provisionTenant('Parity A');
        $b = $this->provisionTenant('Parity B');
        $this->seedLeads($a, 'meta', 'new', 3);
        $this->seedLeads($a, 'meta', 'won', 2);
        $this->seedLeads($a, 'tiktok', 'new', 3);
        $this->seedLeads($b, 'meta', 'won', 9);

        $internal = collect($this->actingAs($a['admin'])->getJson('/api/v1/analytics/breakdown?dimension=platform&date_from='.now()->subDays(7)->toDateString())->assertOk()->json('data.rows'));

        $layout = array_map(fn (string $k) => ['key' => $k, 'on' => true], ['funnel', 'platforms']);
        $share = $this->actingAs($a['admin'])->postJson('/api/v1/report-shares', ['name' => 'تكافؤ', 'template' => 'executive', 'layout' => $layout, 'days' => 7])->assertCreated()->json('data.share');
        $shared = $this->getJson('/api/v1/shared/reports/'.basename($share['url']))->assertOk()->json('data');
        $external = collect($shared['platforms']);

        foreach (['meta' => 5, 'tiktok' => 3] as $platform => $expected) {
            $list = $this->actingAs($a['admin'])->getJson('/api/v1/leads?platform[]='.$platform.'&date_from='.now()->subDays(7)->toDateString().'&per_page=100')->assertOk()->json('meta.total');

            $this->assertSame($expected, $internal->firstWhere('value', $platform)['count'], "{$platform}: internal breakdown");
            $this->assertSame($expected, $external->firstWhere('key', $platform)['leads'], "{$platform}: shared report");
            $this->assertSame($expected, $list, "{$platform}: the leads list");
        }

        $this->assertSame(8, collect($shared['funnel'])->firstWhere('key', 'leads')['count'], "the report's total is this workspace's 8, not B's 9 added");
        $this->assertSame(8, array_sum($internal->pluck('count')->all()));
    }
}
