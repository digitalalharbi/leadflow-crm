<?php

namespace Tests\Feature;

/** One ad account shared by two projects: a link cut to one project carries only that project's ads, forms and spend. */
class SharedAdAccountProjectIsolationTest extends AdSectionsFixture
{
    public function test_a_link_cut_to_one_project_carries_only_that_projects_ads_forms_and_spend(): void
    {
        $a = $this->provisionTenant('Shared Acct A');
        $b = $this->provisionTenant('Shared Acct B');
        $w = $this->seedAdWork($a, 'a');
        $wb = $this->seedAdWork($b, 'b');

        $payload = $this->linkFor($a, ['kpi_cost', 'ads', 'forms', 'ad_comparison'], ['project_id' => $w['p1']->uuid])['payload'];

        $this->assertSame([$w['ad1']->name], array_column($payload['ads'], 'name'));
        $this->assertSame(5, $payload['ads'][0]['leads']);
        $this->assertSame(1234.0, (float) $payload['ads'][0]['spend']);
        $this->assertSame([$w['f1']->name], array_column($payload['forms'], 'name'));
        $this->assertSame([$w['ad1']->name], array_column($payload['ad_comparison'], 'name'));
        $this->assertStringNotContainsString($w['ad2']->name, json_encode($payload, JSON_UNESCAPED_UNICODE));
        $this->assertStringNotContainsString($wb['ad1']->name, json_encode($payload, JSON_UNESCAPED_UNICODE));

        // Another workspace's project, named by A's admin, is not found.
        $this->actingAs($a['admin'])->postJson('/api/v1/report-shares', ['name' => 'x', 'template' => 'executive', 'project_id' => $wb['p1']->uuid])->assertNotFound();
    }
}
