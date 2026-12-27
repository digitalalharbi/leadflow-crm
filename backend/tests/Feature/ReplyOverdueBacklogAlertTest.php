<?php

namespace Tests\Feature;

use App\Domain\Leads\LeadCounters;
use App\Domain\Notifications\AlertLedger;
use App\Domain\Notifications\ImportantAlerts;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The managers hear one line with the number of leads past their reply deadline: that number is the list its link opens. */
class ReplyOverdueBacklogAlertTest extends TestCase
{
    use RefreshDatabase;

    private function late(array $t, int $count): void
    {
        $this->asTenant($t['tenant'], function () use ($t, $count) {
            for ($i = 0; $i < $count; $i++) {
                $lead = Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+9665512'.self::uniqueDigits(5), 'status' => 'contacted', 'assigned_to' => $t['admin']->id]);
                DB::table('leads')->where('id', $lead->id)->update(['interest_level' => 'hot', 'interest_level_changed_at' => now()->subHours(3), 'created_at' => now()->subDay()]);
            }
        });
    }

    private function told(array $t): array
    {
        return DB::table('notifications')->where('notifiable_id', $t['admin']->id)->get()
            ->map(fn ($n) => json_decode($n->data, true))->where('kind', 'reply_overdue_backlog')->values()->all();
    }

    public function test_one_line_with_the_count_of_its_own_workspace_once_per_episode_and_closed_when_answered(): void
    {
        $a = $this->provisionTenant('Backlog A');
        $b = $this->provisionTenant('Backlog B');
        $this->late($a, 2);
        $this->late($b, 0);

        // What the sweeper does at its end, per workspace (the sweep itself dispatches events that need PHP 8.4).
        $sweep = fn (array $t) => $this->asTenant($t['tenant'], fn () => ImportantAlerts::replyOverdueBacklog(LeadCounters::apply(Lead::query(), 'interest_late')->count()));
        $sweep($a);
        $sweep($b);

        $toldA = $this->told($a);
        $this->assertCount(1, $toldA);
        $this->assertStringContainsString('2', $toldA[0]['title']);
        $this->assertSame(2, $this->asTenant($a['tenant'], fn () => LeadCounters::apply(Lead::query(), 'interest_late')->count()));
        $this->assertSame([], $this->told($b), 'the other workspace hears nothing');

        $sweep($a);
        $this->assertCount(1, $this->told($a), 'not repeated inside the cooldown');

        $this->asTenant($a['tenant'], fn () => DB::table('leads')->where('tenant_id', $a['tenant']->id)->update(['last_contact_at' => now()]));
        $sweep($a);
        $this->assertSame(0, $this->asTenant($a['tenant'], fn () => LeadCounters::apply(Lead::query(), 'interest_late')->count()));
        $sweep($a);
        $late = $this->asTenant($a['tenant'], fn () => AlertLedger::isOpen('reply_overdue_backlog'));
        $this->assertFalse($late, 'the episode closes when the list is empty');
    }
}
