<?php

namespace Tests\Feature;

use App\Domain\Mail\Mailbox\Mailbox;
use App\Domain\Mail\Mailbox\MailboxInbox;
use App\Enums\IntegrationProvider;
use App\Enums\MessageChannel;
use App\Enums\MessageDirection;
use App\Enums\MessageStatus;
use App\Enums\Role;
use App\Events\LeadReplied;
use App\Models\Integration;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\Suppression;
use App\Models\User;
use App\Services\Email\EmailManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * What a workspace's connected mailbox does after sending and reading replies: it learns when an email bounced,
 * it can be several (the workspace's and a person's own), and it shows how healthy it is.
 *
 * Every provider call is faked. Nothing reaches Google or Microsoft, and nothing is ever sent again after a bounce.
 */
class MailboxFollowupTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([LeadReplied::class]);
        $this->a = $this->provisionTenant('Alpha Mail');
        $this->b = $this->provisionTenant('Beta Mail');

        config([
            'integrations.mailbox_google.client_id' => 'gmail-client',
            'integrations.mailbox_google.client_secret' => 'gmail-secret',
            'integrations.mailbox_microsoft.client_id' => 'ms-client',
            'integrations.mailbox_microsoft.client_secret' => 'ms-secret',
            'integrations.mailbox_microsoft.tenant' => 'common',
            'integrations.app_url' => 'https://app.example.test',
        ]);
    }

    // ----------------------------------------------------------------- helpers

    private function connect(array $tenant, string $provider = 'gmail', string $address = 'sales@alpha.example', ?int $owner = null, array $credentials = []): Integration
    {
        return $this->asTenant($tenant['tenant'], fn () => Integration::create([
            'provider' => $provider === 'outlook' ? IntegrationProvider::Outlook : IntegrationProvider::Gmail,
            'name' => Mailbox::label($provider).' · '.$address,
            'status' => Integration::CONNECTED,
            'is_active' => true,
            'credentials' => array_merge(['access_token' => 'access-live', 'refresh_token' => 'refresh-live', 'expires_at' => now()->addHour()->toIso8601String(), 'scope' => 'x'], $credentials),
            'config' => ['address' => $address, 'name' => 'Sales', 'owner_user_id' => $owner, 'inbound_cursor' => now()->subHour()->toIso8601String()],
        ]));
    }

    private function lead(array $tenant, string $email = 'nouf@customer.example', string $phone = '+966551110000'): Lead
    {
        return $this->asTenant($tenant['tenant'], fn () => Lead::create([
            'full_name' => 'نوف', 'email' => $email, 'phone' => $phone, 'phone_normalized' => $phone,
            'status' => 'contacted', 'assigned_to' => $tenant['admin']->id,
        ]));
    }

    /** An email we already sent, as the send job leaves it. */
    private function sent(array $tenant, Lead $lead, string $messageId, ?Integration $via = null): LeadMessage
    {
        return $this->asTenant($tenant['tenant'], fn () => LeadMessage::create([
            'lead_id' => $lead->id, 'direction' => MessageDirection::Outbound, 'channel' => MessageChannel::Email,
            'provider' => $via ? Mailbox::providerOf($via) : 'gmail', 'provider_message_id' => $messageId, 'message_type' => 'text',
            'subject' => 'عرض', 'body' => 'مرحبًا', 'status' => MessageStatus::Sent, 'sent_at' => now()->subMinutes(10),
            'context' => $via ? ['mailbox_id' => $via->id, 'via' => $via->config['address']] : null,
        ]));
    }

    private function b64(string $text): string
    {
        return rtrim(strtr(base64_encode($text), '+/', '-_'), '=');
    }

    /** What Gmail hands back for Google's own "Address not found" notice, with the original's headers inside. */
    private function gmailBounce(string $id, string $failed, string $originalId, string $diagnostic = '550 5.1.1 The email account that you tried to reach does not exist.'): array
    {
        return [
            'id' => $id,
            'internalDate' => (string) (now()->timestamp * 1000),
            'payload' => [
                'mimeType' => 'multipart/report',
                'headers' => [
                    ['name' => 'From', 'value' => 'Mail Delivery Subsystem <mailer-daemon@googlemail.com>'],
                    ['name' => 'Subject', 'value' => 'Delivery Status Notification (Failure)'],
                    ['name' => 'Content-Type', 'value' => 'multipart/report; report-type=delivery-status'],
                    ['name' => 'Message-ID', 'value' => "<{$id}@mail.gmail.com>"],
                ],
                'parts' => [
                    ['mimeType' => 'text/plain', 'body' => ['data' => $this->b64("Address not found\n\nYour message wasn't delivered to {$failed} because the address couldn't be found.\n\nThe response was:\n{$diagnostic}")]],
                    ['mimeType' => 'message/delivery-status', 'body' => ['data' => $this->b64("Final-Recipient: rfc822; {$failed}\nAction: failed\nStatus: 5.1.1\nDiagnostic-Code: smtp; {$diagnostic}")]],
                    ['mimeType' => 'message/rfc822', 'headers' => [['name' => 'Message-ID', 'value' => "<{$originalId}>"], ['name' => 'To', 'value' => $failed]], 'body' => ['size' => 0]],
                ],
            ],
        ];
    }

    private function fakeGmailInbox(array $messages): void
    {
        $fake = ['gmail.googleapis.com/gmail/v1/users/me/messages?*' => Http::response(['messages' => array_map(fn ($m) => ['id' => $m['id']], $messages)])];

        foreach ($messages as $m) {
            $fake["gmail.googleapis.com/gmail/v1/users/me/messages/{$m['id']}*"] = Http::response($m);
        }

        Http::fake(array_reverse($fake, true));
    }

    private function sync(array $tenant, Integration $connection): array
    {
        return $this->asTenant($tenant['tenant'], fn () => app(MailboxInbox::class)->sync($connection->fresh()));
    }

    // ------------------------------------------------------------------ bounces

    public function test_a_bounce_notice_in_the_mailbox_is_recorded_against_the_email_and_lead_and_nothing_is_sent_again(): void
    {
        $mailbox = $this->connect($this->a);
        $lead = $this->lead($this->a);
        $original = $this->sent($this->a, $lead, 'orig-1@alpha.example', $mailbox);
        $this->fakeGmailInbox([$this->gmailBounce('bounce-1', 'nouf@customer.example', 'orig-1@alpha.example')]);

        $result = $this->sync($this->a, $mailbox);

        $this->assertSame(1, $result['bounced']);
        $this->assertSame(0, $result['recorded'], 'a notice is not a customer reply');

        $original->refresh();
        $this->assertSame(MessageStatus::Failed, $original->status);
        $this->assertSame('bounced', $original->failure_code);
        $this->assertStringContainsString('does not exist', (string) $original->failure_reason);
        $this->asTenant($this->a['tenant'], function () use ($lead) {
            $this->assertNotNull($lead->fresh()->email_bounced_at);
            $this->assertSame(0, LeadMessage::where('lead_id', $lead->id)->where('direction', MessageDirection::Inbound->value)->count());
            // Never written to again, by anything automatic.
            $this->assertTrue(Suppression::where('value', 'nouf@customer.example')->exists());
            $this->assertSame(1, LeadMessage::where('lead_id', $lead->id)->count(), 'no new email, on any channel');
        });
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/messages/send'));

        // The same notice read again (the boundary second) changes nothing and counts nothing twice.
        $again = $this->sync($this->a, $mailbox);
        $this->assertSame(0, $again['bounced']);
        $this->assertSame(1, $again['duplicate']);
    }

    public function test_a_bounce_is_found_without_the_original_by_the_latest_email_this_mailbox_sent_that_address(): void
    {
        $mailbox = $this->connect($this->a);
        $lead = $this->lead($this->a);
        $older = $this->sent($this->a, $lead, 'orig-old@alpha.example', $mailbox);
        $newest = $this->sent($this->a, $lead, 'orig-new@alpha.example', $mailbox);
        $notice = $this->gmailBounce('bounce-2', 'nouf@customer.example', 'unknown-id@elsewhere');
        $this->fakeGmailInbox([$notice]);

        $this->assertSame(1, $this->sync($this->a, $mailbox)['bounced']);
        $this->assertSame('bounced', $newest->refresh()->failure_code);
        $this->assertNull($older->refresh()->failure_code);
    }

    public function test_a_bounce_never_touches_another_workspaces_lead_with_the_same_address(): void
    {
        $mailbox = $this->connect($this->a);
        $this->lead($this->a);
        // Beta emailed the same person from its own mailbox and has a message with the id the notice names.
        $theirLead = $this->lead($this->b);
        $theirs = $this->sent($this->b, $theirLead, 'orig-b@beta.example');
        $this->fakeGmailInbox([$this->gmailBounce('bounce-3', 'nouf@customer.example', 'orig-b@beta.example')]);

        $result = $this->sync($this->a, $mailbox);

        $this->assertSame(0, $result['bounced']);
        $this->assertSame(1, $result['unmatched']);
        $this->assertSame(MessageStatus::Sent, $theirs->refresh()->status);
        $this->asTenant($this->b['tenant'], fn () => $this->assertNull($theirLead->fresh()->email_bounced_at));
        $this->assertSame(0, Suppression::withoutGlobalScopes()->where('tenant_id', $this->b['tenant']->id)->count());
    }

    public function test_a_temporary_failure_or_a_stranger_claiming_to_be_a_mail_system_with_nothing_we_sent_marks_nothing(): void
    {
        $mailbox = $this->connect($this->a);
        $lead = $this->lead($this->a);
        $this->sent($this->a, $lead, 'orig-3@alpha.example', $mailbox);

        // A full mailbox is about the moment, not the address.
        $this->fakeGmailInbox([$this->gmailBounce('soft-1', 'nouf@customer.example', 'orig-3@alpha.example', '452 4.2.2 mailbox full, try again later')]);
        $this->assertSame(0, $this->sync($this->a, $mailbox)['bounced']);
        $this->asTenant($this->a['tenant'], fn () => $this->assertNull($lead->fresh()->email_bounced_at));

        // A hard-looking notice about an address we never emailed from this mailbox.
        $stranger = $this->lead($this->a, 'never-emailed@customer.example', '+966552220000');
        $this->fakeGmailInbox([$this->gmailBounce('forged-1', 'never-emailed@customer.example', 'nothing@x')]);
        $this->assertSame(0, $this->sync($this->a, $mailbox)['bounced']);
        $this->asTenant($this->a['tenant'], fn () => $this->assertNull($stranger->fresh()->email_bounced_at));
    }

    public function test_an_outlook_non_delivery_report_is_read_from_graph(): void
    {
        $mailbox = $this->connect($this->a, 'outlook');
        $lead = $this->lead($this->a);
        $original = $this->sent($this->a, $lead, 'orig-9@alpha.example', $mailbox);

        Http::fake(['graph.microsoft.com/v1.0/me/mailFolders/inbox/messages*' => Http::response(['value' => [[
            'id' => 'AAMk-ndr',
            'subject' => 'Undeliverable: عرض',
            'from' => ['emailAddress' => ['address' => 'postmaster@alpha.onmicrosoft.com']],
            'receivedDateTime' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
            'uniqueBody' => ['contentType' => 'text', 'content' => "Your message to nouf@customer.example couldn't be delivered.\nRemote Server returned '550 5.1.10 RESOLVER.ADR.RecipientNotFound; Recipient not found by SMTP address lookup'"],
            'internetMessageId' => '<ndr-1@outlook.com>',
            'internetMessageHeaders' => [['name' => 'In-Reply-To', 'value' => '<orig-9@alpha.example>'], ['name' => 'X-Failed-Recipients', 'value' => 'nouf@customer.example']],
        ]]])]);

        $result = $this->sync($this->a, $mailbox);

        $this->assertSame(1, $result['bounced']);
        $this->assertSame('bounced', $original->refresh()->failure_code);
        $this->assertStringContainsString('RecipientNotFound', (string) $original->failure_reason);
    }

    // ------------------------------------------------------------ more than one

    private function consent(array $tenant, $user, string $provider, string $address, string $route): void
    {
        $url = $this->actingAs($user)->postJson($route)->assertOk()->json('data.url');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        Http::swap(new Factory);
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'a', 'refresh_token' => 'r-'.$address, 'expires_in' => 3600, 'scope' => 'https://www.googleapis.com/auth/gmail.send https://www.googleapis.com/auth/gmail.readonly']),
            'gmail.googleapis.com/gmail/v1/users/me/profile' => Http::response(['emailAddress' => $address]),
            'oauth2.googleapis.com/revoke' => Http::response('', 200),
        ]);

        $this->get("/api/v1/oauth/mailbox/{$provider}/callback?code=c&state=".urlencode($query['state']))->assertRedirectContains('result=connected');
    }

    public function test_a_person_connects_their_own_mailbox_beside_the_workspaces_and_neither_replaces_the_other(): void
    {
        $rep = $this->makeUser($this->a['tenant'], Role::Sales);

        $this->consent($this->a, $this->a['admin'], 'gmail', 'sales@alpha.example', '/api/v1/integrations/mailbox/gmail/authorize');
        $this->consent($this->a, $rep, 'gmail', 'rep@alpha.example', '/api/v1/email/mailboxes/gmail/authorize');

        $rows = Integration::withoutGlobalScopes()->where('tenant_id', $this->a['tenant']->id)->where('provider', 'gmail')->orderBy('id')->get();
        $this->assertCount(2, $rows);
        $this->assertNull(Mailbox::ownerId($rows[0]));
        $this->assertSame($rep->id, Mailbox::ownerId($rows[1]));

        // The rep connecting a different account lets go of their own earlier one only.
        $this->consent($this->a, $rep, 'gmail', 'rep2@alpha.example', '/api/v1/email/mailboxes/gmail/authorize');
        $live = Integration::withoutGlobalScopes()->where('tenant_id', $this->a['tenant']->id)->whereIn('provider', ['gmail', 'outlook'])->where('status', Integration::CONNECTED)->pluck('config')->map(fn ($c) => $c['address'])->sort()->values()->all();
        $this->assertSame(['rep2@alpha.example', 'sales@alpha.example'], $live);

        // The admin sees all of them with their owners; a rep cannot reach the admin console.
        $seen = $this->actingAs($this->a['admin'])->getJson('/api/v1/integrations/mailbox')->assertOk();
        $this->assertCount(2, $seen->json('data.mailboxes'));
        $this->assertSame('personal', collect($seen->json('data.mailboxes'))->firstWhere('address', 'rep2@alpha.example')['kind']);
        $this->actingAs($rep)->getJson('/api/v1/integrations/mailbox')->assertForbidden();
        $this->assertStringNotContainsString('r-rep2@alpha.example', $seen->getContent());
    }

    public function test_an_unknown_provider_is_not_found_for_a_personal_mailbox(): void
    {
        $rep = $this->makeUser($this->a['tenant'], Role::Sales);
        $this->actingAs($rep)->postJson('/api/v1/email/mailboxes/yahoo/authorize')->assertNotFound();
    }

    public function test_a_person_sends_from_the_mailbox_they_choose_and_never_from_anothers_personal_one(): void
    {
        $rep = $this->makeUser($this->a['tenant'], Role::Sales);
        $other = $this->makeUser($this->a['tenant'], Role::Sales);
        $shared = $this->connect($this->a, 'gmail', 'sales@alpha.example');
        $mine = $this->connect($this->a, 'outlook', 'rep@alpha.example', $rep->id);
        $theirs = $this->connect($this->a, 'gmail', 'other@alpha.example', $other->id);
        $lead = $this->asTenant($this->a['tenant'], fn () => tap($this->lead($this->a), fn (Lead $l) => $l->forceFill(['assigned_to' => $rep->id])->saveQuietly()));

        $listed = $this->actingAs($rep)->getJson('/api/v1/email/mailboxes')->assertOk();
        $this->assertSame(['rep@alpha.example', 'sales@alpha.example'], collect($listed->json('data.mailboxes'))->pluck('address')->sort()->values()->all());
        $this->assertStringNotContainsString('other@alpha.example', $listed->getContent());
        $this->assertTrue(collect($listed->json('data.mailboxes'))->firstWhere('address', 'rep@alpha.example')['default'], 'a person\'s own mailbox is the default for them');

        Http::fake([
            'gmail.googleapis.com/gmail/v1/users/me/messages/send' => Http::response(['id' => 'g-1']),
            'gmail.googleapis.com/gmail/v1/users/me/messages/g-1*' => Http::response(['payload' => ['headers' => []]]),
            'graph.microsoft.com/v1.0/me/sendMail' => Http::response('', 202),
        ]);

        // Chosen: the workspace's shared one, though the rep has their own.
        $this->actingAs($rep)->postJson("/api/v1/leads/{$lead->uuid}/emails", ['subject' => 'عرض', 'body' => 'مرحبًا', 'mailbox' => $shared->uuid])->assertCreated()
            ->assertJsonPath('data.message.via', 'sales@alpha.example');
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/messages/send'));

        // Not chosen: their own.
        $this->travel(11)->minutes();
        $this->actingAs($rep)->postJson("/api/v1/leads/{$lead->uuid}/emails", ['subject' => 'عرض ٢', 'body' => 'مرحبًا'])->assertCreated()
            ->assertJsonPath('data.message.via', 'rep@alpha.example');

        // Someone else's personal mailbox is refused, and the answer does not confirm it exists.
        $this->actingAs($rep)->postJson("/api/v1/leads/{$lead->uuid}/emails", ['subject' => 'x', 'body' => 'y', 'mailbox' => $theirs->uuid])->assertStatus(422);

        // The workspace's automation never leaves from a person's mailbox.
        $this->asTenant($this->a['tenant'], function () use ($shared, $mine) {
            $manager = app(EmailManager::class);
            $this->assertSame($shared->id, $manager->mailbox()?->id);
            $this->assertSame($mine->id, $manager->mailboxFor(User::find($mine->config['owner_user_id']))?->id);
            $this->assertSame($shared->id, $manager->mailboxFor(null)?->id);
        });
    }

    public function test_a_chosen_mailbox_that_needs_reconnecting_falls_back_to_the_workspaces(): void
    {
        $rep = $this->makeUser($this->a['tenant'], Role::Sales);
        $shared = $this->connect($this->a, 'gmail', 'sales@alpha.example');
        $mine = $this->connect($this->a, 'outlook', 'rep@alpha.example', $rep->id);
        $mine->forceFill(['status' => Integration::ERROR, 'last_error' => 'reauth_required'])->save();

        $this->asTenant($this->a['tenant'], function () use ($rep, $shared, $mine) {
            $this->assertSame($shared->id, app(EmailManager::class)->mailboxFor($rep, $mine->id)?->id);
        });
    }

    // -------------------------------------------------------- thread and health

    public function test_the_thread_says_where_each_message_stands_and_which_mailbox_it_went_through(): void
    {
        $mailbox = $this->connect($this->a);
        $lead = $this->lead($this->a);
        $sent = $this->sent($this->a, $lead, 'orig-t1@alpha.example', $mailbox);
        $this->sent($this->a, $lead, 'orig-t2@alpha.example', $mailbox)->forceFill(['read_at' => now()])->save();
        $this->fakeGmailInbox([$this->gmailBounce('bounce-t', 'nouf@customer.example', 'orig-t1@alpha.example')]);
        $this->sync($this->a, $mailbox);

        $messages = collect($this->actingAs($this->a['admin'])->getJson("/api/v1/leads/{$lead->uuid}/messages")->assertOk()->json('data'));

        $this->assertSame('bounced', $messages->firstWhere('id', $sent->uuid)['delivery']);
        $this->assertNotEmpty($messages->firstWhere('id', $sent->uuid)['failure_reason']);
        $this->assertSame('opened', $messages->firstWhere('delivery', 'opened')['delivery']);
        $this->assertSame('sales@alpha.example', $messages->firstWhere('id', $sent->uuid)['via']);
    }

    public function test_a_reply_read_from_a_mailbox_says_which_one_it_came_through(): void
    {
        $mailbox = $this->connect($this->a);
        $lead = $this->lead($this->a);
        $this->fakeGmailInbox([[
            'id' => 'r1', 'internalDate' => (string) (now()->timestamp * 1000),
            'payload' => ['mimeType' => 'text/plain', 'headers' => [['name' => 'From', 'value' => 'نوف <nouf@customer.example>'], ['name' => 'Subject', 'value' => 'Re: عرض'], ['name' => 'Message-ID', 'value' => '<r1@customer.example>']],
                'body' => ['data' => $this->b64('تمام')]],
        ]]);

        $this->assertSame(1, $this->sync($this->a, $mailbox)['recorded']);
        $reply = LeadMessage::withoutGlobalScopes()->where('lead_id', $lead->id)->where('direction', 'inbound')->firstOrFail();
        $this->assertSame($mailbox->id, $reply->context['mailbox_id']);
    }

    public function test_the_health_strip_reads_token_sync_and_the_day_s_replies_and_bounces(): void
    {
        $mailbox = $this->connect($this->a, 'gmail', 'sales@alpha.example', null, ['expires_at' => now()->addMinutes(40)->toIso8601String()]);
        $mailbox->forceFill(['last_synced_at' => now()->subMinutes(3)])->save();
        $lead = $this->lead($this->a);
        $this->sent($this->a, $lead, 'orig-h1@alpha.example', $mailbox);
        $this->fakeGmailInbox([$this->gmailBounce('bounce-h', 'nouf@customer.example', 'orig-h1@alpha.example')]);
        $this->sync($this->a, $mailbox);

        $row = collect($this->actingAs($this->a['admin'])->getJson('/api/v1/integrations/mailbox')->assertOk()->json('data.mailboxes'))->firstWhere('address', 'sales@alpha.example');

        $this->assertTrue($row['health']['renewable']);
        $this->assertEqualsWithDelta(40 * 60, now()->diffInSeconds(Carbon::parse($row['health']['token_expires_at']), false), 120);
        $this->assertNotNull($row['health']['last_synced_at']);
        $this->assertSame(1, $row['health']['bounces_today']);
        $this->assertSame(0, $row['health']['replies_today']);
        $this->assertSame(1, $row['health']['sends_today']);
        $this->assertArrayNotHasKey('credentials', $row);
        $this->assertStringNotContainsString('refresh-live', json_encode($row));
    }

    // -------------------------------------------------------------- isolation

    public function test_another_workspace_sees_and_reaches_none_of_these_mailboxes(): void
    {
        $rep = $this->makeUser($this->a['tenant'], Role::Sales);
        $shared = $this->connect($this->a, 'gmail', 'sales@alpha.example');
        $mine = $this->connect($this->a, 'outlook', 'rep@alpha.example', $rep->id);
        $lead = $this->lead($this->a);

        $seen = $this->actingAs($this->b['admin'])->getJson('/api/v1/integrations/mailbox')->assertOk();
        $this->assertSame([], $seen->json('data.mailboxes'));
        $this->assertStringNotContainsString('alpha.example', $seen->getContent());
        $this->assertSame([], $this->actingAs($this->b['admin'])->getJson('/api/v1/email/mailboxes')->json('data.mailboxes'));

        // A valid id of another workspace's mailbox is not found, for every action.
        foreach ([$shared, $mine] as $connection) {
            $this->actingAs($this->b['admin'])->deleteJson("/api/v1/integrations/mailbox/connections/{$connection->uuid}")->assertNotFound();
            $this->actingAs($this->b['admin'])->postJson("/api/v1/integrations/mailbox/connections/{$connection->uuid}/test")->assertNotFound();
            $this->actingAs($this->b['admin'])->postJson("/api/v1/integrations/mailbox/connections/{$connection->uuid}/sync")->assertNotFound();
        }
        $this->assertSame(2, Integration::withoutGlobalScopes()->where('tenant_id', $this->a['tenant']->id)->where('status', Integration::CONNECTED)->whereIn('provider', ['gmail', 'outlook'])->count());

        // And B cannot send a lead email through A's mailbox by naming it.
        $theirLead = $this->lead($this->b);
        $this->actingAs($this->b['admin'])->postJson("/api/v1/leads/{$theirLead->uuid}/emails", ['subject' => 'x', 'body' => 'y', 'mailbox' => $shared->uuid])->assertStatus(422);
        $this->actingAs($this->b['admin'])->getJson("/api/v1/leads/{$lead->uuid}/messages")->assertNotFound();
    }

    public function test_a_rep_may_only_let_go_of_their_own_mailbox(): void
    {
        $rep = $this->makeUser($this->a['tenant'], Role::Sales);
        $other = $this->makeUser($this->a['tenant'], Role::Sales);
        $shared = $this->connect($this->a, 'gmail', 'sales@alpha.example');
        $mine = $this->connect($this->a, 'outlook', 'rep@alpha.example', $rep->id);
        $theirs = $this->connect($this->a, 'gmail', 'other@alpha.example', $other->id);
        Http::fake(['oauth2.googleapis.com/revoke' => Http::response('', 200)]);

        $this->actingAs($rep)->deleteJson("/api/v1/email/mailboxes/{$shared->uuid}")->assertNotFound();
        $this->actingAs($rep)->deleteJson("/api/v1/email/mailboxes/{$theirs->uuid}")->assertNotFound();
        $this->actingAs($rep)->deleteJson("/api/v1/email/mailboxes/{$mine->uuid}")->assertOk();

        $this->assertSame(Integration::NOT_CONNECTED, $mine->fresh()->status);
        $this->assertSame(Integration::CONNECTED, $shared->fresh()->status);
        $this->assertSame(Integration::CONNECTED, $theirs->fresh()->status);
    }
}
