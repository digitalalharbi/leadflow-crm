<?php

namespace Tests\Feature;

use App\Domain\Insights\OperationalSignals;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** A detected operational signal is told once per episode through the ledger, in each workspace on its own. */
class OperationalSignalsAlertOnceTest extends TestCase
{
    use RefreshDatabase;

    private function waiting(array $t, int $n): void
    {
        $this->asTenant($t['tenant'], function () use ($n) {
            for ($i = 0; $i < $n; $i++) {
                $l = Lead::create(['full_name' => "ع {$i}", 'phone_normalized' => '+9665099'.self::uniqueDigits(5), 'status' => 'new']);
                DB::table('leads')->where('id', $l->id)->update(['created_at' => now()->subDays(2)->setTime(12, 0)]);
            }
        });
    }

    private function sweep(array $t): array
    {
        return $this->asTenant($t['tenant'], function () {
            $svc = app(OperationalSignals::class);

            return array_column($svc->tell($svc->detect()), 'kind');
        });
    }

    public function test_a_lasting_signal_is_told_once_and_again_only_after_it_went_away_and_came_back(): void
    {
        $a = $this->provisionTenant('Once A');
        $this->waiting($a, 6);

        $this->assertSame(['reply_overdue'], $this->sweep($a), 'first sweep tells');
        $this->assertSame([], $this->sweep($a), 'the next sweep, the same problem, stays quiet');
        $this->assertSame([], $this->sweep($a));

        $this->asTenant($a['tenant'], fn () => Lead::query()->update(['first_contact_at' => now(), 'status' => 'contacted']));
        $this->assertSame([], $this->sweep($a), 'gone: nothing to tell');

        $this->asTenant($a['tenant'], fn () => Lead::query()->update(['first_contact_at' => null, 'status' => 'new']));
        $this->assertSame(['reply_overdue'], $this->sweep($a), 'its return is news again');
    }

    public function test_two_workspaces_are_told_each_on_its_own_and_never_one_for_the_other(): void
    {
        $a = $this->provisionTenant('Once A');
        $b = $this->provisionTenant('Once B');
        $this->waiting($a, 6);
        $this->waiting($b, 6);

        $this->assertSame(['reply_overdue'], $this->sweep($a));
        $this->assertSame(['reply_overdue'], $this->sweep($b), 'A having been told does not silence B');
        $this->assertSame([], $this->sweep($a));
        $this->assertSame([], $this->sweep($b));

        $this->assertSame(1, DB::table('alert_marks')->where('tenant_id', $a['tenant']->id)->where('key', 'like', 'al:opsig:reply_overdue%:open')->count());
        $this->assertSame(1, DB::table('alert_marks')->where('tenant_id', $b['tenant']->id)->where('key', 'like', 'al:opsig:reply_overdue%:open')->count());
    }
}
