<?php

namespace Tests\Feature;

use App\Models\Ad;
use App\Models\AdSet;
use App\Models\Campaign;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The two ad figures that are leads of ours (`leads`, `qualified`) open the list they counted, at every level of the hierarchy: the
 * number is the length of the list. The platform's own figures have no list and carry none. Another workspace is in neither.
 */
class AdFigureLinksOpenTheirListsTest extends TestCase
{
    use RefreshDatabase;

    private function build(array $t, int $leads, int $qualified): array
    {
        return $this->asTenant($t['tenant'], function () use ($leads, $qualified) {
            $c = Campaign::create(['platform' => 'meta', 'external_id' => 'c1', 'name' => 'حملة', 'origin' => Campaign::ORIGIN_SYNC, 'status' => 'active']);
            $s = AdSet::create(['campaign_id' => $c->id, 'external_id' => 's1', 'name' => 'مجموعة']);
            $a = Ad::create(['campaign_id' => $c->id, 'ad_set_id' => $s->id, 'external_id' => 'a1', 'name' => 'إعلان']);

            foreach (range(1, $leads) as $i) {
                Lead::create([
                    'full_name' => 'ع', 'phone_normalized' => '+9665072'.self::uniqueDigits(5), 'platform' => 'meta', 'campaign_id' => 'c1',
                    'campaign_ref_id' => $c->id, 'ad_set_ref_id' => $s->id, 'ad_ref_id' => $a->id, 'status' => $i <= $qualified ? 'qualified' : 'new',
                ]);
            }

            return [$c, $s, $a];
        });
    }

    public function test_each_level_opens_the_list_it_counted_and_the_other_workspace_is_absent(): void
    {
        $a = $this->provisionTenant('Ad Link A');
        $b = $this->provisionTenant('Ad Link B');
        $this->build($a, 5, 3);
        $this->build($b, 9, 9);
        $from = now()->subDays(2)->toDateString();
        $to = now()->toDateString();

        foreach (['campaign', 'ad_set', 'ad'] as $level) {
            $row = collect($this->actingAs($a['admin'])->getJson("/api/v1/ad-kpis?level={$level}&from={$from}&to={$to}")->assertOk()->json('data.rows'))->first();

            foreach (['leads' => 5, 'qualified' => 3] as $figure => $expected) {
                $this->assertSame($expected, $row['kpis'][$figure]['value'], "{$level} {$figure}");
                $url = $row['lists'][$figure];
                $this->assertStringStartsWith('/leads?', $url);
                $total = (int) $this->actingAs($a['admin'])->getJson('/api/v1'.$url.'&per_page=100')->assertOk()->json('meta.total');
                $this->assertSame($expected, $total, "{$level} {$figure} is not its list");
            }

            $this->assertArrayNotHasKey('spend', $row['lists'], 'a platform figure has no list');
            // The same link read by the other workspace counts only its own (nothing: the entity is not theirs).
            $this->assertSame(0, (int) $this->actingAs($b['admin'])->getJson('/api/v1'.$row['lists']['leads'].'&per_page=100')->json('meta.total'));
        }
    }
}
