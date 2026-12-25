<?php

namespace Tests\Feature;

use App\Domain\Notifications\NotificationPrefs;
use App\Domain\Notifications\StaffWhatsapp;
use App\Enums\LeadStatus;
use App\Enums\Role;
use App\Models\Lead;
use App\Models\Project;
use App\Models\User;
use App\Notifications\Channels\ProviderMailChannel;
use App\Notifications\Channels\TenantDatabaseChannel;
use App\Notifications\ImportantNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The notification centre: paging and filtering the person's own notifications, marking them read and unread, and the
 * "not now" pause and quiet hours that hold emails back on the server. Another person's or another workspace's
 * notifications are never read, counted or changed here.
 */
class NotificationCentreTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    private User $rep;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = $this->provisionTenant('Centre Co');
        $this->t['tenant']->settings->forceFill(['timezone' => 'Asia/Riyadh'])->save();
        $this->rep = $this->makeUser($this->t['tenant'], Role::Sales);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function note(User $to, string $kind, string $severity, string $title, bool $read = false, ?string $at = null): DatabaseNotification
    {
        $n = DatabaseNotification::create([
            'id' => (string) Str::uuid(), 'tenant_id' => $to->tenant_id, 'type' => 'important',
            'notifiable_type' => $to->getMorphClass(), 'notifiable_id' => $to->getKey(),
            'data' => ['type' => 'important', 'kind' => $kind, 'severity' => $severity, 'title' => $title, 'body' => 'نص '.$title],
            'read_at' => $read ? now() : null,
        ]);
        if ($at) {
            $n->forceFill(['created_at' => $at, 'updated_at' => $at])->save();
        }

        return $n;
    }

    private function list(string $query = ''): array
    {
        return $this->actingAs($this->rep)->getJson('/api/v1/notifications'.$query)->assertOk()->json('data');
    }

    public function test_the_centre_filters_by_read_state_severity_category_and_search(): void
    {
        $this->note($this->rep, 'hot_lead', 'critical', 'عميل جاهز');
        $this->note($this->rep, 'sla_breach', 'warning', 'تأخر الرد', true);
        $this->note($this->rep, 'sla_breach', 'critical', 'تأخر حرج');
        $this->note($this->rep, 'new_lead', 'info', 'عميل جديد');

        $this->assertCount(4, $this->list()['notifications']);
        $this->assertCount(3, $this->list('?read=unread')['notifications']);
        $this->assertCount(1, $this->list('?read=read')['notifications']);
        $this->assertCount(2, $this->list('?severity=critical')['notifications']);
        $this->assertCount(1, $this->list('?severity=info')['notifications']);
        // "sla_breach" is a category; its kinds are interest_sla_breached and friends, so filter by a real kind too.
        $this->assertCount(1, $this->list('?category=hot_lead')['notifications']);
        $this->assertCount(1, $this->list('?q='.urlencode('تأخر حرج'))['notifications']);
        $this->assertSame([], $this->list('?q=%25')['notifications'], 'a percent sign is text, not a wildcard');
        $this->actingAs($this->rep)->getJson('/api/v1/notifications?severity=nope')->assertStatus(422);

        $counts = $this->list()['counts'];
        $this->assertSame(2, $counts['severity']['critical']);
        $this->assertSame(1, $counts['severity']['info']);
    }

    public function test_it_pages_and_says_whether_there_is_more(): void
    {
        foreach (range(1, 5) as $i) {
            $this->note($this->rep, 'hot_lead', 'warning', "n$i", false, now()->subMinutes($i)->toDateTimeString());
        }

        $first = $this->list('?per_page=2&page=1');
        $this->assertSame(['n1', 'n2'], array_column(array_column($first['notifications'], 'data'), 'title'));
        $this->assertTrue($first['meta']['has_more']);
        $this->assertSame(5, $first['meta']['total']);

        $last = $this->list('?per_page=2&page=3');
        $this->assertSame(['n5'], array_column(array_column($last['notifications'], 'data'), 'title'));
        $this->assertFalse($last['meta']['has_more']);
    }

    public function test_read_unread_and_read_all_apply_to_what_the_person_filtered(): void
    {
        $a = $this->note($this->rep, 'hot_lead', 'critical', 'a');
        $b = $this->note($this->rep, 'new_lead', 'info', 'b');

        $this->actingAs($this->rep)->postJson("/api/v1/notifications/{$a->id}/read")->assertOk();
        $this->assertNotNull($a->fresh()->read_at);
        $this->actingAs($this->rep)->postJson("/api/v1/notifications/{$a->id}/unread")->assertOk();
        $this->assertNull($a->fresh()->read_at);

        // Only the critical ones were on screen when "mark all read" was pressed.
        $this->actingAs($this->rep)->postJson('/api/v1/notifications/read-all', ['severity' => 'critical'])->assertOk();
        $this->assertNotNull($a->fresh()->read_at);
        $this->assertNull($b->fresh()->read_at);

        $this->actingAs($this->rep)->postJson('/api/v1/notifications/read-all')->assertOk();
        $this->assertNotNull($b->fresh()->read_at);
    }

    /** Tenant isolation: another person in the workspace and a person in another workspace are untouchable. */
    public function test_nobody_reads_counts_or_changes_somebody_elses_notifications(): void
    {
        $colleague = $this->makeUser($this->t['tenant'], Role::Sales);
        $other = $this->provisionTenant('Other Co');
        $stranger = $this->makeUser($other['tenant'], Role::Sales);

        $mine = $this->note($this->rep, 'hot_lead', 'critical', 'mine');
        $theirs = $this->note($colleague, 'hot_lead', 'critical', 'colleague');
        $foreign = $this->note($stranger, 'hot_lead', 'critical', 'stranger');

        $list = $this->list();
        $this->assertSame(['mine'], array_column(array_column($list['notifications'], 'data'), 'title'));
        $this->assertSame(1, $list['unread_count']);
        $this->assertSame(1, $list['meta']['total']);
        $this->assertSame(1, $list['counts']['severity']['critical']);

        foreach ([$theirs, $foreign] as $notification) {
            $this->actingAs($this->rep)->postJson("/api/v1/notifications/{$notification->id}/read")->assertNotFound();
            $this->actingAs($this->rep)->postJson("/api/v1/notifications/{$notification->id}/unread")->assertNotFound();
        }

        $this->actingAs($this->rep)->postJson('/api/v1/notifications/read-all')->assertOk();
        $this->assertNotNull($mine->fresh()->read_at);
        $this->assertNull($theirs->fresh()->read_at);
        $this->assertNull($foreign->fresh()->read_at);
    }

    public function test_a_pause_holds_emails_back_but_never_the_bell_or_a_critical_alert(): void
    {
        $ordinary = fn () => (new ImportantNotification('hot_lead', 't', 'b', null, null, 'warning'))->via($this->rep->fresh());
        $critical = fn () => (new ImportantNotification('hot_lead', 't', 'b', null, null, 'critical'))->via($this->rep->fresh());

        $this->assertContains(ProviderMailChannel::class, $ordinary());

        $this->actingAs($this->rep)->patchJson('/api/v1/auth/notification-preferences', ['snooze' => '1h'])
            ->assertOk()->assertJsonPath('data.snoozes.0', '1h');
        $this->assertNotNull(NotificationPrefs::snoozedUntil($this->rep->fresh()));
        $this->assertNotNull($this->actingAs($this->rep)->getJson('/api/v1/auth/notification-preferences')->json('data.snooze_until'));

        $this->assertContains(TenantDatabaseChannel::class, $ordinary());
        $this->assertNotContains(ProviderMailChannel::class, $ordinary());
        $this->assertContains(ProviderMailChannel::class, $critical());

        // It ends by itself, and on request.
        Carbon::setTestNow(now()->addHours(2));
        $this->assertContains(ProviderMailChannel::class, $ordinary());
        Carbon::setTestNow();
        $this->actingAs($this->rep)->patchJson('/api/v1/auth/notification-preferences', ['snooze' => 'off'])->assertOk()->assertJsonPath('data.snooze_until', null);
        $this->assertContains(ProviderMailChannel::class, $ordinary());
        $this->actingAs($this->rep)->patchJson('/api/v1/auth/notification-preferences', ['snooze' => 'forever'])->assertStatus(422);
    }

    public function test_quiet_hours_delay_the_email_until_they_end_and_a_critical_one_goes_through(): void
    {
        // 23:00 in Riyadh is 20:00 UTC.
        Carbon::setTestNow(Carbon::parse('2026-12-23 20:00:00', 'UTC'));
        StaffWhatsapp::save($this->rep, ['quiet' => ['enabled' => true, 'start' => '22:00', 'end' => '07:00']]);

        $delay = (new ImportantNotification('hot_lead', 't', 'b', null, null, 'warning'))->withDelay($this->rep->fresh());
        $this->assertArrayHasKey(ProviderMailChannel::class, $delay);
        $this->assertSame('2026-12-24 04:00:00', $delay[ProviderMailChannel::class]->utc()->format('Y-m-d H:i:s'));

        $this->assertSame([], (new ImportantNotification('hot_lead', 't', 'b', null, null, 'critical'))->withDelay($this->rep->fresh()));

        // The quiet window is the person's own, so changing it over the API changes what the server does.
        $this->actingAs($this->rep)->patchJson('/api/v1/auth/notification-preferences', ['whatsapp' => ['quiet' => ['enabled' => false]]])->assertOk();
        $this->assertSame([], (new ImportantNotification('hot_lead', 't', 'b', null, null, 'warning'))->withDelay($this->rep->fresh()));
    }

    private function noteAboutLead(User $to, string $leadUuid, string $title): DatabaseNotification
    {
        $n = $this->note($to, 'new_lead', 'warning', $title);
        $n->forceFill(['data' => array_merge($n->data, ['lead_id' => $leadUuid])])->save();

        return $n;
    }

    private function leadIn(array $t, string $projectName): array
    {
        return $this->asTenant($t['tenant'], function () use ($projectName) {
            $project = Project::create(['name' => $projectName]);
            $lead = Lead::create([
                'full_name' => 'عميل تجريبي', 'phone' => '0551234567', 'phone_normalized' => '+9665'.self::uniqueDigits(8),
                'email' => self::uniqueDigits(6).'@customer.test', 'status' => LeadStatus::New, 'project_id' => $project->id,
            ]);

            return [$project->uuid, $lead->uuid];
        });
    }

    public function test_a_project_filter_keeps_only_alerts_about_that_projects_leads(): void
    {
        [$p1, $l1] = $this->leadIn($this->t, 'مشروع أ');
        [, $l2] = $this->leadIn($this->t, 'مشروع ب');
        $this->noteAboutLead($this->rep, $l1, 'من أ');
        $this->noteAboutLead($this->rep, $l2, 'من ب');
        $this->note($this->rep, 'sla_breach', 'critical', 'بلا عميل');

        $rows = $this->actingAs($this->rep)->getJson('/api/v1/notifications?project='.$p1)->assertOk()->json('data.notifications');

        $this->assertCount(1, $rows);
        $this->assertSame('من أ', $rows[0]['data']['title']);
    }

    public function test_another_workspaces_project_matches_no_notification(): void
    {
        $other = $this->provisionTenant('Other Co');
        [$foreignProject] = $this->leadIn($other, 'مشروع غريب');
        [, $mine] = $this->leadIn($this->t, 'مشروعي');
        $this->noteAboutLead($this->rep, $mine, 'لي');

        $this->assertCount(0, $this->actingAs($this->rep)->getJson('/api/v1/notifications?project='.$foreignProject)->assertOk()->json('data.notifications'));
    }
}
