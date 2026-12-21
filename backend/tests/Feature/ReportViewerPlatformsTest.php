<?php

namespace Tests\Feature;

use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A reader narrows a shared report to platforms on the server; a report can open as slides by default. */
class ReportViewerPlatformsTest extends TestCase
{
    use RefreshDatabase;

    private function lead(array $t, string $platform): void
    {
        $this->asTenant($t['tenant'], fn () => Lead::create([
            'full_name' => 'عميل', 'phone_normalized' => '+9665'.random_int(10000000, 99999999), 'status' => 'new', 'platform' => $platform,
        ]));
    }

    private function share(array $t, array $extra = []): string
    {
        $url = $this->actingAs($t['admin'])->postJson('/api/v1/report-shares', $extra + [
            'name' => 'تقرير', 'template' => 'sales', 'layout' => [['key' => 'kpi_volume', 'on' => true], ['key' => 'sources', 'on' => true]],
        ])->assertCreated()->json('data.share.url');

        return basename($url);
    }

    public function test_a_reader_narrows_the_report_to_a_platform_on_the_server(): void
    {
        $t = $this->provisionTenant('Chips Co');
        $this->lead($t, 'meta');
        $this->lead($t, 'meta');
        $this->lead($t, 'snapchat');
        $token = $this->share($t);

        $all = $this->getJson("/api/v1/shared/reports/{$token}")->assertOk();
        $this->assertSame(3, $all->json('data.kpis.leads'));
        $this->assertSame(['meta', 'snapchat'], $all->json('data.report.platform_options'));
        $this->assertSame([], $all->json('data.report.platform_picked'));

        $meta = $this->getJson("/api/v1/shared/reports/{$token}?platforms=meta")->assertOk();
        $this->assertSame(2, $meta->json('data.kpis.leads'));
        $this->assertSame(['meta'], $meta->json('data.report.platform_picked'));
        $this->assertSame(['meta'], array_column($meta->json('data.sources'), 'platform'));

        // Nothing was saved: the link opens unnarrowed again.
        $this->assertSame(3, $this->getJson("/api/v1/shared/reports/{$token}")->json('data.kpis.leads'));
    }

    public function test_a_reader_cannot_widen_past_the_owners_platforms_or_name_a_foreign_one(): void
    {
        $t = $this->provisionTenant('Chips Co');
        $this->lead($t, 'meta');
        $this->lead($t, 'snapchat');
        $this->lead($t, 'tiktok');
        $token = $this->share($t, ['filters' => ['platforms' => ['meta', 'snapchat']]]);

        $out = $this->getJson("/api/v1/shared/reports/{$token}?platforms=tiktok,meta,nonsense")->assertOk();
        $this->assertSame(['meta', 'snapchat'], $out->json('data.report.platform_options'));
        $this->assertSame(['meta'], $out->json('data.report.platform_picked'));
        $this->assertSame(1, $out->json('data.kpis.leads'));

        $none = $this->getJson("/api/v1/shared/reports/{$token}?platforms=tiktok")->assertOk();
        $this->assertSame(2, $none->json('data.kpis.leads'), 'a platform the owner did not allow falls back to the owner\'s own choice');
    }

    public function test_another_workspaces_platforms_never_show_in_the_chips(): void
    {
        $a = $this->provisionTenant('Chips A');
        $b = $this->provisionTenant('Chips B');
        $this->lead($a, 'meta');
        $this->lead($a, 'snapchat');
        $this->lead($b, 'linkedin');
        $this->lead($b, 'tiktok');
        $token = $this->share($a);

        $out = $this->getJson("/api/v1/shared/reports/{$token}?platforms=linkedin")->assertOk();
        $this->assertSame(['meta', 'snapchat'], $out->json('data.report.platform_options'));
        $this->assertSame(2, $out->json('data.kpis.leads'));
    }

    public function test_one_platform_means_no_chips(): void
    {
        $t = $this->provisionTenant('Chips Co');
        $this->lead($t, 'meta');

        $out = $this->getJson('/api/v1/shared/reports/'.$this->share($t))->assertOk();
        $this->assertArrayNotHasKey('platform_options', $out->json('data.report'));
    }

    public function test_the_default_view_is_saved_returned_and_validated(): void
    {
        $t = $this->provisionTenant('View Co');
        $created = $this->actingAs($t['admin'])->postJson('/api/v1/report-shares', [
            'name' => 'تقرير', 'template' => 'sales', 'layout' => [['key' => 'kpi_volume', 'on' => true]], 'default_view' => 'slides',
        ])->assertCreated();
        $id = $created->json('data.share.id');

        $this->assertSame('slides', $created->json('data.share.default_view'));
        $this->assertSame('slides', $this->getJson('/api/v1/shared/reports/'.basename($created->json('data.share.url')))->json('data.report.default_view'));

        $this->actingAs($t['admin'])->patchJson("/api/v1/report-shares/{$id}", ['default_view' => 'page'])->assertOk()->assertJsonPath('data.share.default_view', 'page');
        $this->actingAs($t['admin'])->patchJson("/api/v1/report-shares/{$id}", ['default_view' => 'carousel'])->assertStatus(422);
    }

    public function test_another_workspace_cannot_change_the_default_view(): void
    {
        $a = $this->provisionTenant('View A');
        $b = $this->provisionTenant('View B');
        $id = $this->actingAs($a['admin'])->postJson('/api/v1/report-shares', ['name' => 'تقرير', 'template' => 'sales', 'layout' => [['key' => 'kpi_volume', 'on' => true]]])->json('data.share.id');

        $this->actingAs($b['admin'])->patchJson("/api/v1/report-shares/{$id}", ['default_view' => 'slides'])->assertNotFound();
    }
}
