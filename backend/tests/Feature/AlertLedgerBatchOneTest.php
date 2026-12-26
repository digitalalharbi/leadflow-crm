<?php

namespace Tests\Feature;

use App\Domain\Notifications\AlertLedger;
use App\Domain\Notifications\ImportantAlerts;
use App\Domain\Sla\SlaSweeper;
use App\Enums\Role;
use App\Models\Lead;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Leads\LeadAssignmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Batch one of the alerts that know when a problem ends: delivery failures, leads nobody owns, the first-contact
 * deadline. Test recipients only; nothing leaves the test database.
 */
class AlertLedgerBatchOneTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = $this->provisionTenant('Ledger Batch Co');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function told(?User $who = null, ?Tenant $tenant = null): int
    {
        return DB::table('notifications')->where('notifiable_id', ($who ?? $this->t['admin'])->id)->count();
    }

    private function lead(array $with = [], ?array $t = null): Lead
    {
        $t ??= $this->t;

        return $this->asTenant($t['tenant'], fn () => Lead::create($with + [
            'full_name' => 'عميل تجريبي', 'phone_normalized' => '+9665000'.self::uniqueDigits(5), 'status' => 'new', 'assigned_to' => null,
        ]));
    }

    public function test_delivery_failure_is_told_once_a_day_then_closes_when_the_cause_stops_and_returns_as_news(): void
    {
        Carbon::setTestNow('2026-12-01 08:00:00');
        $id = $this->t['tenant']->id;

        $this->assertTrue(ImportantAlerts::deliveryFailing($id, 'whatsapp', 'provider_error', 4));
        $after = $this->told();
        $this->assertFalse(ImportantAlerts::deliveryFailing($id, 'whatsapp', 'provider_error', 5), 'inside the day it stays quiet');
        $this->assertSame($after, $this->told());

        Carbon::setTestNow('2026-12-02 09:00:00');
        $this->assertTrue(ImportantAlerts::deliveryFailing($id, 'whatsapp', 'provider_error', 5), 'still failing a day later: reminded');

        $this->assertTrue(ImportantAlerts::deliveryRecovered($id, 'whatsapp', 'provider_error'));
        $this->assertFalse(ImportantAlerts::deliveryRecovered($id, 'whatsapp', 'provider_error'), 'nothing left to close');

        Carbon::setTestNow('2026-12-02 09:05:00');
        $this->assertTrue(ImportantAlerts::deliveryFailing($id, 'whatsapp', 'provider_error', 3), 'its return is told at once');
    }

    public function test_open_keys_of_one_workspace_are_never_listed_for_another(): void
    {
        $other = $this->provisionTenant('Ledger Batch Other');

        $this->asTenant($this->t['tenant'], fn () => AlertLedger::raise('delivery:email:bounce'));
        $this->asTenant($other['tenant'], fn () => $this->assertSame([], AlertLedger::openKeys('delivery:email:')));
        $this->asTenant($this->t['tenant'], fn () => $this->assertSame(['delivery:email:bounce'], AlertLedger::openKeys('delivery:email:')));
    }

    public function test_a_lead_without_an_owner_is_told_once_and_closes_when_somebody_takes_it(): void
    {
        $lead = $this->lead();

        $this->asTenant($this->t['tenant'], function () use ($lead) {
            ImportantAlerts::newLeadWithoutAnOwner($lead);
            $this->assertTrue(AlertLedger::isOpen("new_lead:{$lead->id}"));
            $told = $this->told();
            ImportantAlerts::newLeadWithoutAnOwner($lead);
            $this->assertSame($told, $this->told(), 'told once');

            $rep = $this->makeUser($this->t['tenant'], Role::Sales);
            app(LeadAssignmentService::class)->assign($lead, $rep, null, false);
            $this->assertFalse(AlertLedger::isOpen("new_lead:{$lead->id}"), 'an owner ends it');
        });
    }

    public function test_a_lead_still_unowned_a_day_later_is_said_once_more_and_a_fixed_one_closes(): void
    {
        $stuck = $this->lead();
        $fixed = $this->lead();
        $rep = $this->makeUser($this->t['tenant'], Role::Sales);

        Carbon::setTestNow('2026-12-01 08:00:00');
        $this->asTenant($this->t['tenant'], function () use ($stuck, $fixed) {
            AlertLedger::raise("sla:unassigned:{$stuck->id}", 525600, 1440);
            AlertLedger::raise("sla:unassigned:{$fixed->id}", 525600, 1440);
        });
        Lead::withoutGlobalScopes()->whereKey($fixed->id)->update(['assigned_to' => $rep->id]);

        $sweeper = app(SlaSweeper::class);
        $before = $this->told();

        Carbon::setTestNow('2026-12-01 20:00:00');
        $out = $sweeper->followThrough($this->t['tenant']);
        $this->assertSame(['closed' => 1, 'escalated' => 0], $out, 'twelve hours in: the fixed one closes, the stuck one is not yet louder');
        $this->assertSame($before, $this->told());

        Carbon::setTestNow('2026-12-02 09:00:00');
        $out = $sweeper->followThrough($this->t['tenant']);
        $this->assertSame(1, $out['escalated']);
        $this->assertGreaterThan($before, $this->told(), 'the managers hear it once more');

        $again = $this->told();
        $this->assertSame(0, $sweeper->followThrough($this->t['tenant'])['escalated'], 'said once per episode');
        $this->assertSame($again, $this->told());
    }

    public function test_one_workspaces_stuck_lead_never_alerts_another_workspaces_managers(): void
    {
        $other = $this->provisionTenant('Ledger Batch Other');
        $stuck = $this->lead();

        Carbon::setTestNow('2026-12-01 08:00:00');
        $this->asTenant($this->t['tenant'], fn () => AlertLedger::raise("sla:unassigned:{$stuck->id}", 525600, 1440));

        $otherBefore = $this->told($other['admin']);
        Carbon::setTestNow('2026-12-02 09:00:00');
        $this->assertSame(['closed' => 0, 'escalated' => 0], app(SlaSweeper::class)->followThrough($other['tenant']));
        $this->assertSame($otherBefore, $this->told($other['admin']));
        $this->assertTrue($this->asTenant($this->t['tenant'], fn () => AlertLedger::isOpen("sla:unassigned:{$stuck->id}")), 'the first workspace keeps its own episode');
    }
}
