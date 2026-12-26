<?php

namespace Tests\Feature;

/**
 * The ad, form and ad-comparison sections carry no money figure unless the link's cost section is on, and a workspace's link
 * never carries another workspace's ads.
 */
class AdSectionsMoneyHiddenTest extends AdSectionsFixture
{
    public function test_ad_sections_carry_no_money_when_cost_is_off_and_carry_it_when_cost_is_on(): void
    {
        $a = $this->provisionTenant('Ads Money A');
        $b = $this->provisionTenant('Ads Money B');
        $this->seedAdWork($a, 'a');
        $this->seedAdWork($b, 'b');

        $off = json_encode($this->linkFor($a, ['kpi_volume', 'ads', 'forms', 'ad_comparison'])['payload']);

        foreach (['spend', 'cpl', 'cpql', 'cac', 'roas', 'revenue', 'previous_spend', 'previous_cpl'] as $key) {
            $this->assertStringNotContainsString('"'.$key.'":', $off, "{$key} leaked into ad sections with cost off");
        }

        $payload = $this->linkFor($a, ['kpi_volume', 'kpi_cost', 'ads', 'forms', 'ad_comparison'])['payload'];
        $this->assertNotEmpty($payload['ads']);
        $this->assertSame(1234.0, (float) $payload['ads'][0]['spend']);
        $this->assertArrayHasKey('previous_leads', $payload['ad_comparison'][0]);
        $this->assertNull($payload['ad_comparison'][0]['previous_leads'], 'no leads a period earlier is absent, never zero');

        // Another workspace's ads are in none of it.
        $this->assertStringNotContainsString('إعلان واحد b', json_encode($payload, JSON_UNESCAPED_UNICODE));
        $this->assertCount(2, $payload['ads']);
    }

    public function test_a_chosen_set_of_figures_leaves_the_others_out_of_the_comparison(): void
    {
        $a = $this->provisionTenant('Ads Choose A');
        $this->seedAdWork($a, 'a');
        $layout = [['key' => 'kpi_cost', 'on' => true], ['key' => 'ad_comparison', 'on' => true, 'options' => ['metrics' => ['leads']]]];
        $share = $this->actingAs($a['admin'])->postJson('/api/v1/report-shares', ['name' => 'x', 'template' => 'executive', 'layout' => $layout])->assertCreated()->json('data.share');
        $rows = $this->getJson('/api/v1/shared/reports/'.basename($share['url']))->assertOk()->json('data.ad_comparison');

        $this->assertEqualsCanonicalizing(['name', 'platform', 'leads', 'previous_leads'], array_keys($rows[0]));
    }
}
