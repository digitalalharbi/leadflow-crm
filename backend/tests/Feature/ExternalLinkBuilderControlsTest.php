<?php

namespace Tests\Feature;

use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * What the maker of an external link chooses is applied on the server: a section switched off, or a figure left out of a component,
 * is absent from the public JSON and from the download; a figure that is not the component's own is refused (422) even by a direct
 * request; and another workspace's link and data are untouched.
 */
class ExternalLinkBuilderControlsTest extends TestCase
{
    use RefreshDatabase;

    private function leads(array $t): void
    {
        $this->asTenant($t['tenant'], function () {
            foreach (range(1, 6) as $i) {
                $lead = Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+96650088000'.$i, 'status' => 'new', 'platform' => 'meta']);
                DB::table('leads')->where('id', $lead->id)->update(['created_at' => now()->subDay()]);
            }
        });
    }

    private function create(array $t, array $layout): TestResponse
    {
        return $this->actingAs($t['admin'])->postJson('/api/v1/report-shares', ['name' => 'خارجي', 'template' => 'executive', 'layout' => $layout, 'days' => 7, 'allow_download' => true]);
    }

    public function test_a_hidden_section_and_a_hidden_figure_are_absent_from_the_json_and_the_download(): void
    {
        $a = $this->provisionTenant('Builder A');
        $b = $this->provisionTenant('Builder B');
        $this->leads($a);
        $this->leads($b);

        $layout = [
            ['key' => 'kpi_volume', 'on' => true, 'options' => ['metrics' => ['leads', 'won']]],
            ['key' => 'kpi_cost', 'on' => false],
            ['key' => 'kpi_revenue', 'on' => false],
        ];
        $share = $this->create($a, $layout)->assertCreated()->json('data.share');
        $token = basename($share['url']);

        $json = $this->getJson("/api/v1/shared/reports/{$token}")->assertOk()->json('data');
        $text = json_encode($json);

        $this->assertArrayNotHasKey('spend', $json['kpi_cost'] ?? [], 'a section switched off sends no figures');
        $this->assertArrayNotHasKey('revenue', $json['kpi_revenue'] ?? []);
        $this->assertStringNotContainsString('"interested":', json_encode($json['kpi_volume'] ?? []), 'a figure left out is not sent');
        $this->assertStringNotContainsString('"roas"', $text);

        $csv = $this->get("/api/v1/shared/reports/{$token}/export?format=csv")->assertOk()->streamedContent();
        $this->assertStringNotContainsStringIgnoringCase('roas', $csv);
        $this->assertStringNotContainsStringIgnoringCase('revenue', $csv);
    }

    public function test_a_figure_that_is_not_the_components_own_is_refused_even_by_a_direct_request(): void
    {
        $a = $this->provisionTenant('Builder C');
        $b = $this->provisionTenant('Builder D');

        $this->create($a, [['key' => 'kpi_volume', 'on' => true, 'options' => ['metrics' => ['leads', 'spend']]]])->assertStatus(422)->assertJsonValidationErrors(['layout.0.options.metrics']);
        $this->create($b, [['key' => 'kpi_volume', 'on' => true, 'options' => ['metrics' => ['leads']]]])->assertCreated();

        $share = $this->create($a, [['key' => 'kpi_volume', 'on' => true]])->assertCreated()->json('data.share');
        $this->actingAs($a['admin'])->patchJson('/api/v1/report-shares/'.$share['id'], ['layout' => [['key' => 'kpi_volume', 'on' => true, 'options' => ['metrics' => ['cac']]]]])->assertStatus(422);
    }
}
