<?php

namespace Tests\Feature;

use App\Domain\Notifications\AlertGate;
use App\Domain\Notifications\AlertLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The same alert key in two workspaces is two alerts: telling one never quiets the other, and closing one never
 * closes the other.
 */
class AlertLedgerTwoWorkspaceIsolationTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_same_key_notifies_each_workspace_on_its_own_and_recovery_is_per_workspace(): void
    {
        $a = $this->provisionTenant('Ledger A');
        $b = $this->provisionTenant('Ledger B');
        $key = 'delivery:email:bounce';

        $this->assertSame(AlertLedger::NOTIFY, $this->asTenant($a['tenant'], fn () => AlertLedger::raise($key)));
        $this->assertSame(AlertLedger::NOTIFY, $this->asTenant($b['tenant'], fn () => AlertLedger::raise($key)), 'A telling its people must not quiet B');
        $this->assertSame(AlertLedger::QUIET, $this->asTenant($a['tenant'], fn () => AlertLedger::raise($key)));

        $this->assertTrue($this->asTenant($b['tenant'], fn () => AlertLedger::recover($key)));
        $this->assertTrue($this->asTenant($a['tenant'], fn () => AlertLedger::isOpen($key)), 'B recovering must not close A');
        $this->assertFalse($this->asTenant($b['tenant'], fn () => AlertLedger::isOpen($key)));

        $this->assertSame(AlertLedger::NOTIFY, $this->asTenant($b['tenant'], fn () => AlertLedger::raise($key)), 'B is news again after its own recovery');
        $this->assertSame(AlertLedger::QUIET, $this->asTenant($a['tenant'], fn () => AlertLedger::raise($key)), 'and A is still inside its cooldown');
    }

    public function test_the_gate_tells_once_per_workspace_and_never_without_one(): void
    {
        $a = $this->provisionTenant('Gate A');
        $b = $this->provisionTenant('Gate B');

        $this->assertTrue($this->asTenant($a['tenant'], fn () => AlertGate::once('sheet:1')));
        $this->assertFalse($this->asTenant($a['tenant'], fn () => AlertGate::once('sheet:1')));
        $this->assertTrue($this->asTenant($b['tenant'], fn () => AlertGate::once('sheet:1')), 'B has not been told yet');
        $this->assertFalse(AlertGate::once('sheet:2'), 'no workspace in context, nothing to tell');
    }
}
