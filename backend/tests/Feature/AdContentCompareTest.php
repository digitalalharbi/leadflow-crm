<?php

namespace Tests\Feature;

use App\Models\Ad;
use App\Models\Campaign;
use App\Models\Creative;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Content compared by what is stored (format, call to action, text length): each row equals the list it opens, a group with no leads has a dash rate, another workspace is not in it. */
class AdContentCompareTest extends TestCase
{
    use RefreshDatabase;

    private function plant(array $t, array $creatives): void
    {
        $this->asTenant($t['tenant'], function () use ($t, $creatives) {
            $c = Campaign::create(['platform' => 'meta', 'external_id' => 'C1', 'name' => 'ح', 'origin' => Campaign::ORIGIN_SYNC, 'status' => 'active']);
            foreach ($creatives as $i => [$format, $cta, $text, $statuses]) {
                $cr = Creative::create(['platform' => 'meta', 'external_id' => 'CR'.$i, 'name' => 'م', 'format' => $format, 'call_to_action' => $cta, 'headline' => $text]);
                $ad = Ad::create(['campaign_id' => $c->id, 'creative_id' => $cr->id, 'external_id' => 'A'.$i, 'name' => 'ع'.$i, 'status' => 'active']);
                foreach ($statuses as $st) {
                    Lead::create(['full_name' => 'ع', 'phone_normalized' => '+9665070'.self::uniqueDigits(5), 'status' => $st, 'platform' => 'meta', 'campaign_id' => 'C1', 'ad_id' => 'A'.$i, 'campaign_ref_id' => $c->id, 'ad_ref_id' => $ad->id, 'assigned_to' => $t['admin']->id]);
                }
            }
        });
    }

    public function test_each_row_equals_its_list_a_group_without_leads_is_a_dash_and_another_workspace_is_not_in_it(): void
    {
        $a = $this->provisionTenant('Cmp A');
        $b = $this->provisionTenant('Cmp B');
        $this->plant($a, [
            ['video', 'SIGN_UP', 'قصير', ['new', 'qualified']],
            ['video', 'LEARN_MORE', str_repeat('ط', 100), ['won', 'new', 'new']],
            ['image', 'SIGN_UP', str_repeat('ط', 200), []],      // an ad that brought nobody
            ['carousel', null, null, ['new']],                    // no text and no CTA: not in those comparisons
        ]);
        $this->plant($b, [['video', 'SIGN_UP', 'قصير', ['won', 'won', 'won', 'won']]]);

        $this->actingAs($a['admin']);
        $t = $this->getJson('/api/v1/ad-content-compare?days=30')->assertOk()->json('data.traits');
        $format = collect($t['format'])->keyBy('value');
        $this->assertSame(5, $format['video']['leads']);
        $this->assertSame(2, $format['video']['ads']);
        $this->assertNull($format['image']['qualified_rate']); // nobody came: a dash, not 0%
        $this->assertArrayNotHasKey('none', $format->all());
        $this->assertSame(['SIGN_UP', 'LEARN_MORE'], collect($t['cta'])->pluck('value')->sortByDesc(fn ($v) => $v === 'SIGN_UP')->values()->all());
        $this->assertSame(['short', 'medium', 'long'], collect($t['length'])->pluck('value')->sortBy(fn ($v) => array_search($v, ['short', 'medium', 'long']))->values()->all());

        foreach ($t as $trait => $rows) {
            foreach ($rows as $r) {
                $q = parse_url($r['href'], PHP_URL_QUERY);
                $this->assertSame($r['leads'], (int) $this->getJson('/api/v1/leads?'.$q.'&per_page=100')->assertOk()->json('meta.total'), "{$trait}.{$r['value']} is not its list");
            }
        }
    }

    public function test_a_workspace_without_content_sees_empty_comparisons(): void
    {
        $a = $this->provisionTenant('Cmp C');
        $this->plant($a, [['video', 'SIGN_UP', 'قصير', ['new']]]);
        $c = $this->provisionTenant('Cmp D');
        $this->assertSame(['format' => [], 'cta' => [], 'length' => []], $this->actingAs($c['admin'])->getJson('/api/v1/ad-content-compare')->assertOk()->json('data.traits'));
    }
}
