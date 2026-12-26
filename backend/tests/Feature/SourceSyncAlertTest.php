<?php

namespace Tests\Feature;

use App\Domain\Notifications\AlertLedger;
use App\Models\Integration;
use App\Models\Lead;
use App\Models\LeadSourceEvent;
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

    public function test_a_source_that_went_quiet_is_told_apart_once_to_admins_closes_when_leads_return_and_never_reaches_another_workspace(): void
    {
        Carbon::setTestNow('2026-12-10 08:00:00');
        $other = $this->provisionTenant('Sync Silent Other');
        $push = fn (array $t, int $daysAgo) => $this->asTenant($t['tenant'], function () use ($daysAgo) {
            $integration = Integration::create(['provider' => 'generic_webhook', 'name' => 'نموذج الموقع', 'status' => Integration::CONNECTED, 'is_active' => true]);
            LeadSourceEvent::create(['lead_id' => Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+9665512'.self::uniqueDigits(5), 'status' => 'new'])->id, 'provider' => 'generic_webhook', 'platform' => 'website', 'source' => 'form', 'provider_lead_id' => 'p'.self::uniqueDigits(6), 'received_at' => now()->subDays($daysAgo)]);

            return $integration;
        });
        $quiet = $push($this->t, 9);
        $push($other, 1);

        $this->artisan('leadflow:watch-connections')->assertSuccessful();
        $this->assertSame(1, DB::table('notifications')->where('notifiable_id', $this->t['admin']->id)->where('data->kind', 'source_silent')->where('data->title', 'like', '%نموذج الموقع%')->count());
        $this->assertSame(0, DB::table('notifications')->where('notifiable_id', $other['admin']->id)->where('data->kind', 'source_silent')->where('data->title', 'like', '%نموذج الموقع%')->count());

        $this->artisan('leadflow:watch-connections')->assertSuccessful();
        $this->assertSame(1, DB::table('notifications')->where('notifiable_id', $this->t['admin']->id)->where('data->kind', 'source_silent')->where('data->title', 'like', '%نموذج الموقع%')->count(), 'inside the cooldown it stays quiet');

        $this->asTenant($this->t['tenant'], fn () => LeadSourceEvent::create(['lead_id' => Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+9665512'.self::uniqueDigits(5), 'status' => 'new'])->id, 'provider' => 'generic_webhook', 'platform' => 'website', 'source' => 'form', 'provider_lead_id' => 'p'.self::uniqueDigits(6), 'received_at' => now()]));
        $this->artisan('leadflow:watch-connections')->assertSuccessful();
        $this->asTenant($this->t['tenant'], fn () => $this->assertFalse(AlertLedger::isOpen("integration:source_silent:sync:{$quiet->uuid}")));
    }
}
