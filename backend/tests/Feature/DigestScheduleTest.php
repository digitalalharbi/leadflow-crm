<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\EmailDelivery;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The scheduler's promises, per workspace: each summary goes once per window to each person, at eight where THAT
 * workspace is (two workspaces, two clocks), a re-run of the hour sends nothing, and nobody outside the company or
 * outside a lead's visibility is told about that lead.
 */
class DigestScheduleTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function mails(array $t): Collection
    {
        return EmailDelivery::withoutGlobalScopes()->where('tenant_id', $t['tenant']->id)->where('kind', 'like', 'digest.%')->get();
    }

    private function sendDigests(array $t): void
    {
        Artisan::call('leadflow:send-digests', ['--tenant' => $t['tenant']->slug]);
    }

    public function test_each_workspace_is_sent_at_its_own_eight_and_a_rerun_of_the_window_sends_nothing(): void
    {
        $riyadh = $this->provisionTenant('Sched Riyadh');
        $dubai = $this->provisionTenant('Sched Dubai');
        $riyadh['tenant']->settings->forceFill(['timezone' => 'Asia/Riyadh'])->save();
        $dubai['tenant']->settings->forceFill(['timezone' => 'Asia/Dubai'])->save();

        // 05:00 UTC is 08:00 in Riyadh and 09:00 in Dubai.
        Carbon::setTestNow(Carbon::parse('2026-11-01 05:00:00', 'UTC'));
        $this->sendDigests($riyadh);
        $this->sendDigests($dubai);
        $this->assertGreaterThan(0, $this->mails($riyadh)->count());
        $this->assertCount(0, $this->mails($dubai), 'Dubai is at nine: not its hour');

        // The same hour again, and a manual run on top: still one summary of each kind per person.
        $before = $this->mails($riyadh)->count();
        $this->sendDigests($riyadh);
        Artisan::call('leadflow:send-digests', ['--tenant' => $riyadh['tenant']->slug, '--now' => true]);
        $this->assertSame($before, $this->mails($riyadh)->count(), 'a re-run sends nothing twice');
        $keys = $this->mails($riyadh)->map(fn (EmailDelivery $d) => $d->to_email.'|'.$d->kind);
        $this->assertSame($keys->count(), $keys->unique()->count(), 'one per person per summary');

        // An hour earlier it is Dubai\'s eight.
        Carbon::setTestNow(Carbon::parse('2026-11-01 04:00:00', 'UTC'));
        $this->sendDigests($dubai);
        $this->assertGreaterThan(0, $this->mails($dubai)->count());
        $this->assertSame($before, $this->mails($riyadh)->count(), 'Riyadh is untouched by Dubai\'s run');
    }

    public function test_nobody_outside_the_company_is_sent_and_a_rep_is_not_told_the_names_of_leads_that_are_not_theirs(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-02 05:00:00', 'UTC'));
        $t = $this->provisionTenant('Sched Names');
        $other = $this->provisionTenant('Sched Other');
        $t['tenant']->settings->forceFill(['timezone' => 'Asia/Riyadh'])->save();
        $rep = $this->makeUser($t['tenant'], Role::Sales);
        $colleague = $this->makeUser($t['tenant'], Role::Sales);
        $client = $this->makeUser($t['tenant'], Role::ClientViewer);

        $late = function (string $name, int $owner) use ($t) {
            $this->asTenant($t['tenant'], function () use ($name, $owner) {
                $lead = Lead::create(['full_name' => $name, 'phone_normalized' => '+9665512'.self::uniqueDigits(5), 'status' => 'contacted', 'assigned_to' => $owner]);
                DB::table('leads')->where('id', $lead->id)->update(['interest_level' => 'hot', 'interest_level_changed_at' => now()->subHours(4), 'created_at' => now()->subDay()]);
            });
        };
        $late('عميل المندوب الاول', $rep->id);
        $late('عميل الزميل الثاني', $colleague->id);
        $this->asTenant($other['tenant'], fn () => Lead::create(['full_name' => 'عميل مساحة أخرى', 'phone_normalized' => '+9665512'.self::uniqueDigits(5), 'status' => 'new']));

        $this->sendDigests($t);

        $to = $this->mails($t)->pluck('to_email');
        $this->assertNotContains($client->email, $to->all(), 'somebody outside the company gets no summary');

        $body = fn (string $email) => $this->mails($t)->where('to_email', $email)->map(fn (EmailDelivery $d) => $d->makeVisible('html')->html)->implode(' ');
        $repText = $body($rep->email);
        $this->assertStringContainsString('عميل المندوب الاول', $repText);
        $this->assertStringNotContainsString('عميل الزميل الثاني', $repText, 'a rep is told only of leads they may open');
        $this->assertStringNotContainsString('عميل مساحة أخرى', $repText);

        $adminText = $body($t['admin']->email);
        $this->assertStringContainsString('عميل الزميل الثاني', $adminText, 'whoever may open them is told');
    }
}
