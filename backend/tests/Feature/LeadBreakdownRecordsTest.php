<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Ad;
use App\Models\AdSet;
use App\Models\Campaign;
use App\Models\Lead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Owner, ad and contact method as breakdown dimensions, from columns leads already carry. Each row's count is the length of
 * the list its link opens, another workspace's people and ads are in none of it, and a reader outside the workspace is
 * given neither a person's nor an ad's name.
 */
class LeadBreakdownRecordsTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{ad:Ad,rep:User} */
    private function seedRecords(array $t, string $tag, int $withAd, int $withRep, int $plain, string $channel): array
    {
        return $this->asTenant($t['tenant'], function () use ($t, $tag, $withAd, $withRep, $plain, $channel) {
            $campaign = Campaign::create(['platform' => 'meta', 'external_id' => "c-{$tag}", 'name' => "حملة {$tag}", 'origin' => 'sync', 'status' => 'active', 'currency' => 'SAR']);
            $set = AdSet::create(['campaign_id' => $campaign->id, 'external_id' => "s-{$tag}", 'name' => 'م']);
            $ad = Ad::create(['campaign_id' => $campaign->id, 'ad_set_id' => $set->id, 'external_id' => "a-{$tag}", 'name' => "إعلان {$tag}", 'status' => 'active']);
            $rep = $this->makeUser($t['tenant'], Role::Sales);

            foreach (range(1, $withAd + $withRep + $plain) as $i) {
                $lead = Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+9665560'.self::uniqueDigits(5), 'status' => 'new', 'platform' => 'meta']);
                DB::table('leads')->where('id', $lead->id)->update([
                    'created_at' => now()->subDay(), 'preferred_channel' => $channel,
                    'ad_ref_id' => $i <= $withAd ? $ad->id : null,
                    'assigned_to' => $i > $withAd && $i <= $withAd + $withRep ? $rep->id : null,
                ]);
            }

            return ['ad' => $ad, 'rep' => $rep];
        });
    }

    public function test_every_row_count_is_the_length_of_its_list_and_another_workspace_is_not_in_it(): void
    {
        $a = $this->provisionTenant('Records A');
        $b = $this->provisionTenant('Records B');
        $mine = $this->seedRecords($a, 'a', 3, 2, 1, 'whatsapp');
        $this->seedRecords($b, 'b', 5, 4, 2, 'phone');

        foreach (['owner', 'ad', 'preferred_channel'] as $dimension) {
            $data = $this->actingAs($a['admin'])->getJson('/api/v1/analytics/breakdown?dimension='.$dimension.'&date_from='.now()->subDays(7)->toDateString())->assertOk()->json('data');
            $this->assertSame(6, $data['total'], "{$dimension}: the workspace's own 6 leads, not B's 11");

            foreach ($data['rows'] as $row) {
                if ($row['href'] === null) {
                    $this->assertNull($row['value']);

                    continue;
                }

                $list = $this->actingAs($a['admin'])->getJson('/api/v1'.$row['href'].'&per_page=100')->assertOk()->json('meta.total');
                $this->assertSame($row['count'], $list, "{$dimension} = {$row['value']}");
            }
        }

        $ads = collect($this->actingAs($a['admin'])->getJson('/api/v1/analytics/breakdown?dimension=ad')->json('data.rows'));
        $this->assertSame(3, $ads->firstWhere('value', $mine['ad']->uuid)['count']);
        $this->assertSame($mine['ad']->name, $ads->firstWhere('value', $mine['ad']->uuid)['label']);
        $this->assertNull($ads->firstWhere('value', null)['label']);

        $owners = collect($this->actingAs($a['admin'])->getJson('/api/v1/analytics/breakdown?dimension=owner')->json('data.rows'));
        $this->assertSame(2, $owners->firstWhere('value', $mine['rep']->uuid)['count']);
        $this->assertSame(4, $owners->firstWhere('value', null)['count'], 'unassigned leads are one row with no link');
    }

    public function test_a_person_or_an_ad_is_never_in_a_shared_report(): void
    {
        $a = $this->provisionTenant('Records C');
        $this->seedRecords($a, 'c', 2, 2, 0, 'whatsapp');

        foreach (['owner', 'ad'] as $dimension) {
            $this->actingAs($a['admin'])->postJson('/api/v1/report-shares', ['name' => 'x', 'template' => 'executive', 'layout' => [['key' => 'breakdown', 'on' => true]], 'days' => 7, 'filters' => ['dimension' => $dimension]])->assertStatus(422);
        }
    }
}
