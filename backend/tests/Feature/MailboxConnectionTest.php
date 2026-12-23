<?php

namespace Tests\Feature;

use App\Domain\Integrations\IntegrationHealthReport;
use App\Domain\Mail\InboundEmailRecorder;
use App\Domain\Mail\Mailbox\Mailbox;
use App\Domain\Mail\Mailbox\MailboxInbox;
use App\Domain\Mail\Mailbox\MailboxOAuth;
use App\Domain\Mail\Mailbox\MailboxTokens;
use App\Domain\Platform\PlatformSettings;
use App\Enums\IntegrationProvider;
use App\Enums\MessageChannel;
use App\Enums\MessageDirection;
use App\Enums\MessageStatus;
use App\Enums\Role;
use App\Events\LeadReplied;
use App\Jobs\SendEmailMessage;
use App\Jobs\SyncMailbox;
use App\Models\AuditLog;
use App\Models\CommissioningRun;
use App\Models\Integration;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Services\Email\EmailManager;
use App\Services\Email\EmailSender;
use App\Services\Email\TrackedLinks;
use App\Services\Leads\ActivityLogger;
use App\Support\TenantContext;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * A workspace connects its own Gmail or Outlook account: email leaves from that address through the provider's API,
 * and customers' replies come back into the lead's conversation.
 *
 * Every provider call is faked: nothing here reaches Google or Microsoft, and no real mailbox is read or written.
 * The coming-back half arrives from the provider carrying only the sealed state, so most of what is asserted is what
 * it refuses.
 */
class MailboxConnectionTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();

        // What a reply sets going afterwards (journey, alerts) has its own tests; here it is only asserted that it was told.
        Event::fake([LeadReplied::class]);

        $this->a = $this->provisionTenant('Alpha Mail');
        $this->b = $this->provisionTenant('Beta Mail');

        config([
            'integrations.mailbox_google.client_id' => 'gmail-client.apps.googleusercontent.com',
            'integrations.mailbox_google.client_secret' => 'gmail-secret',
            'integrations.mailbox_microsoft.client_id' => 'ms-client',
            'integrations.mailbox_microsoft.client_secret' => 'ms-secret',
            'integrations.mailbox_microsoft.tenant' => 'common',
            'integrations.app_url' => 'https://app.example.test',
        ]);
    }

    // ----------------------------------------------------------------- helpers

    private function connect(array $tenant, string $provider = 'gmail', array $credentials = [], array $config = []): Integration
    {
        return $this->asTenant($tenant['tenant'], fn () => Integration::create([
            'provider' => $provider === 'outlook' ? IntegrationProvider::Outlook : IntegrationProvider::Gmail,
            'name' => Mailbox::label($provider),
            'status' => Integration::CONNECTED,
            'is_active' => true,
            'credentials' => array_merge([
                'access_token' => 'access-live',
                'refresh_token' => 'refresh-live',
                'expires_at' => now()->addHour()->toIso8601String(),
                'scope' => 'x',
            ], $credentials),
            'config' => array_merge(['address' => 'sales@alpha.example', 'name' => 'Alpha Sales', 'inbound_cursor' => now()->subHour()->toIso8601String()], $config),
        ]));
    }

    private function lead(array $tenant, string $email = 'nouf@customer.example', string $name = 'نوف', string $phone = '+966551110000'): Lead
    {
        return $this->asTenant($tenant['tenant'], fn () => Lead::create([
            'full_name' => $name, 'email' => $email,
            'phone' => $phone, 'phone_normalized' => $phone, 'status' => 'contacted',
            'assigned_to' => $tenant['admin']->id,
        ]));
    }

    /** @return array{0:string,1:string} state and the verifier the start stored for it */
    private function start(array $tenant, string $provider): array
    {
        $url = $this->actingAs($tenant['admin'])->postJson("/api/v1/integrations/mailbox/{$provider}/authorize")->assertOk()->json('data.url');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return [$query['state'], $url];
    }

    private function gmailMessage(string $id, string $from, string $text, array $extra = [], ?int $at = null): array
    {
        return [
            'id' => $id,
            'internalDate' => (string) (($at ?? now()->timestamp) * 1000),
            'payload' => [
                'mimeType' => 'multipart/alternative',
                'headers' => array_merge([
                    ['name' => 'From', 'value' => "Customer <{$from}>"],
                    ['name' => 'Subject', 'value' => 'Re: تفاصيل المشروع'],
                    ['name' => 'Message-ID', 'value' => "<{$id}@customer.example>"],
                ], $extra),
                'parts' => [['mimeType' => 'text/plain', 'body' => ['data' => rtrim(strtr(base64_encode($text), '+/', '-_'), '=')]]],
            ],
        ];
    }

    private function fakeGmailInbox(array $messages): void
    {
        $fake = ['gmail.googleapis.com/gmail/v1/users/me/messages?*' => Http::response(['messages' => array_map(fn ($m) => ['id' => $m['id']], $messages)])];

        foreach ($messages as $m) {
            $fake["gmail.googleapis.com/gmail/v1/users/me/messages/{$m['id']}*"] = Http::response($m);
        }

        // Specific ids first: the list URL is a prefix of every one of them.
        Http::fake(array_reverse($fake, true));
    }

    // ------------------------------------------------------------- starting

    public function test_an_admin_gets_a_gmail_consent_url_with_pkce_and_the_narrowest_scopes(): void
    {
        [$state, $url] = $this->start($this->a, 'gmail');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);

        $this->assertStringStartsWith('https://accounts.google.com/o/oauth2/v2/auth?', $url);
        $this->assertSame('offline', $q['access_type']);
        $this->assertSame('consent', $q['prompt']);
        $this->assertSame('S256', $q['code_challenge_method']);
        $this->assertNotEmpty($q['code_challenge']);
        $this->assertSame('https://app.example.test/api/v1/oauth/mailbox/gmail/callback', $q['redirect_uri']);
        // Equality, so a third scope added later fails here rather than in a review nobody scheduled.
        $this->assertSame('https://www.googleapis.com/auth/gmail.send https://www.googleapis.com/auth/gmail.readonly', $q['scope']);
        $this->assertNotEmpty($state);
    }

    public function test_an_admin_gets_an_outlook_consent_url_with_the_graph_mail_scopes(): void
    {
        [, $url] = $this->start($this->a, 'outlook');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);

        $this->assertStringStartsWith('https://login.microsoftonline.com/common/oauth2/v2.0/authorize?', $url);
        $this->assertSame('offline_access Mail.Send Mail.Read User.Read', $q['scope']);
        $this->assertSame('S256', $q['code_challenge_method']);
        $this->assertArrayNotHasKey('client_secret', $q, 'the secret never goes in a URL');
    }

    public function test_a_rep_cannot_start_and_an_unconfigured_platform_says_it_is_the_platform(): void
    {
        $rep = $this->makeUser($this->a['tenant'], Role::Sales);
        $this->actingAs($rep)->postJson('/api/v1/integrations/mailbox/gmail/authorize')->assertForbidden();

        config(['integrations.mailbox_google.client_id' => null]);
        $this->actingAs($this->a['admin'])->postJson('/api/v1/integrations/mailbox/gmail/authorize')->assertStatus(503);

        $row = collect($this->actingAs($this->a['admin'])->getJson('/api/v1/integrations/mailbox')->json('data.providers'))->firstWhere('key', 'gmail');
        $this->assertFalse($row['platform_configured']);
    }

    public function test_an_unknown_provider_is_not_found(): void
    {
        $this->actingAs($this->a['admin'])->postJson('/api/v1/integrations/mailbox/yahoo/authorize')->assertNotFound();
    }

    // ------------------------------------------------------------ coming back

    public function test_a_completed_consent_stores_encrypted_tokens_and_the_address_the_provider_names(): void
    {
        [$state] = $this->start($this->a, 'gmail');

        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29.a', 'refresh_token' => '1//r', 'expires_in' => 3599, 'scope' => 'https://www.googleapis.com/auth/gmail.send https://www.googleapis.com/auth/gmail.readonly']),
            'gmail.googleapis.com/gmail/v1/users/me/profile' => Http::response(['emailAddress' => 'Sales@Alpha.Example']),
        ]);

        $this->get('/api/v1/oauth/mailbox/gmail/callback?code=4/abc&state='.urlencode($state))
            ->assertRedirectContains('https://app.example.test/integrations?mailbox=gmail&result=connected');

        // The verifier left with the request: the provider must have been given the one the start created.
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'oauth2.googleapis.com/token')
            && ($r['code_verifier'] ?? '') !== '' && $r['code'] === '4/abc' && $r['client_secret'] === 'gmail-secret');

        $connection = Integration::withoutGlobalScopes()->where('tenant_id', $this->a['tenant']->id)->where('provider', 'gmail')->firstOrFail();
        $this->assertSame(Integration::CONNECTED, $connection->status);
        $this->assertSame('1//r', $connection->credentials['refresh_token']);
        $this->assertSame('sales@alpha.example', $connection->config['address']);
        $this->assertNotEmpty($connection->config['inbound_cursor'], 'history before connecting is never imported');

        // At rest the credentials are ciphertext, never the token.
        $raw = (string) \DB::table('integrations')->where('id', $connection->id)->value('credentials');
        $this->assertStringNotContainsString('1//r', $raw);

        $this->assertTrue(AuditLog::withoutGlobalScopes()->where('tenant_id', $this->a['tenant']->id)->where('action', 'mailbox.connected')->exists());

        // Never in anything the API says.
        $this->actingAs($this->a['admin'])->getJson('/api/v1/integrations/mailbox')
            ->assertOk()->assertJsonPath('data.active', 'gmail')
            ->assertJsonMissingPath('data.providers.0.credentials');
        $this->assertStringNotContainsString('1//r', $this->actingAs($this->a['admin'])->getJson('/api/v1/integrations/mailbox')->getContent());
    }

    public function test_the_return_lands_in_the_state_workspace_only_and_another_workspace_sees_nothing(): void
    {
        [$state] = $this->start($this->a, 'gmail');

        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'a', 'refresh_token' => 'r', 'expires_in' => 3600, 'scope' => 'https://www.googleapis.com/auth/gmail.send https://www.googleapis.com/auth/gmail.readonly']),
            'gmail.googleapis.com/gmail/v1/users/me/profile' => Http::response(['emailAddress' => 'sales@alpha.example']),
        ]);
        $this->get('/api/v1/oauth/mailbox/gmail/callback?code=c&state='.urlencode($state));

        $this->assertSame(0, Integration::withoutGlobalScopes()->where('tenant_id', $this->b['tenant']->id)->whereIn('provider', ['gmail', 'outlook'])->count());

        $seenByB = $this->actingAs($this->b['admin'])->getJson('/api/v1/integrations/mailbox')->assertOk();
        $seenByB->assertJsonPath('data.active', null);
        $this->assertNull(collect($seenByB->json('data.providers'))->firstWhere('key', 'gmail')['address']);
        $this->assertStringNotContainsString('alpha.example', $seenByB->getContent());
    }

    public function test_a_forged_tampered_or_wrong_provider_state_stores_nothing(): void
    {
        [$state] = $this->start($this->a, 'gmail');
        Http::fake();

        foreach (['', 'garbage', strrev($state), encrypt(['tenant' => $this->a['tenant']->id, 'user' => $this->a['admin']->id, 'provider' => 'gmail', 'issued' => now()->timestamp, 'nonce' => 'never-started'])] as $bad) {
            $this->get('/api/v1/oauth/mailbox/gmail/callback?code=c&state='.urlencode($bad))->assertRedirectContains('result=error&reason=invalid_state');
        }

        // A state started for Gmail does not complete an Outlook connection.
        $this->get('/api/v1/oauth/mailbox/outlook/callback?code=c&state='.urlencode($state))->assertRedirectContains('reason=invalid_state');

        $this->assertSame(0, Integration::withoutGlobalScopes()->whereIn('provider', ['gmail', 'outlook'])->count());
        Http::assertNothingSent();
    }

    public function test_an_expired_state_is_refused(): void
    {
        [$state] = $this->start($this->a, 'gmail');
        $this->travel(20)->minutes();
        Http::fake();

        $this->get('/api/v1/oauth/mailbox/gmail/callback?code=c&state='.urlencode($state))->assertRedirectContains('reason=invalid_state');
        Http::assertNothingSent();
    }

    public function test_a_state_cannot_be_used_twice(): void
    {
        [$state] = $this->start($this->a, 'gmail');

        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'a', 'refresh_token' => 'r', 'expires_in' => 3600, 'scope' => 'https://www.googleapis.com/auth/gmail.send https://www.googleapis.com/auth/gmail.readonly']),
            'gmail.googleapis.com/gmail/v1/users/me/profile' => Http::response(['emailAddress' => 'sales@alpha.example']),
        ]);

        $this->get('/api/v1/oauth/mailbox/gmail/callback?code=c&state='.urlencode($state))->assertRedirectContains('result=connected');
        $this->get('/api/v1/oauth/mailbox/gmail/callback?code=c&state='.urlencode($state))->assertRedirectContains('reason=invalid_state');
    }

    public function test_a_declined_consent_and_a_person_removed_in_between_store_nothing(): void
    {
        [$state] = $this->start($this->a, 'gmail');
        Http::fake();
        $this->get('/api/v1/oauth/mailbox/gmail/callback?error=access_denied&state='.urlencode($state))->assertRedirectContains('reason=declined');

        [$state] = $this->start($this->a, 'gmail');
        $this->a['admin']->forceFill(['is_active' => false])->save();
        $this->get('/api/v1/oauth/mailbox/gmail/callback?code=c&state='.urlencode($state))->assertRedirectContains('reason=invalid_state');

        $this->assertSame(0, Integration::withoutGlobalScopes()->whereIn('provider', ['gmail', 'outlook'])->count());
        Http::assertNothingSent();
    }

    public function test_a_grant_without_a_refresh_token_or_with_a_scope_unticked_is_refused_not_stored(): void
    {
        [$state] = $this->start($this->a, 'gmail');
        Http::fake(['oauth2.googleapis.com/token' => Http::response(['access_token' => 'a', 'expires_in' => 3600])]);
        $this->get('/api/v1/oauth/mailbox/gmail/callback?code=c&state='.urlencode($state))->assertRedirectContains('reason=no_refresh_token');

        $this->assertSame(0, Integration::withoutGlobalScopes()->whereIn('provider', ['gmail', 'outlook'])->count());
    }

    public function test_a_consent_with_the_read_scope_unticked_is_refused_not_stored(): void
    {
        [$state] = $this->start($this->a, 'gmail');
        Http::fake(['oauth2.googleapis.com/token' => Http::response(['access_token' => 'a', 'refresh_token' => 'r', 'expires_in' => 3600, 'scope' => 'https://www.googleapis.com/auth/gmail.send'])]);

        $this->get('/api/v1/oauth/mailbox/gmail/callback?code=c&state='.urlencode($state))->assertRedirectContains('reason=insufficient_scope');

        $this->assertSame(0, Integration::withoutGlobalScopes()->whereIn('provider', ['gmail', 'outlook'])->count());
    }

    public function test_connecting_outlook_replaces_a_connected_gmail_and_says_so_in_the_trail(): void
    {
        $this->connect($this->a, 'gmail');
        [$state] = $this->start($this->a, 'outlook');

        Http::fake([
            'login.microsoftonline.com/common/oauth2/v2.0/token' => Http::response(['access_token' => 'ms-a', 'refresh_token' => 'ms-r', 'expires_in' => 3600, 'scope' => 'Mail.Send Mail.Read User.Read offline_access']),
            'graph.microsoft.com/v1.0/me*' => Http::response(['mail' => 'sales@alpha.example', 'displayName' => 'Alpha Sales']),
            'oauth2.googleapis.com/revoke' => Http::response('', 200),
        ]);

        $this->get('/api/v1/oauth/mailbox/outlook/callback?code=c&state='.urlencode($state))->assertRedirectContains('result=connected');

        $gmail = Integration::withoutGlobalScopes()->where('tenant_id', $this->a['tenant']->id)->where('provider', 'gmail')->first();
        $this->assertSame(Integration::NOT_CONNECTED, $gmail->status);
        $this->assertEmpty($gmail->credentials);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'oauth2.googleapis.com/revoke'));
        $this->assertTrue(AuditLog::withoutGlobalScopes()->where('tenant_id', $this->a['tenant']->id)->where('action', 'mailbox.replaced')->exists());

        $this->actingAs($this->a['admin'])->getJson('/api/v1/integrations/mailbox')->assertJsonPath('data.active', 'outlook');
    }

    // ----------------------------------------------------------------- tokens

    public function test_an_expiring_token_is_renewed_ahead_of_time_and_microsofts_rotated_refresh_token_is_kept(): void
    {
        $connection = $this->connect($this->a, 'outlook', ['expires_at' => now()->addSeconds(30)->toIso8601String()]);

        Http::fake(['login.microsoftonline.com/common/oauth2/v2.0/token' => Http::response(['access_token' => 'ms-new', 'refresh_token' => 'ms-rotated', 'expires_in' => 3600])]);

        $token = $this->asTenant($this->a['tenant'], fn () => app(MailboxTokens::class)->accessToken($connection));

        $this->assertSame('ms-new', $token);
        $this->assertSame('ms-rotated', $connection->fresh()->credentials['refresh_token']);
        Http::assertSent(fn (Request $r) => $r['grant_type'] === 'refresh_token' && $r['refresh_token'] === 'refresh-live');
    }

    public function test_a_withdrawn_grant_marks_the_mailbox_for_reconnecting_and_mail_falls_back_to_the_platform_door(): void
    {
        $connection = $this->connect($this->a, 'gmail', ['expires_at' => now()->subMinute()->toIso8601String()]);
        Http::fake(['oauth2.googleapis.com/token' => Http::response(['error' => 'invalid_grant'], 400)]);

        $this->assertNull($this->asTenant($this->a['tenant'], fn () => app(MailboxTokens::class)->accessToken($connection)));

        $connection->refresh();
        $this->assertSame(Integration::ERROR, $connection->status);
        $this->assertSame('reauth_required', $connection->last_error);
        $this->assertTrue(Mailbox::needsReconnect($connection));

        $this->assertNull($this->asTenant($this->a['tenant'], fn () => app(EmailManager::class)->mailbox()));

        $row = collect($this->actingAs($this->a['admin'])->getJson('/api/v1/integrations/mailbox')->json('data.providers'))->firstWhere('key', 'gmail');
        $this->assertTrue($row['needs_reconnect']);
    }

    public function test_a_provider_that_cannot_be_reached_leaves_the_connection_connected(): void
    {
        $connection = $this->connect($this->a, 'gmail', ['expires_at' => now()->subMinute()->toIso8601String()]);
        Http::fake(['oauth2.googleapis.com/token' => Http::response('', 503)]);

        $this->assertNull($this->asTenant($this->a['tenant'], fn () => app(MailboxTokens::class)->accessToken($connection)));
        $this->assertSame(Integration::CONNECTED, $connection->fresh()->status);
    }

    // ---------------------------------------------------------------- sending

    public function test_a_lead_email_leaves_through_the_gmail_api_from_the_connected_address(): void
    {
        $this->connect($this->a, 'gmail');
        $lead = $this->lead($this->a);

        Http::fake([
            'gmail.googleapis.com/gmail/v1/users/me/messages/send' => Http::response(['id' => 'g-sent-1', 'threadId' => 't']),
            'gmail.googleapis.com/gmail/v1/users/me/messages/g-sent-1*' => Http::response(['payload' => ['headers' => [['name' => 'Message-ID', 'value' => '<stamped-by-gmail@mail.gmail.com>']]]]),
        ]);

        $message = $this->asTenant($this->a['tenant'], fn () => app(EmailSender::class)->send($lead, 'تفاصيل المشروع', 'مرحبًا نوف'));
        (new SendEmailMessage($message->id))->handle(...$this->handlerArgs());

        $message->refresh();
        $this->assertSame(MessageStatus::Sent, $message->status);
        $this->assertSame('gmail', $message->provider);
        // What the customer's reply will point to is the id Gmail actually stamped.
        $this->assertSame('stamped-by-gmail@mail.gmail.com', $message->provider_message_id);

        Http::assertSent(function (Request $r) {
            if (! str_ends_with($r->url(), '/messages/send')) {
                return false;
            }

            $mime = base64_decode(strtr($r['raw'], '-_', '+/'));

            return str_contains($mime, 'sales@alpha.example')
                && str_contains($mime, 'nouf@customer.example')
                && str_contains($mime, 'List-Unsubscribe:')
                && ! str_contains($mime, 'Reply-To:');
        });
    }

    public function test_a_lead_email_leaves_through_graph_as_mime_with_its_headers(): void
    {
        $this->connect($this->a, 'outlook');
        $lead = $this->lead($this->a);
        Http::fake(['graph.microsoft.com/v1.0/me/sendMail' => Http::response('', 202)]);

        $message = $this->asTenant($this->a['tenant'], fn () => app(EmailSender::class)->send($lead, 'متابعة', 'مرحبًا'));
        (new SendEmailMessage($message->id))->handle(...$this->handlerArgs());

        $this->assertSame(MessageStatus::Sent, $message->fresh()->status);
        $this->assertSame('outlook', $message->fresh()->provider);

        Http::assertSent(function (Request $r) {
            if (! str_ends_with($r->url(), '/me/sendMail')) {
                return false;
            }

            $mime = base64_decode($r->body());

            return str_contains($r->header('Content-Type')[0] ?? '', 'text/plain')
                && str_contains($mime, 'sales@alpha.example')
                && str_contains($mime, 'Message-ID:')
                && str_contains($mime, 'List-Unsubscribe-Post:');
        });
    }

    public function test_a_provider_refusal_is_final_but_a_busy_provider_is_retried(): void
    {
        $this->connect($this->a, 'gmail');
        $lead = $this->lead($this->a);

        Http::fake(['gmail.googleapis.com/gmail/v1/users/me/messages/send' => Http::sequence()
            ->push(['error' => ['message' => 'Invalid To header']], 400)
            ->push('', 503)]);
        $bad = $this->asTenant($this->a['tenant'], fn () => app(EmailSender::class)->send($lead, 'أ', 'ب'));
        (new SendEmailMessage($bad->id))->handle(...$this->handlerArgs());
        $this->assertSame(MessageStatus::Failed, $bad->fresh()->status);
        $this->assertSame('rejected', $bad->fresh()->failure_code);

        Bus::fake([SendEmailMessage::class]);
        $busy = $this->asTenant($this->a['tenant'], fn () => app(EmailSender::class)->send($lead, 'ج', 'د'));
        (new SendEmailMessage($busy->id))->handle(...$this->handlerArgs());
        $this->assertSame(MessageStatus::Pending, $busy->fresh()->status, 'a 503 is worth another go');
        $this->assertSame(1, $busy->fresh()->attempts);
    }

    public function test_the_test_button_sends_to_the_admin_and_is_recorded(): void
    {
        $this->connect($this->a, 'gmail');
        Http::fake([
            'gmail.googleapis.com/gmail/v1/users/me/messages/send' => Http::response(['id' => 'x']),
            'gmail.googleapis.com/gmail/v1/users/me/messages/x*' => Http::response([]),
        ]);

        $this->actingAs($this->a['admin'])->postJson('/api/v1/integrations/mailbox/gmail/test')->assertOk()->assertJsonPath('data.sent_to', $this->a['admin']->email);

        $this->assertTrue(CommissioningRun::withoutGlobalScopes()->where('tenant_id', $this->a['tenant']->id)->where('key', 'mailbox')->where('ok', true)->exists());
        $this->actingAs($this->a['admin'])->postJson('/api/v1/integrations/mailbox/outlook/test')->assertStatus(422);
    }

    // ---------------------------------------------------------------- reading

    public function test_a_customers_reply_is_written_into_their_lead_once(): void
    {
        $connection = $this->connect($this->a, 'gmail');
        $lead = $this->lead($this->a);
        $this->fakeGmailInbox([$this->gmailMessage('g1', 'Nouf@Customer.Example', "نعم أرغب بزيارة الموقع\n\nOn Mon, 3 Mar 2026, Alpha wrote:\n> تفاصيل")]);

        $result = $this->asTenant($this->a['tenant'], fn () => app(MailboxInbox::class)->sync($connection));
        $this->assertSame(1, $result['recorded']);

        $reply = $this->asTenant($this->a['tenant'], fn () => LeadMessage::where('lead_id', $lead->id)->where('direction', MessageDirection::Inbound->value)->firstOrFail());
        $this->assertSame(MessageChannel::Email, $reply->channel);
        $this->assertSame('gmail', $reply->provider);
        $this->assertSame('g1', $reply->provider_message_id);
        $this->assertSame('نعم أرغب بزيارة الموقع', $reply->body, 'the quoted thread is not part of the reply');
        $this->assertNotNull($this->asTenant($this->a['tenant'], fn () => $lead->fresh()->first_response_at));

        // The same message read again (an overlapping sync) is the same message.
        $this->fakeGmailInbox([$this->gmailMessage('g1', 'nouf@customer.example', 'نعم')]);
        $again = $this->asTenant($this->a['tenant'], fn () => app(MailboxInbox::class)->sync($connection->fresh()));
        $this->assertSame(0, $again['recorded']);
        $this->assertSame(1, $this->asTenant($this->a['tenant'], fn () => LeadMessage::where('lead_id', $lead->id)->where('direction', MessageDirection::Inbound->value)->count()));
        $this->assertNotNull($connection->fresh()->last_synced_at);
        Event::assertDispatchedTimes(LeadReplied::class, 1);
    }

    public function test_a_sender_who_is_a_lead_of_another_workspace_is_not_written_anywhere(): void
    {
        $connection = $this->connect($this->a, 'gmail');
        // Only workspace B knows this person.
        $leadOfB = $this->lead($this->b, 'only-in-b@customer.example');
        $this->fakeGmailInbox([$this->gmailMessage('g2', 'only-in-b@customer.example', 'مرحبا')]);

        $result = $this->asTenant($this->a['tenant'], fn () => app(MailboxInbox::class)->sync($connection));

        $this->assertSame(0, $result['recorded']);
        $this->assertSame(1, $result['unmatched']);
        $this->assertSame(0, LeadMessage::withoutGlobalScopes()->where('lead_id', $leadOfB->id)->count());
        $this->assertSame(0, LeadMessage::withoutGlobalScopes()->where('provider', 'gmail')->count());
    }

    public function test_automatic_mail_the_workspaces_own_mail_and_strangers_are_left_alone(): void
    {
        $connection = $this->connect($this->a, 'gmail');
        $this->lead($this->a);
        $this->fakeGmailInbox([
            $this->gmailMessage('auto', 'nouf@customer.example', 'خارج المكتب', [['name' => 'Auto-Submitted', 'value' => 'auto-replied']]),
            $this->gmailMessage('bulk', 'nouf@customer.example', 'نشرة', [['name' => 'Precedence', 'value' => 'bulk']]),
            $this->gmailMessage('own', 'sales@alpha.example', 'من نفسي'),
            $this->gmailMessage('stranger', 'nobody@elsewhere.example', 'من؟'),
        ]);

        $result = $this->asTenant($this->a['tenant'], fn () => app(MailboxInbox::class)->sync($connection));

        $this->assertSame(0, $result['recorded']);
        $this->assertSame(3, $result['skipped']);
        $this->assertSame(1, $result['unmatched']);
    }

    public function test_when_two_leads_share_an_address_the_thread_decides(): void
    {
        $connection = $this->connect($this->a, 'gmail');
        $first = $this->lead($this->a, 'shared@customer.example', 'الأول');
        $second = $this->lead($this->a, 'shared@customer.example', 'الثاني', '+966552220000');
        $this->asTenant($this->a['tenant'], fn () => LeadMessage::create([
            'lead_id' => $first->id, 'direction' => MessageDirection::Outbound, 'channel' => MessageChannel::Email, 'provider' => 'gmail',
            'provider_message_id' => 'ours-1@alpha.example', 'message_type' => 'text', 'subject' => 's', 'body' => 'b', 'status' => MessageStatus::Sent,
        ]));
        $this->fakeGmailInbox([$this->gmailMessage('g3', 'shared@customer.example', 'ردي', [['name' => 'In-Reply-To', 'value' => '<ours-1@alpha.example>']])]);

        $this->asTenant($this->a['tenant'], fn () => app(MailboxInbox::class)->sync($connection));

        $this->assertSame(1, LeadMessage::withoutGlobalScopes()->where('lead_id', $first->id)->where('direction', 'inbound')->count());
        $this->assertSame(0, LeadMessage::withoutGlobalScopes()->where('lead_id', $second->id)->where('direction', 'inbound')->count());
    }

    public function test_outlook_replies_are_read_from_graph_and_the_cursor_moves_forward(): void
    {
        $connection = $this->connect($this->a, 'outlook');
        $lead = $this->lead($this->a);
        $at = now()->subMinutes(5)->utc();

        Http::fake(['graph.microsoft.com/v1.0/me/mailFolders/inbox/messages*' => Http::response(['value' => [[
            'id' => 'AAMk-1',
            'subject' => 'Re: تفاصيل',
            'from' => ['emailAddress' => ['address' => 'nouf@customer.example']],
            'receivedDateTime' => $at->format('Y-m-d\TH:i:s\Z'),
            'uniqueBody' => ['contentType' => 'text', 'content' => 'أحتاج عرض سعر'],
            'internetMessageId' => '<graph-1@outlook.com>',
            'internetMessageHeaders' => [['name' => 'In-Reply-To', 'value' => '<ours@alpha.example>']],
        ]]])]);

        $result = $this->asTenant($this->a['tenant'], fn () => app(MailboxInbox::class)->sync($connection));

        $this->assertSame(1, $result['recorded']);
        $reply = LeadMessage::withoutGlobalScopes()->where('lead_id', $lead->id)->where('direction', 'inbound')->firstOrFail();
        $this->assertSame('outlook', $reply->provider);
        $this->assertSame('AAMk-1', $reply->provider_message_id);
        $this->assertSame('أحتاج عرض سعر', $reply->body);
        $this->assertSame($at->timestamp, Carbon::parse($connection->fresh()->config['inbound_cursor'])->timestamp);

        Http::assertSent(fn (Request $r) => str_contains(urldecode($r->url()), 'receivedDateTime ge') && ($r->header('Prefer')[0] ?? '') === 'outlook.body-content-type="text"');
    }

    public function test_a_refused_read_backs_off_and_a_withdrawn_grant_needs_reconnecting(): void
    {
        $connection = $this->connect($this->a, 'gmail');
        Http::fake(['gmail.googleapis.com/gmail/v1/users/me/messages*' => Http::response('', 500)]);

        $result = $this->asTenant($this->a['tenant'], fn () => app(MailboxInbox::class)->sync($connection));
        $this->assertSame('sync_failed', $result['failed']);
        $connection->refresh();
        $this->assertSame(Integration::CONNECTED, $connection->status);
        $this->assertTrue($connection->isBackingOff());

    }

    public function test_a_read_refused_for_scope_needs_reconnecting(): void
    {
        $connection = $this->connect($this->a, 'gmail');
        Http::fake(['gmail.googleapis.com/gmail/v1/users/me/messages*' => Http::response('', 403)]);

        $result = $this->asTenant($this->a['tenant'], fn () => app(MailboxInbox::class)->sync($connection));

        $this->assertSame('insufficient_scope', $result['failed']);
        $this->assertTrue(Mailbox::needsReconnect($connection->fresh()));
    }

    public function test_the_sync_now_button_reads_and_reports(): void
    {
        $this->connect($this->a, 'gmail');
        $this->lead($this->a);
        $this->fakeGmailInbox([$this->gmailMessage('g9', 'nouf@customer.example', 'تمام')]);

        $this->actingAs($this->a['admin'])->postJson('/api/v1/integrations/mailbox/gmail/sync')->assertOk()->assertJsonPath('data.recorded', 1);
        $this->actingAs($this->a['admin'])->postJson('/api/v1/integrations/mailbox/outlook/sync')->assertStatus(422);
    }

    public function test_the_schedule_queues_only_mailboxes_that_can_be_read(): void
    {
        Bus::fake([SyncMailbox::class]);
        $ok = $this->connect($this->a, 'gmail');
        $broken = $this->connect($this->b, 'outlook');
        $broken->forceFill(['status' => Integration::ERROR, 'last_error' => 'reauth_required'])->save();

        $this->artisan('leadflow:sync-mailboxes')->assertSuccessful();

        Bus::assertDispatched(SyncMailbox::class, 1);
        Bus::assertDispatched(SyncMailbox::class, fn (SyncMailbox $job) => (fn () => $this->integrationId)->call($job) === $ok->id);
    }

    // ---------------------------------------------------------------- the rest

    public function test_disconnecting_hands_google_the_token_back_and_drops_ours(): void
    {
        $this->connect($this->a, 'gmail');
        Http::fake(['oauth2.googleapis.com/revoke' => Http::response('', 200)]);

        $this->actingAs($this->a['admin'])->deleteJson('/api/v1/integrations/mailbox/gmail')->assertOk()->assertJsonPath('data.active', null);

        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/revoke') && $r['token'] === 'refresh-live');
        $row = Integration::withoutGlobalScopes()->where('tenant_id', $this->a['tenant']->id)->where('provider', 'gmail')->first();
        $this->assertSame(Integration::NOT_CONNECTED, $row->status);
        $this->assertEmpty($row->credentials);
    }

    public function test_one_workspace_cannot_disconnect_or_test_anothers_mailbox(): void
    {
        $this->connect($this->a, 'gmail');
        Http::fake();

        // B's admin addresses "gmail": B has none, and A's is out of reach by the scope alone.
        $this->actingAs($this->b['admin'])->deleteJson('/api/v1/integrations/mailbox/gmail')->assertOk();
        $this->actingAs($this->b['admin'])->postJson('/api/v1/integrations/mailbox/gmail/test')->assertStatus(422);

        $this->assertSame(Integration::CONNECTED, Integration::withoutGlobalScopes()->where('tenant_id', $this->a['tenant']->id)->where('provider', 'gmail')->value('status'));
        Http::assertNothingSent();
    }

    public function test_the_health_report_says_whose_move_it_is_and_what_counts_as_proof(): void
    {
        $report = fn (array $t) => $this->asTenant($t['tenant'], fn () => collect(app(IntegrationHealthReport::class)->all())->firstWhere('key', 'mailbox'));

        config(['integrations.mailbox_google.client_id' => null, 'integrations.mailbox_microsoft.client_id' => null]);
        $this->assertSame('platform_not_configured', $report($this->a)['blocker']);

        config(['integrations.mailbox_google.client_id' => 'x']);
        $this->assertSame('not_connected', $report($this->a)['blocker']);

        $connection = $this->connect($this->a, 'gmail');
        $row = $report($this->a);
        $this->assertSame('awaiting_first_event', $row['blocker']);
        $this->assertSame(IntegrationHealthReport::IMPLEMENTED, $row['verification'], 'a connection is not proof');

        $lead = $this->lead($this->a);
        $this->asTenant($this->a['tenant'], fn () => app(InboundEmailRecorder::class)->record($lead, 'gmail', 'real-1', 'Re', 'نعم'));
        $this->assertSame(IntegrationHealthReport::EXTERNALLY_VERIFIED, $report($this->a)['verification']);
        // Workspace B has nothing of the sort, whatever A has.
        $this->assertSame('not_connected', $report($this->b)['blocker']);

        $connection->forceFill(['status' => Integration::ERROR, 'last_error' => 'reauth_required'])->save();
        $this->assertTrue($report($this->a)['needs_reconnect']);
    }

    public function test_the_platform_console_can_hold_the_apps_credentials(): void
    {
        foreach (['mailbox.google_client_id', 'mailbox.google_client_secret', 'mailbox.microsoft_client_id', 'mailbox.microsoft_client_secret', 'mailbox.microsoft_tenant'] as $key) {
            $this->assertTrue(PlatformSettings::known($key), $key);
        }

        $this->assertSame(PlatformSettings::SECRET, PlatformSettings::type('mailbox.google_client_secret'));
        $this->assertContains('mailbox', PlatformSettings::groups());
        $this->assertTrue(app(MailboxOAuth::class)->configured('gmail'));
    }

    /** @return list<object> what the job's handle() asks the container for */
    private function handlerArgs(): array
    {
        return [
            app(EmailManager::class), app(TrackedLinks::class), app(ActivityLogger::class), app(TenantContext::class),
        ];
    }
}
