<?php

namespace Tests\Feature;

use App\Domain\Notifications\AlertGate;
use App\Domain\Notifications\AlertKinds;
use App\Domain\Notifications\NotificationPrefs;
use App\Domain\Notifications\NotificationTemplates;
use App\Enums\Role;
use App\Models\User;
use App\Notifications\Channels\ProviderMailChannel;
use App\Notifications\Channels\TenantDatabaseChannel;
use App\Notifications\ImportantNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A person's channel switches hold for every kind of alert the product has (not one sample), each person's choices
 * are their own across workspaces, and an alert keyed once is told once per workspace.
 */
class NotificationPrefsEveryKindTest extends TestCase
{
    use RefreshDatabase;

    private function via(User $user, string $kind): array
    {
        return (new ImportantNotification($kind, 't', 'b', null, null, 'critical'))->via($user->fresh());
    }

    public function test_switching_a_channel_off_for_a_category_stops_it_for_every_kind_in_that_category_and_only_for_that_person(): void
    {
        $a = $this->provisionTenant('Prefs A');
        $b = $this->provisionTenant('Prefs B');
        $mine = $this->makeUser($a['tenant'], Role::Manager);
        $theirs = $this->makeUser($b['tenant'], Role::Manager);

        $kinds = collect(NotificationTemplates::TEMPLATES)->pluck('kind')->unique()->filter(fn ($k) => AlertKinds::categoryOf($k) !== null)->values();
        $this->assertGreaterThan(15, $kinds->count(), 'the sweep must see every kind');

        foreach (AlertKinds::CATEGORIES as $category) {
            NotificationPrefs::save($mine, ['channels' => [$category => ['in_app' => false, 'email' => false]]]);
        }

        foreach ($kinds as $kind) {
            $this->assertNotContains(TenantDatabaseChannel::class, $this->via($mine, $kind), "{$kind} still reaches the bell");
            $this->assertNotContains(ProviderMailChannel::class, $this->via($mine, $kind), "{$kind} still reaches the inbox");
            // The same kind for a person in another workspace keeps its defaults.
            $this->assertContains(TenantDatabaseChannel::class, $this->via($theirs, $kind), "{$kind}: another workspace's person lost the bell");
        }
    }

    public function test_one_switch_stops_only_its_own_channel_for_each_kind(): void
    {
        $t = $this->provisionTenant('Prefs C');
        $rep = $this->makeUser($t['tenant'], Role::Manager);

        foreach (AlertKinds::CATEGORIES as $category) {
            NotificationPrefs::save($rep, ['channels' => [$category => ['in_app' => false]]]);
        }
        foreach (collect(NotificationTemplates::TEMPLATES)->pluck('kind')->unique()->filter(fn ($k) => AlertKinds::categoryOf($k) !== null) as $kind) {
            // By design a kind meant for the daily or weekly email stays recorded: the summary is built from those records.
            $forSummary = in_array(NotificationPrefs::modeFor($rep->fresh(), (string) AlertKinds::categoryOf($kind)), ['daily', 'weekly'], true);
            $forSummary
                ? $this->assertContains(TenantDatabaseChannel::class, $this->via($rep, $kind), "{$kind}: the summary would lose its records")
                : $this->assertNotContains(TenantDatabaseChannel::class, $this->via($rep, $kind), "{$kind}: bell off is ignored");
        }
    }

    public function test_an_alert_key_is_told_once_per_workspace_and_a_second_workspace_is_independent(): void
    {
        $a = $this->provisionTenant('Gate A');
        $b = $this->provisionTenant('Gate B');

        $once = fn (array $t, string $key) => $this->asTenant($t['tenant'], fn () => AlertGate::once($key));

        $this->assertTrue($once($a, 'reservation_intent:77'));
        $this->assertFalse($once($a, 'reservation_intent:77'), 'a critical alert is not repeated');
        $this->assertTrue($once($b, 'reservation_intent:77'), 'the other workspace has its own gate');
    }
}
