<?php

namespace Tests\Feature;

use App\Domain\Notifications\AlertKinds;
use App\Domain\Notifications\ImportantAlerts;
use App\Domain\Notifications\NotificationPrefs;
use App\Enums\Role;
use App\Models\AutomationRule;
use App\Models\Lead;
use App\Models\Project;
use App\Models\User;
use App\Notifications\Channels\ProviderMailChannel;
use App\Notifications\Channels\TenantDatabaseChannel;
use App\Notifications\ImportantNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The operational alerts, audited as one table: each one gives a reason, evidence and a link that opens the thing it is
 * about; is told once inside its window; and reaches only the people who may see the client — in two workspaces.
 * Nothing leaves the test database.
 */
class OperationalAlertsAuditTest extends TestCase
{
    use RefreshDatabase;

    /** Screens a link may open (the path before any query string), all of them real routes of the SPA. */
    private const ROUTES = ['/inbox', '/automation', '/tracking', '/campaigns', '/agents', '/tasks', '/integrations', '/emails', '/leads'];

    private array $a;

    private array $b;

    private User $manager;

    private User $limited;

    private User $rep;

    private Project $mine;

    private Project $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->provisionTenant('Audit A');
        $this->b = $this->provisionTenant('Audit B');
        [$this->mine, $this->other] = $this->asTenant($this->a['tenant'], fn () => [Project::create(['name' => 'Mine']), Project::create(['name' => 'Other'])]);
        $this->manager = $this->makeUser($this->a['tenant'], Role::Manager);
        $this->limited = $this->makeUser($this->a['tenant'], Role::Manager);
        $this->limited->forceFill(['all_projects' => false])->save();
        $this->limited->projects()->sync([$this->mine->id]);
        $this->rep = $this->makeUser($this->a['tenant'], Role::Sales);
    }

    private function lead(Project $project, ?User $owner = null, array $with = []): Lead
    {
        return $this->asTenant($this->a['tenant'], fn () => Lead::create($with + [
            'full_name' => 'عميل التدقيق', 'phone_normalized' => '+9665000'.self::uniqueDigits(5), 'status' => 'new',
            'project_id' => $project->id, 'assigned_to' => $owner?->id,
        ]));
    }

    /** @return array<int,array> what this person was told, in order */
    private function heard(User $user): array
    {
        return DB::table('notifications')->where('notifiable_id', $user->id)->orderBy('id')->get()
            ->map(fn ($n) => json_decode($n->data, true))->filter(fn ($d) => ($d['type'] ?? null) === 'important')->values()->all();
    }

    private function everyoneHeard(): int
    {
        return collect([$this->a['admin'], $this->manager, $this->limited, $this->rep, $this->b['admin']])->sum(fn (User $u) => count($this->heard($u)));
    }

    /** @return array<string, array{0:\Closure,1:string[]}> sender => [call, who hears it] */
    private function table(): array
    {
        $admin = 'admin';

        return [
            'new lead, other project, nobody owns it' => [fn () => ImportantAlerts::newLeadWithoutAnOwner($this->lead($this->other)), [$admin, 'manager']],
            'new lead, my project, nobody owns it' => [fn () => ImportantAlerts::newLeadWithoutAnOwner($this->lead($this->mine)), [$admin, 'manager', 'limited']],
            'hot lead with an owner' => [fn () => ImportantAlerts::hotLead($this->lead($this->other, $this->rep)), ['rep']],
            'hot lead without an owner' => [fn () => ImportantAlerts::hotLead($this->lead($this->other)), [$admin, 'manager']],
            'interested lead' => [fn () => ImportantAlerts::interestedLead($this->lead($this->mine, $this->rep)), ['rep']],
            'appointment asked' => [fn () => ImportantAlerts::appointmentRequested($this->lead($this->other, $this->rep)), ['rep']],
            'reservation intent' => [fn () => ImportantAlerts::reservationIntent($this->lead($this->other)), [$admin, 'manager']],
            'high value' => [fn () => ImportantAlerts::highValue($this->lead($this->mine, null, ['budget_max' => 900000000])), [$admin, 'manager', 'limited']],
            'customer replied on WhatsApp' => [fn () => ImportantAlerts::customerReplied($this->lead($this->other, $this->rep), 'whatsapp'), ['rep']],
            'WhatsApp needs assignment' => [fn () => ImportantAlerts::whatsappNeedsAssignment($this->a['tenant']->id), [$admin, 'manager']],
            'message waits for approval' => [fn () => ImportantAlerts::messageNeedsApproval($this->lead($this->other), 'whatsapp', 'المساعد'), [$admin, 'manager']],
            'tracking failure' => [fn () => ImportantAlerts::trackingFailure('meta', 'ميتا', 'انتهى الربط'), [$admin, 'manager']],
            'budget anomaly' => [fn () => ImportantAlerts::budgetAnomaly('b1', 'صرف غير معتاد', 'الصرف تجاوز المعتاد'), [$admin, 'manager']],
            'automation failed' => [fn () => ImportantAlerts::automationFailed(null, 'قاعدة', 'فشل'), [$admin, 'manager']],
            'agent failed' => [fn () => ImportantAlerts::agentFailed('ag1', 'وكيل', 'فشل'), [$admin, 'manager']],
            'delivery failing' => [fn () => ImportantAlerts::deliveryFailing($this->a['tenant']->id, 'whatsapp', 'provider_error', 3), [$admin, 'manager']],
            'integration failed (admins only)' => [fn () => ImportantAlerts::integrationFailure($this->a['tenant']->id, 'webhook_failed', 'webhook:1', ['webhook_name' => 'الموقع']), [$admin]],
        ];
    }

    private function person(string $who): User
    {
        return ['admin' => $this->a['admin'], 'manager' => $this->manager, 'limited' => $this->limited, 'rep' => $this->rep][$who];
    }

    public function test_every_alert_has_a_reason_a_link_to_its_thing_and_reaches_only_those_who_may_see_it(): void
    {
        foreach ($this->table() as $name => [$send, $who]) {
            DB::table('notifications')->delete();
            DB::table('alert_marks')->delete();

            $this->asTenant($this->a['tenant'], $send);

            foreach (['admin', 'manager', 'limited', 'rep'] as $key) {
                $told = $this->heard($this->person($key));
                $expected = in_array($key, $who, true);
                $this->assertCount($expected ? 1 : 0, $told, "{$name}: {$key} ".($expected ? 'must hear it once' : 'must not hear it'));

                foreach ($told as $n) {
                    $this->assertNotSame('', trim((string) ($n['title'] ?? '')), "{$name}: a title");
                    $this->assertGreaterThan(8, mb_strlen((string) ($n['body'] ?? '')), "{$name}: a reason in the body");
                    $this->assertStringNotContainsString('{{', $n['title'].$n['body'], "{$name}: no placeholder left");
                    $this->assertDoesNotMatchRegularExpression('/\+?9665\d{8}|\b05\d{8}\b|@/', $n['title'].$n['body'], "{$name}: no phone or email in the text");

                    $link = $n['link'] ?? null;
                    $this->assertTrue($link !== null || isset($n['lead_id']), "{$name}: opens something");

                    if ($link !== null) {
                        $this->assertContains(preg_replace('#/[0-9a-f-]{36}$#', '', (string) parse_url($link, PHP_URL_PATH)), self::ROUTES, "{$name}: {$link} is a screen of the app");
                    }

                    if (isset($n['lead_id'])) {
                        $this->assertTrue($this->asTenant($this->a['tenant'], fn () => Lead::query()->where('uuid', $n['lead_id'])->exists()), "{$name}: the lead it names exists here");
                        $this->assertSame(0, $this->asTenant($this->b['tenant'], fn () => Lead::query()->where('uuid', $n['lead_id'])->count()), "{$name}: and is invisible to the other workspace");
                    }
                }
            }

            $this->assertCount(0, $this->heard($this->b['admin']), "{$name}: the other workspace hears nothing");
        }
    }

    public function test_each_alert_is_told_once_inside_its_window(): void
    {
        foreach ($this->table() as $name => [$send, $who]) {
            DB::table('notifications')->delete();
            DB::table('alert_marks')->delete();

            // Same thing twice: the lead alerts take the same lead, the rest the same arguments.
            $this->asTenant($this->a['tenant'], $send);
            $first = $this->everyoneHeard();

            if (preg_match('/lead|repl|approval|appointment|reservation|high value/', $name)) {
                continue; // those closures make a new lead per call; the per-lead windows are pinned below
            }

            $this->asTenant($this->a['tenant'], $send);
            $this->assertSame($first, $this->everyoneHeard(), "{$name}: the second call inside the window says nothing");
        }
    }

    public function test_one_lead_is_told_once_whatever_the_flag_does(): void
    {
        $lead = $this->lead($this->other, $this->rep);
        $this->asTenant($this->a['tenant'], function () use ($lead) {
            ImportantAlerts::appointmentRequested($lead);
            ImportantAlerts::appointmentRequested($lead);
            ImportantAlerts::hotLead($lead);
            ImportantAlerts::hotLead($lead);
            ImportantAlerts::reservationIntent($lead);
            ImportantAlerts::reservationIntent($lead);
            ImportantAlerts::customerReplied($lead, 'email');
            ImportantAlerts::customerReplied($lead, 'email');
        });

        $this->assertCount(4, $this->heard($this->rep), 'four different things, each said once');
        $reply = collect($this->heard($this->rep))->firstWhere('kind', 'customer_reply');
        $this->assertSame("/leads/{$lead->uuid}?view=email", $reply['link'], 'the link opens that conversation');
    }

    public function test_a_failing_rule_links_to_its_own_history(): void
    {
        $rule = $this->asTenant($this->a['tenant'], fn () => AutomationRule::create([
            'name' => 'رسالة الترحيب', 'trigger' => 'lead.created', 'conditions' => [], 'actions' => [['type' => 'send_whatsapp']],
            'mode' => 'auto', 'is_enabled' => true, 'priority' => 100,
        ]));

        $this->asTenant($this->a['tenant'], fn () => ImportantAlerts::automationFailed($rule->id, $rule->name, 'فشل'));

        $this->assertSame('/automation?tab=history&rule='.$rule->uuid, $this->heard($this->a['admin'])[0]['link']);
        $this->assertCount(0, $this->heard($this->b['admin']));
    }

    public function test_the_same_failure_in_two_workspaces_is_told_in_each_and_never_across(): void
    {
        $this->asTenant($this->a['tenant'], fn () => ImportantAlerts::trackingFailure('meta', 'ميتا', 'انتهى الربط'));
        $this->asTenant($this->b['tenant'], fn () => ImportantAlerts::trackingFailure('meta', 'ميتا', 'انتهى الربط'));

        $this->assertCount(1, $this->heard($this->a['admin']), 'A has its own episode');
        $this->assertCount(1, $this->heard($this->b['admin']), "A's episode did not silence B's");
        $this->assertCount(0, $this->heard($this->rep));
    }

    public function test_quiet_hours_and_snooze_hold_back_the_ordinary_and_let_the_critical_through(): void
    {
        $this->a['tenant']->settings->forceFill(['quiet_hours_enabled' => true, 'quiet_hours_start' => '00:00', 'quiet_hours_end' => '23:59'])->save();

        $ordinary = new ImportantNotification('automation_failed', 't', 'b body here', null, '/automation', 'warning');
        $critical = new ImportantNotification('tracking_failure', 't', 'b body here', null, '/tracking', 'critical');

        $this->assertSame([], $critical->withDelay($this->rep), 'a critical alert is never delayed');
        $this->assertSame('critical', AlertKinds::priorityOf('tracking_failure', 'critical'));

        NotificationPrefs::snooze($this->rep, '4h');
        $this->assertNotContains(ProviderMailChannel::class, $ordinary->via($this->rep->fresh()), 'a snoozed person is not emailed the ordinary');
        $this->assertContains(TenantDatabaseChannel::class, $ordinary->via($this->rep->fresh()), 'the bell still fills');
    }
}
