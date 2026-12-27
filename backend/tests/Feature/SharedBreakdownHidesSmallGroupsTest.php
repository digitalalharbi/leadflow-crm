<?php

namespace Tests\Feature;

use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The breakdown on a client link, built from the owner's own choices: any fixed dimension can be chosen (an unknown one is refused),
 * a group under five leads is never shown outside (it is folded into one unnamed, unlinked row, and a small remainder is withheld),
 * the owner's own preview keeps its lists, and another workspace's leads are in no figure.
 */
class SharedBreakdownHidesSmallGroupsTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private function leads(array $t, string $platform, int $count): void
    {
        $this->asTenant($t['tenant'], function () use ($platform, $count) {
            foreach (range(1, $count) as $i) {
                $this->n++;
                $lead = Lead::create(['full_name' => 'ع '.$this->n, 'phone_normalized' => '+9665'.str_pad((string) (48000000 + $this->n), 8, '0', STR_PAD_LEFT), 'status' => 'new', 'platform' => $platform]);
                DB::table('leads')->where('id', $lead->id)->update(['created_at' => now()->subDay()]);
            }
        });
    }

    private function share(array $t, string $dimension): array
    {
        return $this->actingAs($t['admin'])->postJson('/api/v1/report-shares', ['name' => 'ت', 'template' => 'executive', 'layout' => [['key' => 'breakdown', 'on' => true]], 'days' => 7, 'filters' => ['dimension' => $dimension]])->assertCreated()->json('data.share');
    }

    public function test_a_client_never_sees_a_small_group_and_the_owner_still_gets_each_list(): void
    {
        $a = $this->provisionTenant('Hide Share A');
        $b = $this->provisionTenant('Hide Share B');
        $this->leads($a, 'meta', 12);
        $this->leads($a, 'google', 6);
        $this->leads($a, 'tiktok', 2);
        $this->leads($b, 'tiktok', 40);

        $share = $this->share($a, 'platform');
        $outside = $this->getJson('/api/v1/shared/reports/'.basename($share['url']))->assertOk()->json('data.breakdown');

        $this->assertSame(20, $outside['total'], "only this workspace's 20");
        $rows = collect($outside['rows']);
        $this->assertSame(['meta', '__other'], $rows->pluck('value')->all(), 'tiktok (2) is folded with the smallest shown group (google 6)');
        $this->assertSame(8, $rows->firstWhere('value', '__other')['count']);
        $this->assertNull($rows->firstWhere('value', 'tiktok'));
        $this->assertNull($rows->firstWhere('value', 'google'));
        $this->assertSame([null, null], $rows->pluck('href')->all(), 'no list link outside the workspace');

        $inside = collect($this->actingAs($a['admin'])->getJson('/api/v1/report-shares/'.$share['id'].'/preview')->assertOk()->json('data.breakdown.rows'));
        $this->assertSame(2, $inside->firstWhere('value', 'tiktok')['count'], "the owner's own preview shows every group");

        foreach ($inside as $row) {
            $list = $this->actingAs($a['admin'])->getJson('/api/v1'.$row['href'].'&per_page=100')->assertOk()->json('meta.total');
            $this->assertSame($row['count'], $list, $row['value']);
        }
    }

    public function test_the_owner_can_cut_a_link_by_any_fixed_dimension_and_not_by_an_unknown_one(): void
    {
        $a = $this->provisionTenant('Hide Share C');

        foreach (['status', 'budget', 'bedrooms', 'purchase_purpose'] as $dimension) {
            $this->share($a, $dimension);
        }

        $this->actingAs($a['admin'])->postJson('/api/v1/report-shares', ['name' => 'ت', 'template' => 'executive', 'layout' => [['key' => 'breakdown', 'on' => true]], 'days' => 7, 'filters' => ['dimension' => 'full_name']])->assertUnprocessable();
    }
}
