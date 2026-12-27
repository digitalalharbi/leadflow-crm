<?php

namespace Tests\Feature;

use App\Domain\Notifications\AlertLedger;
use App\Domain\Notifications\ImportantAlerts;
use App\Enums\Role;
use App\Models\EmailDelivery;
use App\Models\TenantSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The summaries centre and the alert ledger. Test recipients only (the log mail provider writes down what it would send);
 * nothing reaches a real inbox.
 */
class DigestCentreTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    private User $rep;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = $this->provisionTenant('Centre Co');
        $this->rep = $this->makeUser($this->t['tenant'], Role::Sales);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function deliveries()
    {
        return EmailDelivery::withoutGlobalScopes()->where('tenant_id', $this->t['tenant']->id)->where('kind', 'like', 'digest.%')->orderBy('id')->get();
    }

    private function sendDigests(string $kind = 'daily'): void
    {
        EmailDelivery::withoutGlobalScopes()->where('tenant_id', $this->t['tenant']->id)->delete();
        DB::table('alert_marks')->where('tenant_id', $this->t['tenant']->id)->where('key', 'like', 'digest:%')->delete();
        Artisan::call('leadflow:send-digests', ['--now' => true, '--kind' => $kind, '--tenant' => $this->t['tenant']->slug]);
    }

    public function test_the_admin_reads_and_changes_it_and_the_change_is_on_the_audit_trail(): void
    {
        $this->actingAs($this->t['admin'])->getJson('/api/v1/digest-centre')->assertOk()
            ->assertJsonPath('data.centre.send_hour', 8)->assertJsonPath('data.centre.detail', 'full')->assertJsonPath('data.centre.kinds.daily_sales', true);

        $this->actingAs($this->t['admin'])->patchJson('/api/v1/digest-centre', ['send_hour' => 9, 'timezone' => 'Asia/Dubai', 'detail' => 'brief', 'kinds' => ['weekly_marketing' => false]])
            ->assertOk()->assertJsonPath('data.centre.send_hour', 9)->assertJsonPath('data.effective_timezone', 'Asia/Dubai')
            ->assertJsonPath('data.centre.kinds.weekly_marketing', false)->assertJsonPath('data.centre.kinds.daily_sales', true);

        $this->assertDatabaseHas('audit_logs', ['action' => 'digest_centre.updated', 'tenant_id' => $this->t['tenant']->id]);
    }

    public function test_bad_values_are_refused_and_a_rep_cannot_open_or_change_it(): void
    {
        $this->actingAs($this->t['admin'])->patchJson('/api/v1/digest-centre', ['send_hour' => 25])->assertStatus(422);
        $this->actingAs($this->t['admin'])->patchJson('/api/v1/digest-centre', ['timezone' => 'Mars/Base'])->assertStatus(422);
        $this->actingAs($this->t['admin'])->patchJson('/api/v1/digest-centre', ['roles' => ['super_admin']])->assertStatus(422);

        $this->actingAs($this->rep)->getJson('/api/v1/digest-centre')->assertForbidden();
        $this->actingAs($this->rep)->patchJson('/api/v1/digest-centre', ['send_hour' => 10])->assertForbidden();
    }

    public function test_one_workspace_never_sees_or_changes_anothers_centre_or_log(): void
    {
        $other = $this->provisionTenant('Other Centre Co');

        $this->actingAs($this->t['admin'])->patchJson('/api/v1/digest-centre', ['send_hour' => 11])->assertOk();
        $this->sendDigests();
        $this->assertGreaterThan(0, $this->deliveries()->count());

        $res = $this->actingAs($other['admin'])->getJson('/api/v1/digest-centre')->assertOk();
        $res->assertJsonPath('data.centre.send_hour', 8);
        $this->assertSame([], $res->json('data.log'), 'another workspace has no digests in its log');
        $this->assertNull($this->asTenant($other['tenant'], fn () => TenantSetting::query()->firstOrFail()->digest_centre));
    }

    public function test_a_switched_off_summary_and_a_role_that_is_not_allowed_receive_nothing(): void
    {
        $this->sendDigests();
        $everyone = $this->deliveries()->pluck('to_email')->all();
        $this->assertContains($this->t['admin']->email, $everyone);

        $this->actingAs($this->t['admin'])->patchJson('/api/v1/digest-centre', ['roles' => ['admin']])->assertOk();
        $this->sendDigests();
        $this->assertSame([$this->t['admin']->email], $this->deliveries()->pluck('to_email')->unique()->values()->all());

        $this->actingAs($this->t['admin'])->patchJson('/api/v1/digest-centre', ['kinds' => ['daily_sales' => false]])->assertOk();
        $this->sendDigests();
        $this->assertCount(0, $this->deliveries(), 'the workspace switched the daily summary off');
    }

    public function test_the_hour_and_time_zone_decide_when_it_goes_and_it_goes_once(): void
    {
        $this->actingAs($this->t['admin'])->patchJson('/api/v1/digest-centre', ['send_hour' => 10, 'timezone' => 'UTC'])->assertOk();

        Carbon::setTestNow(Carbon::parse('2026-11-04 09:00:00', 'UTC'));
        EmailDelivery::withoutGlobalScopes()->delete();
        Artisan::call('leadflow:send-digests', ['--kind' => 'daily', '--tenant' => $this->t['tenant']->slug]);
        $this->assertCount(0, $this->deliveries(), 'not yet 10:00 in UTC');

        Carbon::setTestNow(Carbon::parse('2026-11-04 10:00:00', 'UTC'));
        Artisan::call('leadflow:send-digests', ['--kind' => 'daily', '--tenant' => $this->t['tenant']->slug]);
        $first = $this->deliveries()->count();
        $this->assertGreaterThan(0, $first);

        Artisan::call('leadflow:send-digests', ['--kind' => 'daily', '--tenant' => $this->t['tenant']->slug]);
        $this->assertCount($first, $this->deliveries(), 'a second run in the same hour sends nothing more');
    }

    public function test_the_log_shows_sent_and_failed_and_a_failed_one_is_retried_once(): void
    {
        $this->sendDigests();
        $first = EmailDelivery::withoutGlobalScopes()->where('tenant_id', $this->t['tenant']->id)->where('kind', 'like', 'digest.%')->firstOrFail();
        $first->forceFill(['status' => EmailDelivery::FAILED, 'last_error' => 'smtp refused'])->save();

        $res = $this->actingAs($this->t['admin'])->getJson('/api/v1/digest-centre')->assertOk();
        $row = collect($res->json('data.log'))->firstWhere('id', $first->uuid);
        $this->assertSame('failed', $row['status']);
        $this->assertSame('smtp refused', $row['error']);
        $this->assertSame(1, (int) $res->json('data.counts.failed'));

        $this->actingAs($this->t['admin'])->postJson("/api/v1/email-deliveries/{$first->uuid}/retry")->assertOk();
        $this->actingAs($this->t['admin'])->postJson("/api/v1/email-deliveries/{$first->uuid}/retry")->assertStatus(422);
    }

    public function test_a_digest_opens_the_page_it_is_about(): void
    {
        $this->sendDigests();
        $html = (string) EmailDelivery::withoutGlobalScopes()->where('tenant_id', $this->t['tenant']->id)->where('kind', 'digest.daily_sales')->firstOrFail()->html;
        $this->assertStringContainsString('/dashboard', $html);
    }

    public function test_the_ledger_tells_then_waits_then_escalates_then_closes_on_recovery(): void
    {
        $this->asTenant($this->t['tenant'], function () {
            Carbon::setTestNow('2026-11-04 08:00:00');
            $this->assertSame(AlertLedger::NOTIFY, AlertLedger::raise('sync:a', 60, 180));
            $this->assertTrue(AlertLedger::isOpen('sync:a'));

            Carbon::setTestNow('2026-11-04 08:30:00');
            $this->assertSame(AlertLedger::QUIET, AlertLedger::raise('sync:a', 60, 180), 'inside the cooldown');

            Carbon::setTestNow('2026-11-04 09:10:00');
            $this->assertSame(AlertLedger::NOTIFY, AlertLedger::raise('sync:a', 60, 180), 'a reminder after the cooldown');

            Carbon::setTestNow('2026-11-04 11:10:00');
            $this->assertSame(AlertLedger::ESCALATE, AlertLedger::raise('sync:a', 60, 180), 'still open past the escalation time');

            Carbon::setTestNow('2026-11-04 12:20:00');
            $this->assertSame(AlertLedger::NOTIFY, AlertLedger::raise('sync:a', 60, 180), 'escalated once per episode, then reminders');

            $this->assertTrue(AlertLedger::recover('sync:a'));
            $this->assertFalse(AlertLedger::isOpen('sync:a'));
            $this->assertFalse(AlertLedger::recover('sync:a'), 'nothing open to close');

            Carbon::setTestNow('2026-11-04 12:25:00');
            $this->assertSame(AlertLedger::NOTIFY, AlertLedger::raise('sync:a', 60, 180), 'its return is news again');
        });

        $this->assertGreaterThan(0, DB::table('alert_marks')->where('tenant_id', $this->t['tenant']->id)->where('key', 'like', 'alc:%')->count(), 'the closed episode stays as history');
    }

    public function test_one_workspaces_open_alert_never_quiets_anothers(): void
    {
        $other = $this->provisionTenant('Ledger Other');

        $this->asTenant($this->t['tenant'], fn () => $this->assertSame(AlertLedger::NOTIFY, AlertLedger::raise('sync:shared')));
        $this->asTenant($other['tenant'], function () {
            $this->assertFalse(AlertLedger::isOpen('sync:shared'));
            $this->assertSame(AlertLedger::NOTIFY, AlertLedger::raise('sync:shared'));
        });
        $this->asTenant($this->t['tenant'], fn () => $this->assertSame(AlertLedger::QUIET, AlertLedger::raise('sync:shared')));
    }

    public function test_an_integration_failure_is_told_once_inside_its_cooldown_and_closes_when_it_works_again(): void
    {
        Carbon::setTestNow('2026-11-04 08:00:00');
        $tenantId = $this->t['tenant']->id;
        $count = fn () => DB::table('notifications')->where('notifiable_id', $this->t['admin']->id)->count();

        ImportantAlerts::integrationFailure($tenantId, 'sheets_sync_failed', 'sheet:1', ['source_name' => 'ورقة']);
        $told = $count();
        ImportantAlerts::integrationFailure($tenantId, 'sheets_sync_failed', 'sheet:1', ['source_name' => 'ورقة']);
        $this->assertSame($told, $count(), 'the same failure again inside the cooldown is not told again');

        $this->assertTrue(ImportantAlerts::integrationRecovered($tenantId, 'sheets_sync_failed', 'sheet:1'));
        Carbon::setTestNow('2026-11-04 08:05:00');
        ImportantAlerts::integrationFailure($tenantId, 'sheets_sync_failed', 'sheet:1', ['source_name' => 'ورقة']);
        $this->assertGreaterThan($told, $count(), 'after it recovered, its return is told');
    }
}
