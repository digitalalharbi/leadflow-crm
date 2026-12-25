<?php

namespace Tests\Feature;

use App\Domain\Mail\DnsLookup;
use App\Domain\Messaging\DeliveryWatch;
use App\Enums\Role;
use App\Models\Integration;
use App\Models\Lead;
use App\Models\LeadMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Delivery health: the board's bounced / opted-out figures and the leads behind them, the sender-domain check, the
 * safe test send and the one-alert-per-cause rule.
 *
 * Tenant isolation: `test_one_workspace_never_sees_another_workspaces_failures_leads_or_alerts`.
 * Nothing here reaches a real provider or a real resolver: Http is refused and DNS is a fake bound in the container.
 */
class DeliveryHealthTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->a = $this->provisionTenant('Health A');
        $this->b = $this->provisionTenant('Health B');
    }

    private function lead(array $t, array $attributes = []): Lead
    {
        return $this->asTenant($t['tenant'], fn () => Lead::create(array_merge([
            'full_name' => 'عميل '.self::uniqueDigits(3), 'phone' => '0551234567', 'phone_normalized' => '+9665512'.self::uniqueDigits(5),
            'email' => 'c'.self::uniqueDigits(6).'@example.com', 'status' => 'contacted', 'assigned_to' => $t['admin']->id,
        ], $attributes)));
    }

    private function failed(array $t, Lead $lead, string $channel, string $code, string $reason, array $extra = []): LeadMessage
    {
        return $this->asTenant($t['tenant'], fn () => LeadMessage::create(array_merge([
            'lead_id' => $lead->id, 'direction' => 'outbound', 'channel' => $channel, 'provider' => $channel === 'email' ? 'platform' : 'whatsapp_cloud',
            'message_type' => 'text', 'body' => 'x', 'status' => 'failed', 'failed_at' => now(), 'failure_code' => $code, 'failure_reason' => $reason,
        ], $extra)));
    }

    private function fakeDns(array $records): void
    {
        $this->app->instance(DnsLookup::class, new class($records) extends DnsLookup
        {
            public function __construct(private array $records) {}

            public function __invoke(string $host, int $type): array
            {
                return $this->records[$host][$type] ?? [];
            }
        });
    }

    private function ownMail(array $t, string $from): void
    {
        $this->asTenant($t['tenant'], fn () => Integration::create([
            'provider' => 'email', 'name' => 'Mail', 'status' => Integration::CONNECTED, 'is_active' => true,
            'config' => ['host' => 'smtp.example.test', 'port' => 587, 'username' => 'u', 'encryption' => 'tls', 'from_address' => $from, 'from_name' => 'X'],
            'credentials' => ['password' => 'p'],
        ]));
    }

    // ------------------------------------------------------------- the board

    public function test_the_board_counts_bounces_and_opt_outs_and_shows_a_dash_where_a_channel_has_no_such_signal(): void
    {
        $bad = $this->lead($this->a);
        $this->failed($this->a, $bad, 'email', 'bounced', 'User unknown');
        $this->asTenant($this->a['tenant'], fn () => Lead::query()->whereKey($bad->id)->update(['email_opt_out_at' => now()]));

        $board = $this->actingAs($this->a['admin'])->getJson('/api/v1/messaging/delivery?days=7')->assertOk()->json('data.channels');

        $this->assertSame(1, $board['email']['bounced']);
        $this->assertSame(1, $board['email']['opted_out']);
        $this->assertNull($board['whatsapp']['bounced'], 'WhatsApp has no bounce signal: a dash, not a zero');
        $this->assertSame(0, $board['whatsapp']['opted_out']);
    }

    public function test_the_leads_behind_a_reason_and_behind_the_opt_outs_are_listed(): void
    {
        $one = $this->lead($this->a);
        $two = $this->lead($this->a);
        $this->failed($this->a, $one, 'email', 'bounced', 'User unknown');
        $this->failed($this->a, $one, 'email', 'bounced', 'User unknown again');
        $this->failed($this->a, $two, 'whatsapp', '131047', 'Re-engagement message: outside the 24-hour window');
        $this->asTenant($this->a['tenant'], fn () => Lead::query()->whereKey($two->id)->update(['whatsapp_opt_out_at' => now()]));

        $bounced = $this->actingAs($this->a['admin'])->getJson('/api/v1/messaging/delivery/leads?channel=email&group=invalid_number')->assertOk()->json('data.leads');
        $this->assertSame([$one->uuid], array_column($bounced, 'id'), 'one lead once, however many failures');

        $window = $this->actingAs($this->a['admin'])->getJson('/api/v1/messaging/delivery/leads?channel=whatsapp&group=window_closed')->json('data.leads');
        $this->assertSame([$two->uuid], array_column($window, 'id'));

        $out = $this->actingAs($this->a['admin'])->getJson('/api/v1/messaging/delivery/leads?channel=whatsapp&group=opt_out')->json('data.leads');
        $this->assertSame([$two->uuid], array_column($out, 'id'));

        $this->actingAs($this->a['admin'])->getJson('/api/v1/messaging/delivery/leads?channel=email&group=made_up')->assertStatus(422);
    }

    public function test_a_sales_rep_sees_only_their_own_leads_behind_a_reason(): void
    {
        $rep = $this->makeUser($this->a['tenant'], Role::Sales);
        $mine = $this->lead($this->a, ['assigned_to' => $rep->id]);
        $other = $this->lead($this->a);
        $this->failed($this->a, $mine, 'email', 'bounced', 'User unknown');
        $this->failed($this->a, $other, 'email', 'bounced', 'User unknown');

        $seen = $this->actingAs($rep)->getJson('/api/v1/messaging/delivery/leads?channel=email&group=invalid_number')->json('data.leads');

        $this->assertSame([$mine->uuid], array_column($seen, 'id'));
    }

    public function test_one_workspace_never_sees_another_workspaces_failures_leads_or_alerts(): void
    {
        $lead = $this->lead($this->a);
        $this->failed($this->a, $lead, 'email', 'bounced', 'User unknown');
        $this->asTenant($this->a['tenant'], fn () => Lead::query()->whereKey($lead->id)->update(['email_opt_out_at' => now()]));

        $board = $this->actingAs($this->b['admin'])->getJson('/api/v1/messaging/delivery')->assertOk()->json('data.channels');
        $this->assertSame(0, $board['email']['bounced']);
        $this->assertSame(0, $board['email']['opted_out']);

        foreach (['invalid_number', 'opt_out'] as $group) {
            $this->assertSame([], $this->actingAs($this->b['admin'])->getJson("/api/v1/messaging/delivery/leads?channel=email&group=$group")->json('data.leads'));
        }

        // The watch raises A's alert and none for B.
        $this->failed($this->a, $lead, 'whatsapp', '', 'WhatsApp is not connected for this workspace');
        $this->asTenant($this->a['tenant'], fn () => app(DeliveryWatch::class)->forWorkspace($this->a['tenant']));
        $this->assertSame(1, $this->importantFor($this->a['admin']));
        $this->assertSame(0, $this->importantFor($this->b['admin']));
    }

    private function importantFor($user): int
    {
        return DB::table('notifications')->where('notifiable_id', $user->id)->where('data->kind', 'delivery_failing')->count();
    }

    // ------------------------------------------------------------- the alert

    public function test_one_alert_per_cause_per_day_a_setup_gap_at_once_a_delivery_problem_only_when_repeated_and_never_an_opt_out(): void
    {
        $lead = $this->lead($this->a);
        $watch = fn () => $this->asTenant($this->a['tenant'], fn () => app(DeliveryWatch::class)->forWorkspace($this->a['tenant']));

        // One wrong number is not news; an opt-out never is.
        $this->failed($this->a, $lead, 'email', 'bounced', 'User unknown');
        $this->failed($this->a, $lead, 'whatsapp', '', 'asked not to receive messages');
        $this->assertSame(0, $watch());

        // A set-up gap is news at once, and says it once.
        $this->failed($this->a, $lead, 'whatsapp', '', 'WhatsApp is not connected for this workspace');
        $this->assertSame(1, $watch());
        $this->failed($this->a, $lead, 'whatsapp', '', 'WhatsApp is not connected for this workspace');
        $this->assertSame(0, $watch(), 'the same cause on the same day is not announced twice');
        $this->assertSame(1, $this->importantFor($this->a['admin']));

        // Three delivery failures of one cause are.
        $this->failed($this->a, $lead, 'email', 'bounced', 'User unknown');
        $this->failed($this->a, $lead, 'email', 'bounced', 'User unknown');
        $this->assertSame(1, $watch());

        // Simulated providers never reached anyone and never alert.
        $this->failed($this->a, $lead, 'whatsapp', '', 'API error timeout', ['provider' => 'mock']);
        $this->failed($this->a, $lead, 'whatsapp', '', 'API error timeout', ['provider' => 'mock']);
        $this->failed($this->a, $lead, 'whatsapp', '', 'API error timeout', ['provider' => 'mock']);
        $this->assertSame(0, $watch());
    }

    // ------------------------------------------------------------- the sender domain

    public function test_all_three_records_published_is_ok_and_one_missing_is_partial(): void
    {
        $this->ownMail($this->a, 'sales@acme-sender.test');
        $this->fakeDns([
            'acme-sender.test' => [DNS_TXT => [['txt' => 'v=spf1 include:_spf.example.test ~all']], DNS_MX => [['target' => 'mx.acme-sender.test']]],
            '_dmarc.acme-sender.test' => [DNS_TXT => [['txt' => 'v=DMARC1; p=none']]],
            'mail._domainkey.acme-sender.test' => [DNS_TXT => [['txt' => 'v=DKIM1; p=KEY']]],
        ]);

        $ok = $this->actingAs($this->a['admin'])->getJson('/api/v1/messaging/sender-domain')->assertOk()->json('data');
        $this->assertSame('ok', $ok['state']);
        $this->assertSame('acme-sender.test', $ok['domain']);
        $this->assertSame(['spf' => 'ok', 'dkim' => 'ok', 'dmarc' => 'ok'], $ok['records']);

        $this->fakeDns([
            'acme-sender.test' => [DNS_TXT => [['txt' => 'v=spf1 ~all']], DNS_MX => [['target' => 'mx.acme-sender.test']]],
        ]);
        $partial = $this->actingAs($this->a['admin'])->getJson('/api/v1/messaging/sender-domain')->json('data');
        $this->assertSame('partial', $partial['state']);
        $this->assertSame('ok', $partial['records']['spf']);
        $this->assertSame('missing', $partial['records']['dmarc']);
    }

    public function test_a_resolver_that_answers_nothing_is_could_not_check_and_never_a_missing_record(): void
    {
        $this->ownMail($this->a, 'sales@acme-sender.test');
        $this->fakeDns([]);

        $data = $this->actingAs($this->a['admin'])->getJson('/api/v1/messaging/sender-domain')->assertOk()->json('data');

        $this->assertSame('unreachable', $data['state']);
        $this->assertNull($data['records']);
    }

    public function test_a_shared_mailbox_domain_or_the_demo_provider_is_unchecked(): void
    {
        $this->assertSame('no_sender', $this->actingAs($this->a['admin'])->getJson('/api/v1/messaging/sender-domain')->json('data.reason'));

        $this->ownMail($this->b, 'someone@gmail.com');
        $this->assertSame('shared_domain', $this->actingAs($this->b['admin'])->getJson('/api/v1/messaging/sender-domain')->json('data.reason'));
    }

    public function test_each_workspace_reads_its_own_sender_domain(): void
    {
        $this->ownMail($this->a, 'a@only-a.test');
        $this->ownMail($this->b, 'b@only-b.test');
        $this->fakeDns([]);

        $this->assertSame('only-a.test', $this->actingAs($this->a['admin'])->getJson('/api/v1/messaging/sender-domain')->json('data.domain'));
        $this->assertSame('only-b.test', $this->actingAs($this->b['admin'])->getJson('/api/v1/messaging/sender-domain')->json('data.domain'));
    }

    // ------------------------------------------------------------- the test send

    public function test_a_test_send_goes_only_to_the_signed_in_person_and_a_recipient_in_the_request_is_ignored(): void
    {
        $lead = $this->lead($this->a, ['email' => 'customer@example.com']);

        $reply = $this->actingAs($this->a['admin'])->postJson('/api/v1/messaging/test-send', ['to' => $lead->email, 'lead_uuid' => $lead->uuid])->assertOk();

        $this->assertSame($this->a['admin']->email, $reply->json('data.sent_to'));
        $this->assertTrue($reply->json('data.simulated'), 'the demo provider writes it down and sends nothing');
        $this->assertSame(0, LeadMessage::withoutGlobalScopes()->where('lead_id', $lead->id)->count(), 'no message to a lead');
    }

    public function test_a_sales_rep_cannot_use_the_test_send(): void
    {
        $rep = $this->makeUser($this->a['tenant'], Role::Sales);

        $this->actingAs($rep)->postJson('/api/v1/messaging/test-send')->assertForbidden();
    }

    public function test_the_centres_failed_card_names_the_reasons_as_slices_and_never_counts_another_workspace(): void
    {
        $lead = $this->lead($this->a);
        $this->failed($this->a, $lead, 'whatsapp', 'not_connected', 'WhatsApp is not connected for this workspace.');
        $this->failed($this->a, $lead, 'whatsapp', 'not_connected', 'WhatsApp is not connected for this workspace.');
        $this->failed($this->a, $lead, 'email', 'bounced', 'Email bounced');
        $this->failed($this->b, $this->lead($this->b), 'whatsapp', 'not_connected', 'WhatsApp is not connected for this workspace.');

        $card = collect($this->actingAs($this->a['admin'])->getJson('/api/v1/communications/centre')->assertOk()->json('data.cards'))->firstWhere('key', 'failed');

        $this->assertSame(3, $card['count']);
        $this->assertSame(3, array_sum(array_column($card['slices'], 'count')));
        $this->assertSame(2, $card['slices'][0]['count']);
    }
}
