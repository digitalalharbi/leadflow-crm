<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\EmailDelivery;
use App\Models\Lead;
use App\Models\Project;
use App\Models\TenantSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * A summary carries the figures the workspace chose from the registry, inside the project it chose, and can be seen before
 * it is saved. Test recipients only; the log provider writes down what it would send.
 */
class DigestCentreKpisTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = $this->provisionTenant('Kpi Co');
        $this->project = $this->asTenant($this->t['tenant'], fn () => Project::create(['name' => 'برج التجربة']));

        $this->asTenant($this->t['tenant'], function () {
            foreach ([1, 2] as $n) {
                Lead::create(['full_name' => "عميل {$n}", 'phone_normalized' => '+96650000000'.$n, 'status' => 'new', 'project_id' => $this->project->id]);
            }
            Lead::create(['full_name' => 'عميل ٣', 'phone_normalized' => '+966500000009', 'status' => 'new']);
        });
    }

    private function stat(array $json, string $label): mixed
    {
        return collect($json['data']['stats'])->firstWhere('label', $label)['value'] ?? 'missing';
    }

    public function test_the_chosen_figures_are_added_and_equal_the_list_they_open(): void
    {
        $this->actingAs($this->t['admin'])->patchJson('/api/v1/digest-centre', ['kpis' => ['unassigned']])->assertOk()->assertJsonPath('data.centre.kpis', ['unassigned']);

        $res = $this->actingAs($this->t['admin'])->postJson('/api/v1/digest-centre/preview', ['kind' => 'daily_sales'])->assertOk()->json();
        $this->assertSame(3, $this->stat($res, 'بلا مسؤول'));

        Artisan::call('leadflow:send-digests', ['--now' => true, '--kind' => 'daily', '--tenant' => $this->t['tenant']->slug]);
        $html = (string) EmailDelivery::withoutGlobalScopes()->where('tenant_id', $this->t['tenant']->id)->where('kind', 'digest.daily_sales')->firstOrFail()->html;
        $this->assertStringContainsString('بلا مسؤول', $html);
    }

    public function test_a_project_narrows_the_figures_and_a_foreign_project_is_refused(): void
    {
        $other = $this->provisionTenant('Kpi Other');
        $foreign = $this->asTenant($other['tenant'], fn () => Project::create(['name' => 'مشروع غيري']));

        $this->actingAs($this->t['admin'])->postJson('/api/v1/digest-centre/preview', ['kind' => 'daily_sales', 'kpis' => ['unassigned'], 'project' => $this->project->uuid])
            ->assertOk()->assertJson(fn ($j) => $j->where('data.stats', fn ($stats) => collect($stats)->firstWhere('label', 'بلا مسؤول')['value'] === 2)->etc());

        $this->actingAs($this->t['admin'])->patchJson('/api/v1/digest-centre', ['project' => $foreign->uuid])->assertStatus(422);
        $this->actingAs($this->t['admin'])->postJson('/api/v1/digest-centre/preview', ['kind' => 'daily_sales', 'project' => $foreign->uuid])->assertStatus(422);
    }

    public function test_an_unknown_figure_is_refused_and_the_preview_saves_and_sends_nothing(): void
    {
        $this->actingAs($this->t['admin'])->patchJson('/api/v1/digest-centre', ['kpis' => ['not_a_figure']])->assertStatus(422);

        $this->actingAs($this->t['admin'])->postJson('/api/v1/digest-centre/preview', ['kind' => 'daily_sales', 'kpis' => ['unassigned'], 'detail' => 'brief'])->assertOk();

        $this->assertNull($this->asTenant($this->t['tenant'], fn () => TenantSetting::query()->firstOrFail()->digest_centre));
        $this->assertSame(0, EmailDelivery::withoutGlobalScopes()->where('tenant_id', $this->t['tenant']->id)->count());
    }

    public function test_a_rep_cannot_preview(): void
    {
        $rep = $this->makeUser($this->t['tenant'], Role::Sales);
        $this->actingAs($rep)->postJson('/api/v1/digest-centre/preview', ['kind' => 'daily_sales'])->assertForbidden();
    }
}
