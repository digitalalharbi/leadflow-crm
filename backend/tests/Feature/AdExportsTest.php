<?php

namespace Tests\Feature;

use App\Models\Ad;
use App\Models\Campaign;
use App\Models\Creative;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The ads and discovery files: one line per row the screen shows, formulas neutralised, an absent figure empty (never zero), another workspace not in them. */
class AdExportsTest extends TestCase
{
    use RefreshDatabase;

    private function ads(array $t, array $names): void
    {
        $this->asTenant($t['tenant'], function () use ($t, $names) {
            $c = Campaign::create(['platform' => 'meta', 'external_id' => 'C1', 'name' => 'ح', 'origin' => Campaign::ORIGIN_SYNC, 'status' => 'active']);
            $cr = Creative::create(['platform' => 'meta', 'external_id' => 'CR1', 'name' => 'م', 'format' => 'image']);
            foreach ($names as $i => $n) {
                $ad = Ad::create(['campaign_id' => $c->id, 'creative_id' => $cr->id, 'external_id' => 'A'.$i, 'name' => $n, 'status' => 'active']);
                Lead::create(['full_name' => 'ع', 'phone_normalized' => '+9665069'.self::uniqueDigits(5), 'status' => 'new', 'platform' => 'meta', 'campaign_id' => 'C1', 'ad_id' => 'A'.$i, 'campaign_ref_id' => $c->id, 'ad_ref_id' => $ad->id, 'assigned_to' => $t['admin']->id]);
            }
        });
    }

    /** @return list<list<string|null>> */
    private function csv(string $body): array
    {
        return array_map('str_getcsv', array_values(array_filter(preg_split('/\r?\n/', ltrim($body, "\xEF\xBB\xBF")))));
    }

    public function test_the_ads_file_has_a_line_per_listed_ad_neutralises_formulas_and_ignores_another_workspace(): void
    {
        $a = $this->provisionTenant('Exp A');
        $b = $this->provisionTenant('Exp B');
        $this->ads($a, ['=cmd|calc!A1', 'إعلان عادي']);
        $this->ads($b, ['إعلان ب١', 'إعلان ب٢', 'إعلان ب٣']);

        $this->actingAs($a['admin']);
        $listed = $this->getJson('/api/v1/creatives')->assertOk()->json('data.creatives');
        $res = $this->get('/api/v1/creatives/export')->assertOk();
        $rows = $this->csv($res->streamedContent());

        $this->assertCount(count($listed), array_slice($rows, 1)); // one line per ad on the screen
        $this->assertCount(2, array_slice($rows, 1));
        $text = implode("\n", array_map(fn ($r) => implode(',', $r), $rows));
        $this->assertStringNotContainsString('ب١', $text);
        $this->assertStringContainsString("'=cmd|calc!A1", $text); // the formula is neutralised
        $this->assertSame('', $rows[1][6]); // no spend rows: empty, not 0
    }

    public function test_the_discovery_file_matches_the_screens_lists_and_ignores_another_workspace(): void
    {
        $a = $this->provisionTenant('Exp C');
        $b = $this->provisionTenant('Exp D');
        $this->ads($a, ['x1', 'x2']); // two ads share one content
        $this->ads($b, ['y1', 'y2', 'y3']);

        $this->actingAs($a['admin']);
        $d = $this->getJson('/api/v1/ad-discovery')->assertOk()->json('data');
        $rows = array_slice($this->csv($this->get('/api/v1/ad-discovery/export')->assertOk()->streamedContent()), 1);

        $this->assertCount(count($d['unqualified_sources']) + count($d['content']) + 3, $rows);
        $content = collect($rows)->where(0, 'content')->values();
        $this->assertCount(1, $content);
        $this->assertSame('2', $content[0][2]); // its leads: A's two, never B's three
        $origin = collect($rows)->where(0, 'origin')->mapWithKeys(fn ($r) => [$r[1] => (int) $r[2]]);
        $this->assertSame($d['origin_split']['attributed']['count'] + $d['origin_split']['direct']['count'] + $d['origin_split']['unknown']['count'], $origin->sum());
    }

    public function test_a_rep_cannot_download_either_file(): void
    {
        $t = $this->provisionTenant('Exp E');
        $rep = $this->makeUser($t['tenant']);
        $this->actingAs($rep)->get('/api/v1/creatives/export')->assertForbidden();
        $this->actingAs($rep)->get('/api/v1/ad-discovery/export')->assertForbidden();
    }
}
