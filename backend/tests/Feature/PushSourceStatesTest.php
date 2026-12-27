<?php

namespace Tests\Feature;

use App\Domain\Integrations\SyncHealthBoard;
use App\Enums\IntegrationProvider;
use App\Models\Integration;
use App\Models\Lead;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\RepositoryWebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Models\WebhookLog;
use App\Models\WhatsappEvent;
use App\Services\Leads\LeadIngestionService;
use App\Services\Whatsapp\InboundWhatsappProcessor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Sources that call us (a form's webhook, Snapchat, WhatsApp, e-mail replies, GitHub): what each kind of bad delivery
 * looks like on the board, by its own name. A refused secret, a signature that is old, a body nobody can read, our own
 * failure and a repeat are five different things; the board must not fold them into one "error" or into "nothing".
 * Two workspaces throughout: what one is sent never shows in the other.
 */
class PushSourceStatesTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    private string $secret = 'push-state-secret-0123456789abcdef';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Cache::flush();
        Event::fake(array_map(fn ($f) => 'App\\Events\\'.basename($f, '.php'), glob(app_path('Events/Lead*.php'))));
        $this->a = $this->provisionTenant('Push Alpha');
        $this->b = $this->provisionTenant('Push Beta');
    }

    private function board(array $t, string $provider, ?string $name = null): array
    {
        $board = $this->asTenant($t['tenant'], fn () => app(SyncHealthBoard::class)->build());

        return collect($board['sources'])->first(fn ($s) => $s['provider'] === $provider && ($name === null || $s['name'] === $name));
    }

    private function leads(array $t): int
    {
        return Lead::withoutGlobalScopes()->where('tenant_id', $t['tenant']->id)->count();
    }

    // ------------------------------------------------------------ a form's webhook (landing page, generic sender)

    private function formKey(array $t): string
    {
        $endpoint = $this->asTenant($t['tenant'], fn () => WebhookEndpoint::first());
        $endpoint->forceFill(['secret_hash' => Hash::make($this->secret)])->saveQuietly();

        return $endpoint->key;
    }

    private function send(string $key, array|string $body, ?string $secret = null, array $extra = [])
    {
        $raw = is_array($body) ? json_encode($body) : $body;
        $headers = ['X-Webhook-Secret' => $secret ?? $this->secret, 'Content-Type' => 'application/json'] + $extra;

        return $this->call('POST', "/api/v1/integrations/webhooks/{$key}/leads", [], [], [], $this->transformHeadersToServerVars($headers), $raw);
    }

    public function test_a_wrong_secret_is_one_logged_refusal_a_minute_and_reads_as_refused_only_for_that_workspace(): void
    {
        $keyA = $this->formKey($this->a);
        $this->formKey($this->b);

        foreach ([1, 2, 3] as $i) {
            $this->send($keyA, ['name' => 'X', 'mobile' => '0512345678'], 'wrong-'.$i)->assertStatus(401);
        }

        $rows = $this->asTenant($this->a['tenant'], fn () => WebhookLog::query()->where('status', 'rejected')->count());
        $this->assertSame(1, $rows, 'three wrong secrets in a minute are one logged row, not three');

        $board = $this->board($this->a, 'generic_webhook');
        $this->assertSame('failing', $board['delivery']['status']);
        $this->assertSame('signature_rejected', $board['delivery']['reason']);
        $this->assertSame(1, $board['inbound']['refused']['count']);

        $other = $this->board($this->b, 'generic_webhook');
        $this->assertSame('never', $other['delivery']['status']);
        $this->assertNull($other['inbound']['refused']['count'], 'a dash, not a zero, where nothing was counted');
        $this->assertSame(0, $this->leads($this->a) + $this->leads($this->b));

        // The next good delivery ends the refusal state: it is what is wrong right now that is shown.
        $this->travel(2)->seconds();
        $this->send($keyA, ['name' => 'Good', 'mobile' => '0512345678'])->assertOk();
        $this->assertSame('ok', $this->board($this->a, 'generic_webhook')['delivery']['status']);
        $this->assertSame(1, $this->leads($this->a));
    }

    public function test_a_body_nobody_can_read_is_malformed_not_silence_and_not_a_lead(): void
    {
        $key = $this->formKey($this->a);
        $this->formKey($this->b);

        $this->send($key, '{"not json')->assertStatus(422);
        $this->send($key, ['note' => 'no way to reach anybody'])->assertStatus(422);

        $board = $this->board($this->a, 'generic_webhook');
        $this->assertSame('partial', $board['delivery']['status']);
        $this->assertSame('payload_malformed', $board['delivery']['reason']);
        $this->assertSame(1, $board['inbound']['malformed']['count'], 'logged at most once a minute');
        $this->assertSame(0, $this->leads($this->a));
        $this->assertNull($this->board($this->b, 'generic_webhook')['inbound']['malformed']['count']);
    }

    public function test_the_same_person_sent_twice_is_a_duplicate_on_the_board_and_one_lead_and_never_a_failure(): void
    {
        $key = $this->formKey($this->a);
        $this->send($key, ['name' => 'Twice', 'mobile' => '0512345678'])->assertOk();
        $this->travel(2)->seconds();
        $this->send($key, ['name' => 'Twice', 'mobile' => '+966 51 234 5678'])->assertOk();

        $board = $this->board($this->a, 'generic_webhook');
        $this->assertSame(1, $this->leads($this->a));
        $this->assertSame('ok', $board['delivery']['status']);
        $this->assertSame(1, $board['inbound']['duplicate']['count']);
    }

    public function test_a_signed_delivery_sent_again_is_a_replay_answered_and_not_ingested_twice(): void
    {
        $key = $this->formKey($this->a);
        $endpoint = $this->asTenant($this->a['tenant'], fn () => WebhookEndpoint::first());
        $signing = 'signing-key-0123456789abcdef0123456789abcd';
        $endpoint->forceFill(['signing_key' => $signing])->saveQuietly();
        $body = json_encode(['name' => 'Replay', 'mobile' => '0512345678']);
        $at = time();
        $headers = ['X-Mohtam-Timestamp' => (string) $at, 'X-Mohtam-Signature' => 'sha256='.hash_hmac('sha256', $at.'.'.$body, $signing)];

        $this->send($key, $body, null, $headers)->assertOk();
        $this->send($key, $body, null, $headers)->assertOk()->assertJsonPath('data.outcome', 'replay_ignored');

        $this->assertSame(1, $this->leads($this->a));
        $board = $this->board($this->a, 'generic_webhook');
        $this->assertSame(1, $board['inbound']['replay']['count']);
        $this->assertSame('ok', $board['delivery']['status'], 'a replay is not a refusal and not a silence');
    }

    public function test_our_own_failure_reads_as_failing_with_its_reason_and_the_sender_is_told_to_retry(): void
    {
        $key = $this->formKey($this->a);
        $this->mock(LeadIngestionService::class, fn ($m) => $m->shouldReceive('ingest')->andThrow(new \RuntimeException('database down')));

        $this->send($key, ['name' => 'Retry me', 'mobile' => '0512345678'])->assertStatus(500);

        $board = $this->board($this->a, 'generic_webhook');
        $this->assertSame('failing', $board['delivery']['status']);
        $this->assertSame('processing_failed', $board['delivery']['reason']);
        $this->assertSame(1, $this->asTenant($this->a['tenant'], fn () => WebhookLog::query()->where('status', 'failed')->count()));
        $this->assertStringNotContainsString('database down', (string) $this->asTenant($this->a['tenant'], fn () => WebhookLog::query()->where('status', 'failed')->value('error')));
    }

    // ------------------------------------------------------------ Snapchat

    private function snapchat(array $t): array
    {
        $integration = $this->asTenant($t['tenant'], fn () => Integration::create([
            'provider' => IntegrationProvider::Snapchat->value, 'name' => 'Snapchat', 'status' => Integration::CONNECTED, 'is_active' => true,
            'credentials' => ['hmac_secrets' => ['snap-secret']],
        ]));
        [$endpoint] = $this->asTenant($t['tenant'], fn () => WebhookEndpoint::issue($integration->id, 'Snapchat lead forms'));

        return [$endpoint->key, $integration];
    }

    private function snapPost(string $key, string $body, string $secret = 'snap-secret', ?int $at = null)
    {
        $t = (string) ($at ?? time());
        $server = ['HTTP_SIGNATURE' => hash_hmac('sha256', $t.'.'.$body, $secret), 'HTTP_T' => $t, 'CONTENT_TYPE' => 'application/json'];

        return $this->call('POST', "/api/v1/integrations/snapchat/webhook/{$key}", [], [], [], $server, $body);
    }

    private function snapLead(string $id, string $phone): string
    {
        return json_encode(['lead_id' => $id, 'form_id' => 'F1', 'create_time' => (string) (now()->timestamp * 1000), 'full_name' => 'Salem', 'phone_number' => $phone]);
    }

    public function test_snapchat_tells_a_bad_signature_from_an_old_one_from_an_unreadable_body_from_a_repeat(): void
    {
        [$key, $integration] = $this->snapchat($this->a);
        [, $other] = $this->snapchat($this->b);
        $good = $this->snapLead('L1', '0512345678');

        // A signature that is wrong.
        $this->snapPost($key, $good, 'not-the-secret')->assertStatus(401);
        $board = $this->board($this->a, 'snapchat');
        $this->assertSame('signature_rejected', $board['delivery']['reason']);

        // The right signature on a timestamp from months ago: a captured delivery sent again, named as such.
        $this->travel(2)->seconds();
        $this->snapPost($key, $good, 'snap-secret', time() - 90 * 86400)->assertStatus(401);
        $this->assertSame(1, $this->board($this->a, 'snapchat')['inbound']['stale']['count']);

        // Signed, but nothing in it.
        $this->travel(2)->seconds();
        $this->snapPost($key, '{}')->assertStatus(422);
        $this->assertSame(1, $this->board($this->a, 'snapchat')['inbound']['malformed']['count']);
        $this->assertNull($integration->fresh()->last_synced_at, 'nothing arrived, so nothing is stamped as received');
        $this->assertSame(0, $this->leads($this->a));

        // A good one clears the state; the same lead again is a repeat and not a second lead.
        $this->travel(2)->seconds();
        $this->snapPost($key, $good)->assertOk()->assertJsonPath('data.created', 1);
        $this->snapPost($key, $good)->assertOk()->assertJsonPath('data.skipped', 1);
        $board = $this->board($this->a, 'snapchat');
        $this->assertSame(1, $this->leads($this->a));
        $this->assertSame(1, $board['inbound']['duplicate']['count']);
        $this->assertNotContains($board['delivery']['reason'], ['signature_rejected', 'stale_delivery', 'payload_malformed']);

        // The other workspace saw none of it.
        $this->assertNull($this->board($this->b, 'snapchat')['inbound']['refused']['count']);
        $this->assertNull($this->board($this->b, 'snapchat')['inbound']['stale']['count']);
        $this->assertNull($other->fresh()->last_synced_at);
    }

    // ------------------------------------------------------------ WhatsApp

    private function whatsapp(array $t, string $phoneNumberId, string $secret): Integration
    {
        return $this->asTenant($t['tenant'], fn () => Integration::create([
            'provider' => IntegrationProvider::Whatsapp, 'name' => 'WhatsApp Business', 'status' => Integration::CONFIGURATION_REQUIRED,
            'config' => ['phone_number_id' => $phoneNumberId], 'credentials' => ['verify_token' => 'v-'.$phoneNumberId, 'app_secret' => $secret], 'is_active' => true,
        ]));
    }

    private function waPost(string $raw, ?string $secret)
    {
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        $secret !== null && $server['HTTP_X_HUB_SIGNATURE_256'] = 'sha256='.hash_hmac('sha256', $raw, $secret);

        return $this->call('POST', '/api/v1/integrations/whatsapp/webhook', [], [], [], $server, $raw);
    }

    private function waBody(string $phoneNumberId): string
    {
        return json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '1', 'changes' => [['field' => 'messages', 'value' => [
            'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => $phoneNumberId],
            'messages' => [['from' => '966551110001', 'id' => 'wamid.1', 'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => 'hi']]],
        ]]]]]]);
    }

    public function test_whatsapp_counts_a_bad_signature_and_an_unreadable_body_by_cause_and_per_workspace(): void
    {
        $this->whatsapp($this->a, '1000000001', 'secret-a');
        $this->whatsapp($this->b, '1000000002', 'secret-b');

        $this->waPost($this->waBody('1000000001'), 'forged')->assertStatus(401);
        $this->waPost($this->waBody('1000000001'), null)->assertStatus(401);
        $this->waPost('not json at all', null)->assertOk();

        $mine = fn (array $t) => $this->actingAs($t['admin'])->getJson('/api/v1/integrations/whatsapp')->assertOk()->json('data.inbound') ?? [];
        $a = $mine($this->a);
        app('auth')->forgetGuards();
        $b = $mine($this->b);

        $this->assertSame(2, $a['invalid_signature']['count']);
        $this->assertArrayNotHasKey('invalid_signature', $b, 'another workspace\'s refusals are never in this one\'s screen');
        $platform = WhatsappEvent::query()->withoutGlobalScopes()->whereNull('tenant_id')->where('outcome', 'malformed_payload')->sum('occurrences');
        $this->assertSame(1, (int) $platform, 'an unreadable body names no workspace, so it is on the platform tally only');
    }

    public function test_whatsapp_that_arrives_and_cannot_be_filed_is_counted_against_its_own_workspace(): void
    {
        $this->whatsapp($this->a, '1000000001', 'secret-a');
        $this->whatsapp($this->b, '1000000002', 'secret-b');
        $this->mock(InboundWhatsappProcessor::class, fn ($m) => $m->shouldReceive('process')->andThrow(new \RuntimeException('boom')));

        $this->waPost($this->waBody('1000000001'), 'secret-a')->assertOk();

        $a = $this->actingAs($this->a['admin'])->getJson('/api/v1/integrations/whatsapp')->json('data.inbound');
        app('auth')->forgetGuards();
        $b = $this->actingAs($this->b['admin'])->getJson('/api/v1/integrations/whatsapp')->json('data.inbound');

        $this->assertSame(1, $a['processing_failed']['count']);
        $this->assertArrayNotHasKey('processing_failed', $b);
    }

    // ------------------------------------------------------------ GitHub

    private function repository(array $t, string $secret): ProjectRepository
    {
        $connection = $this->asTenant($t['tenant'], fn () => Integration::create(['provider' => 'github', 'name' => 'GitHub', 'status' => Integration::CONNECTED, 'credentials' => ['access_token' => 'github_pat_test'], 'is_active' => true]));
        $project = $this->asTenant($t['tenant'], fn () => Project::create(['name' => 'بوابة']));

        return $this->asTenant($t['tenant'], fn () => ProjectRepository::create([
            'project_id' => $project->id, 'integration_id' => $connection->id, 'provider' => 'github', 'repository_id' => random_int(1000, 99999),
            'repository_full_name' => 'acme/portal', 'default_branch' => 'main', 'develop_branch' => 'develop', 'production_branch' => 'main',
            'webhook_key' => (string) Str::uuid(), 'webhook_secret' => $secret, 'webhook_status' => 'ok',
        ]));
    }

    private function ghPost(ProjectRepository $repo, string $body, string $secret, ?string $delivery = null)
    {
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_GITHUB_EVENT' => 'ping',
            'HTTP_X_GITHUB_DELIVERY' => $delivery ?? (string) Str::uuid(), 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, $secret)];

        return $this->call('POST', "/api/v1/integrations/github/webhook/{$repo->webhook_key}", [], [], [], $server, $body);
    }

    public function test_github_refusals_are_counted_exactly_but_stored_once_a_minute_and_an_unreadable_body_is_named(): void
    {
        $a = $this->repository($this->a, 'secret-a');
        $b = $this->repository($this->b, 'secret-b');

        foreach (range(1, 5) as $i) {
            $this->ghPost($a, '{"zen":"x"}', 'wrong')->assertStatus(401);
        }

        $this->assertSame(5, (int) ProjectRepository::withoutGlobalScopes()->find($a->id)->signature_failures, 'the count is exact');
        $this->assertSame(1, RepositoryWebhookDelivery::withoutGlobalScopes()->where('project_repository_id', $a->id)->where('status', 'rejected')->count(), 'the rows are bounded');

        $this->travel(61)->seconds();
        $this->ghPost($a, 'payload=%7B%7D', 'secret-a')->assertStatus(422);
        $row = RepositoryWebhookDelivery::withoutGlobalScopes()->where('project_repository_id', $a->id)->where('error', 'malformed_payload')->first();
        $this->assertNotNull($row);
        $this->assertTrue((bool) $row->signature_valid);
        $this->assertNull(ProjectRepository::withoutGlobalScopes()->find($a->id)->last_webhook_at, 'nothing was received');

        $this->assertSame(0, (int) ProjectRepository::withoutGlobalScopes()->find($b->id)->signature_failures);
        $this->assertSame(0, RepositoryWebhookDelivery::withoutGlobalScopes()->where('project_repository_id', $b->id)->count());
    }

    // ------------------------------------------------------------ e-mail replies

    public function test_an_empty_mail_provider_post_is_counted_on_the_platform_tally_and_still_answered(): void
    {
        config(['services.email_inbound.secret' => 'inbound-secret']);

        $this->postJson('/api/v1/integrations/email/inbound/inbound-secret', [])->assertOk();

        $this->assertSame(1, (int) WhatsappEvent::query()->withoutGlobalScopes()->where('outcome', 'email_inbound_malformed')->sum('occurrences'));
    }

    // ------------------------------------------------------------ the silence threshold is the source's own

    public function test_two_sources_of_one_kind_each_go_silent_by_their_own_number(): void
    {
        $quick = $this->asTenant($this->a['tenant'], fn () => Integration::create(['provider' => 'generic_webhook', 'name' => 'Quick form', 'status' => Integration::CONNECTED, 'is_active' => true, 'config' => []]));
        $slow = $this->asTenant($this->a['tenant'], fn () => Integration::create(['provider' => 'generic_webhook', 'name' => 'Slow form', 'status' => Integration::CONNECTED, 'is_active' => true, 'config' => []]));

        // The owner sets each number through the ordinary save, no new screen.
        $this->actingAs($this->a['admin'])->patchJson('/api/v1/integrations/'.$quick->uuid, ['config' => ['silent_after_hours' => 6]])->assertOk();
        $this->actingAs($this->a['admin'])->patchJson('/api/v1/integrations/'.$slow->uuid, ['config' => ['silent_after_hours' => 72]])->assertOk();

        foreach ([$quick, $slow] as $i) {
            [$endpoint] = $this->asTenant($this->a['tenant'], fn () => WebhookEndpoint::issue($i->id, $i->name));
            $this->asTenant($this->a['tenant'], fn () => WebhookLog::create(['tenant_id' => $this->a['tenant']->id, 'webhook_endpoint_id' => $endpoint->id, 'provider' => 'generic_webhook', 'status' => 'accepted', 'http_status' => 200, 'received_at' => now()->subHours(10)]));
        }

        $quickRow = $this->board($this->a, 'generic_webhook', 'Quick form');
        $slowRow = $this->board($this->a, 'generic_webhook', 'Slow form');

        $this->assertSame('silent', $quickRow['delivery']['status']);
        $this->assertSame(6, $quickRow['delivery']['silent_after_hours']);
        $this->assertSame('ok', $slowRow['delivery']['status']);
        $this->assertSame('ok', $slowRow['delivery']['status'], 'ten quiet hours are nothing to a source whose owner said three days');
    }
}
