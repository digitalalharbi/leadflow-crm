<?php

namespace Tests\Feature;

use App\Enums\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A workspace can call the fixed sales stages by its own words, and only it hears them. */
class StageLabelsTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_workspace_names_its_stages_and_branding_carries_them(): void
    {
        $t = $this->provisionTenant('Label Co');

        $this->actingAs($t['admin'])->patchJson('/api/v1/settings', ['stage_labels' => ['qualified' => ' مؤهل مبدئيًا ', 'won' => 'حُجز', 'appointment' => '']])->assertOk();

        $labels = $this->actingAs($t['admin'])->getJson('/api/v1/settings')->assertOk()->json('data.branding.stage_labels');

        // jsonb does not keep key order: compare as a map.
        $this->assertEquals(['qualified' => 'مؤهل مبدئيًا', 'won' => 'حُجز'], $labels);
        $this->assertSame('حُجز', $labels['won']);
        $this->assertArrayNotHasKey('appointment', $labels);
    }

    public function test_an_unknown_stage_is_refused(): void
    {
        $t = $this->provisionTenant('Label Co');

        $this->actingAs($t['admin'])->patchJson('/api/v1/settings', ['stage_labels' => ['hacked' => 'x']])->assertUnprocessable();
    }

    public function test_a_sales_rep_cannot_rename_stages(): void
    {
        $t = $this->provisionTenant('Label Co');

        $this->actingAs($this->makeUser($t['tenant'], Role::Sales))->patchJson('/api/v1/settings', ['stage_labels' => ['won' => 'x']])->assertForbidden();
    }

    public function test_another_workspace_keeps_the_products_own_words(): void
    {
        $a = $this->provisionTenant('Alpha Co');
        $b = $this->provisionTenant('Beta Co');

        $this->actingAs($a['admin'])->patchJson('/api/v1/settings', ['stage_labels' => ['won' => 'حُجز']])->assertOk();

        $this->assertSame([], $this->actingAs($b['admin'])->getJson('/api/v1/settings')->json('data.branding.stage_labels'));
    }
}
