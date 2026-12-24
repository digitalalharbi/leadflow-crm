<?php

namespace Tests\Feature;

use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A reader of a shared report may shorten the period on the server; a frozen or date-pinned report never moves. */
class SharedReportPeriodTest extends TestCase
{
    use RefreshDatabase;

    private function lead(array $t, int $daysAgo): void
    {
        $this->asTenant($t['tenant'], function () use ($daysAgo) {
            $lead = Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+9665'.random_int(10000000, 99999999), 'status' => 'new', 'platform' => 'meta']);
            $lead->forceFill(['created_at' => now()->subDays($daysAgo)])->saveQuietly();
        });
    }

    private function share(array $t, array $extra = []): array
    {
        $share = $this->actingAs($t['admin'])->postJson('/api/v1/report-shares', $extra + [
            'name' => 'تقرير', 'template' => 'sales', 'days' => 90, 'layout' => [['key' => 'kpi_volume', 'on' => true, 'days' => 90]],
        ])->assertCreated()->json('data.share');

        return [$share, basename($share['url'])];
    }

    public function test_a_reader_shortens_the_period_but_never_widens_it(): void
    {
        $t = $this->provisionTenant('Period Co');
        $this->lead($t, 3);
        $this->lead($t, 20);
        $this->lead($t, 60);
        [, $token] = $this->share($t);

        $all = $this->getJson("/api/v1/shared/reports/{$token}")->assertOk();
        $this->assertSame(3, $all->json('data.kpis.leads'));
        $this->assertSame([7, 30, 90], $all->json('data.report.period_options'));
        $this->assertSame(90, $all->json('data.report.period_picked'));

        $week = $this->getJson("/api/v1/shared/reports/{$token}?days=7")->assertOk();
        $this->assertSame(1, $week->json('data.kpis.leads'));
        $this->assertSame(7, $week->json('data.report.period_picked'));

        $this->assertSame(2, $this->getJson("/api/v1/shared/reports/{$token}?days=30")->json('data.kpis.leads'));

        // 365 is wider than the link: ignored. Nothing was saved either.
        $this->assertSame(3, $this->getJson("/api/v1/shared/reports/{$token}?days=365")->json('data.kpis.leads'));
        $this->assertSame(3, $this->getJson("/api/v1/shared/reports/{$token}")->json('data.kpis.leads'));
    }

    public function test_a_date_pinned_link_offers_no_period(): void
    {
        $t = $this->provisionTenant('Period Co');
        $this->lead($t, 3);
        [, $token] = $this->share($t, ['filters' => ['from' => now()->subDays(40)->toDateString(), 'to' => now()->toDateString()]]);

        $out = $this->getJson("/api/v1/shared/reports/{$token}?days=7")->assertOk();
        $this->assertNull($out->json('data.report.period_options'));
        $this->assertTrue($out->json('data.report.fixed'));
    }

    public function test_a_snapshot_ignores_the_period_and_stays_frozen(): void
    {
        $t = $this->provisionTenant('Period Co');
        $this->lead($t, 3);
        $this->lead($t, 20);
        [$live] = $this->share($t);
        $snap = $this->actingAs($t['admin'])->postJson("/api/v1/report-shares/{$live['id']}/snapshot")->assertCreated()->json('data.share');
        $token = basename($snap['url']);

        $plain = $this->getJson("/api/v1/shared/reports/{$token}")->assertOk();
        $narrow = $this->getJson("/api/v1/shared/reports/{$token}?days=7")->assertOk();

        $this->assertSame($plain->json('data.kpis'), $narrow->json('data.kpis'));
        $this->assertNull($narrow->json('data.report.period_options'));
    }

    public function test_the_download_follows_the_period_too(): void
    {
        $t = $this->provisionTenant('Period Co');
        $this->lead($t, 3);
        $this->lead($t, 20);
        [, $token] = $this->share($t, ['allow_download' => true]);

        $csv = fn (string $q) => $this->get("/api/v1/shared/reports/{$token}/export?format=csv{$q}")->assertOk()->streamedContent();
        $this->assertNotSame($csv(''), $csv('&days=7'));
    }
}
