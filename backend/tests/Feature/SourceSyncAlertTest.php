<?php

namespace Tests\Feature;

use App\Domain\Notifications\AlertLedger;
use App\Models\Integration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** A source whose reads fail is told once and closes when it reads again. A merely quiet source is not alerted. */
class SourceSyncAlertTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = $this->provisionTenant('Sync Alert Co');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function source(array $t, array $with = []): Integration
    {
        return $this->asTenant($t['tenant'], fn () => Integration::create($with + [
            'provider' => 'tiktok', 'name' => 'تيك توك', 'status' => Integration::CONNECTED, 'is_active' => true,
            'credentials' => ['access_token' => 'tok', 'advertiser_id' => 'adv', 'ad_account_id' => 'acc'], 'last_synced_at' => now()->subMinutes(2),
        ]));
    }

    private function told(?array $t = null): int
    {
        return DB::table('notifications')->where('notifiable_id', ($t ?? $this->t)['admin']->id)->count();
    }

    public function test_a_failing_read_is_told_once_and_closes_when_it_reads_again(): void
    {
        Carbon::setTestNow('2026-12-01 08:00:00');
        $source = $this->source($this->t, ['consecutive_failures' => 3, 'last_error' => 'error 500']);

        $this->artisan('leadflow:watch-connections')->assertSuccessful();
        $first = $this->told();
        $this->assertGreaterThan(0, $first);
        $this->artisan('leadflow:watch-connections')->assertSuccessful();
        $this->assertSame($first, $this->told(), 'inside the cooldown it stays quiet');

        Integration::withoutGlobalScopes()->whereKey($source->id)->update(['consecutive_failures' => 0, 'last_synced_at' => now()]);
        $this->artisan('leadflow:watch-connections')->assertSuccessful();
        $this->asTenant($this->t['tenant'], fn () => $this->assertFalse(AlertLedger::isOpen("integration:source_sync_failing:sync:{$source->uuid}")));

        Integration::withoutGlobalScopes()->whereKey($source->id)->update(['consecutive_failures' => 2]);
        $this->artisan('leadflow:watch-connections')->assertSuccessful();
        $this->assertGreaterThan($first, $this->told(), 'its return is told at once');
    }

    public function test_a_healthy_source_tells_nobody_and_another_workspaces_failure_never_reaches_this_one(): void
    {
        $other = $this->provisionTenant('Sync Alert Other');
        $this->source($this->t);
        $this->source($other, ['consecutive_failures' => 3, 'last_error' => 'error 500']);

        $this->artisan('leadflow:watch-connections')->assertSuccessful();

        $this->assertSame(0, $this->told(), 'healthy: nothing told');
        $this->assertGreaterThan(0, $this->told($other), 'the failing workspace is told');
    }
}
