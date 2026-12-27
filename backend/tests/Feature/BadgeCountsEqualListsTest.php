<?php

namespace Tests\Feature;

use App\Domain\Notifications\AlertKinds;
use App\Enums\Role;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\User;
use App\Notifications\ImportantNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Every number on a notification chip, the bell, and every inbox chip (late and about-to-be-late included) equals the
 * length of the list it opens, for a manager and for a rep, in two workspaces that hold the same shape of data.
 */
class BadgeCountsEqualListsTest extends TestCase
{
    use RefreshDatabase;

    private function notify(User $user, string $kind, string $severity, bool $read = false): void
    {
        $user->notify(new ImportantNotification($kind, 'عنوان', 'نص', null, null, $severity));

        if ($read) {
            DB::table('notifications')->where('notifiable_id', $user->id)->orderByDesc('created_at')->limit(1)->update(['read_at' => now()]);
        }
    }

    private function say(array $t, string $name, ?int $owner, string $direction, string $channel, int $minutesAgo): void
    {
        $this->asTenant($t['tenant'], function () use ($name, $owner, $direction, $channel, $minutesAgo) {
            $lead = Lead::create(['full_name' => $name, 'phone_normalized' => '+9665512'.self::uniqueDigits(5), 'assigned_to' => $owner, 'status' => 'new']);
            $message = LeadMessage::create(['lead_id' => $lead->id, 'direction' => $direction, 'channel' => $channel, 'body' => 'نص', 'status' => $direction === 'inbound' ? 'received' : 'sent']);
            $message->forceFill(['created_at' => now()->subMinutes($minutesAgo)])->save();
        });
    }

    public function test_notification_chips_and_the_bell_equal_their_lists_per_person_and_workspace(): void
    {
        $a = $this->provisionTenant('Badge A');
        $b = $this->provisionTenant('Badge B');
        $rep = $this->makeUser($a['tenant'], Role::Sales);

        foreach ([[$a['admin'], 3], [$rep, 2], [$b['admin'], 4]] as [$user, $n]) {
            for ($i = 0; $i < $n; $i++) {
                $this->notify($user, ['hot_lead', 'interest_sla_breached', 'customer_reply', 'provider_disconnected'][$i % 4], $i % 2 ? 'critical' : 'warning');
            }
            $this->notify($user, 'hot_lead', 'critical', read: true);
        }

        foreach ([$a['admin'], $rep, $b['admin']] as $user) {
            $page = $this->actingAs($user)->getJson('/api/v1/notifications?per_page=50')->assertOk()->json('data');
            $unread = $this->actingAs($user)->getJson('/api/v1/notifications?per_page=50&read=unread')->json('data.meta.total');
            $this->assertSame($page['unread_count'], $unread, 'the bell is the unread list');

            foreach ($page['counts']['severity'] as $severity => $count) {
                $this->assertSame($count, $this->actingAs($user)->getJson("/api/v1/notifications?per_page=50&read=unread&severity={$severity}")->json('data.meta.total'), "severity {$severity}");
            }
            foreach ($page['counts']['category'] as $category => $count) {
                if (! in_array($category, AlertKinds::CATEGORIES, true)) {
                    continue;
                }
                $this->assertSame($count, $this->actingAs($user)->getJson("/api/v1/notifications?per_page=50&read=unread&category={$category}")->json('data.meta.total'), "category {$category}");
            }
            $this->assertSame($page['unread_count'], array_sum($page['counts']['severity']), 'the severity chips add up to the bell');
        }
    }

    public function test_every_inbox_chip_equals_its_list_for_a_manager_and_a_rep_in_two_workspaces(): void
    {
        $a = $this->provisionTenant('Inbox Badge A');
        $b = $this->provisionTenant('Inbox Badge B');
        $rep = $this->makeUser($a['tenant'], Role::Sales);

        foreach ([[$a, $rep->id], [$b, $b['admin']->id]] as [$t, $owner]) {
            $this->say($t, 'متأخر واتساب', $owner, 'inbound', 'whatsapp', 600);
            $this->say($t, 'قارب التأخر', $owner, 'inbound', 'whatsapp', 12);
            $this->say($t, 'بريد جديد', null, 'inbound', 'email', 1);
            $this->say($t, 'ردّ عليه', $owner, 'outbound', 'whatsapp', 30);
        }
        $this->say($a, 'لمدير فقط', $a['admin']->id, 'inbound', 'whatsapp', 900);

        $rows = ['show' => ['all', 'awaiting', 'soon', 'late', 'unread'], 'where' => ['open', 'snoozed', 'closed'], 'channel' => ['all', 'whatsapp', 'email'], 'who' => ['all', 'mine', 'unassigned']];

        foreach ([$a['admin'], $rep, $b['admin']] as $user) {
            $counts = $this->actingAs($user)->getJson('/api/v1/inbox/counts')->assertOk()->json('data');

            foreach ($rows as $row => $keys) {
                foreach ($keys as $key) {
                    $query = match (true) {
                        $row === 'where' => $key === 'open' ? '' : "state={$key}",
                        $key === 'all' => '',
                        $row === 'channel' => "channel={$key}",
                        default => "{$key}=1",
                    };
                    $this->assertSame($counts[$row][$key], (int) $this->actingAs($user)->getJson('/api/v1/inbox?per_page=100&'.$query)->assertOk()->json('meta.total'), "{$user->email} / {$row}:{$key}");
                }
            }
        }

        // The rep never counts what is not theirs.
        $this->assertSame(0, $this->actingAs($rep)->getJson('/api/v1/inbox/counts')->json('data.who.unassigned') - $this->actingAs($rep)->getJson('/api/v1/inbox?unassigned=1&per_page=100')->json('meta.total'));
    }
}
