<?php

namespace Tests\Feature;

use App\Domain\Reports\LiveReport;
use App\Models\Lead;
use App\Models\ReportShare;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A shared report narrowed to dates and platforms counts only those, and says who answered how fast. */
class ReportFiltersTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = $this->provisionTenant('Report Co');
    }

    private function lead(string $platform, string $created, ?int $answeredAfter = null): void
    {
        $this->asTenant($this->t['tenant'], function () use ($platform, $created, $answeredAfter) {
            $lead = Lead::create([
                'full_name' => 'عميل', 'phone_normalized' => '+9665'.random_int(10000000, 99999999),
                'status' => 'new', 'platform' => $platform, 'assigned_to' => $this->t['admin']->id,
            ]);
            $lead->forceFill([
                'created_at' => $created, 'assigned_at' => $created,
                'first_contact_at' => $answeredAfter === null ? null : now()->parse($created)->addMinutes($answeredAfter),
            ])->saveQuietly();
        });
    }

    private function share(array $payload): ReportShare
    {
        $id = $this->actingAs($this->t['admin'])->postJson('/api/v1/report-shares', $payload + [
            'name' => 'تقرير', 'template' => 'sales', 'layout' => [['key' => 'kpi_volume', 'on' => true], ['key' => 'sources', 'on' => true], ['key' => 'team', 'on' => true], ['key' => 'attribution', 'on' => true]],
        ])->assertCreated()->json('data.share.id');

        return ReportShare::withoutGlobalScopes()->where('uuid', $id)->firstOrFail();
    }

    private function build(ReportShare $share): array
    {
        return $this->asTenant($this->t['tenant'], fn () => app(LiveReport::class)->build($share));
    }

    public function test_dates_and_platforms_narrow_every_figure_shown(): void
    {
        $this->lead('meta', '2026-03-05 10:00:00', 12);
        $this->lead('meta', '2026-03-06 10:00:00');
        $this->lead('snapchat', '2026-03-07 10:00:00', 5);
        $this->lead('meta', '2026-05-01 10:00:00', 1);

        $out = $this->build($this->share(['filters' => ['from' => '2026-03-01', 'to' => '2026-03-31', 'platforms' => ['meta']]]));

        $this->assertSame('2026-03-01', $out['report']['from']);
        $this->assertSame(2, $out['kpis']['leads']);
        $this->assertSame(['meta'], array_column($out['sources'], 'platform'));
        $this->assertSame(1, $out['sources'][0]['contacted']);
        $this->assertSame(12, $out['sources'][0]['response_minutes']);
        $this->assertSame(2, $out['team'][0]['leads']);
        $this->assertNotContains('attribution', $out['sections'], 'a section that cannot be narrowed is not shown unnarrowed');
    }

    public function test_a_backwards_or_endless_range_and_an_unknown_platform_are_refused(): void
    {
        foreach ([['from' => '2026-03-31', 'to' => '2026-03-01'], ['from' => '2020-01-01', 'to' => '2026-01-01'], ['platforms' => ['nope']]] as $filters) {
            $this->actingAs($this->t['admin'])->postJson('/api/v1/report-shares', ['name' => 'x', 'template' => 'sales', 'filters' => $filters])->assertStatus(422);
        }
    }

    public function test_another_workspaces_leads_are_never_counted(): void
    {
        $this->lead('meta', now()->subDay()->toDateTimeString(), 3);
        $mine = $this->share([]);
        $this->t = $this->provisionTenant('Other Co');
        $theirs = $this->share([]);

        $this->assertSame(0, $this->build($theirs)['kpis']['leads']);
        $this->assertNotSame($mine->tenant_id, $theirs->tenant_id);
    }
}
