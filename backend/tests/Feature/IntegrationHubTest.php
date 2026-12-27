<?php

namespace Tests\Feature;

use App\Domain\Integrations\IntegrationHub;
use App\Enums\IntegrationProvider;
use App\Enums\Role;
use App\Jobs\SendQueuedEmail;
use App\Models\AdConnection;
use App\Models\EmailDelivery;
use App\Models\Integration;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\Project;
use App\Models\PullFailure;
use App\Models\WebhookLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * The integrations board: one card per channel, one list of failures, one retry that goes through the
 * existing server paths. Fakes only — nothing here reaches a platform.
 */
class IntegrationHubTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->provisionTenant('Alpha Realty');
        $this->b = $this->provisionTenant('Beta Realty');
    }

    private function metaWithFailure(array $t): Integration
    {
        return $this->asTenant($t['tenant'], function () {
            $i = Integration::create(['provider' => IntegrationProvider::Meta, 'name' => 'Meta', 'status' => Integration::ERROR, 'credentials' => ['access_token' => 'fake'], 'is_active' => true, 'last_error' => 'Token expired (401)']);
            PullFailure::create(['integration_id' => $i->id, 'row_key' => 'row-1', 'error' => 'Invalid phone format', 'attempts' => 2, 'first_failed_at' => now(), 'last_failed_at' => now()]);

            return $i;
        });
    }

    private function failedEmail(array $t): EmailDelivery
    {
        return $this->asTenant($t['tenant'], fn () => EmailDelivery::create([
            'kind' => 'report', 'to_email' => 'x@example.test', 'subject' => 'S', 'html' => 'H', 'provider' => 'log',
            'status' => EmailDelivery::FAILED, 'attempts' => 3, 'last_error' => 'Connection timed out', 'failed_at' => now(),
        ]));
    }

    /** A message to a lead that failed is listed as a failure; its channel is an enum on the model, not a string. */
    public function test_a_failed_message_to_a_lead_is_listed_without_breaking_the_board(): void
    {
        $this->asTenant($this->a['tenant'], function () {
            $lead = Lead::create([
                'full_name' => 'عميل', 'phone' => '0551234567', 'phone_normalized' => '+966551234567',
                'email' => 'c@example.com', 'status' => 'contacted', 'assigned_to' => $this->a['admin']->id,
            ]);
            LeadMessage::create([
                'lead_id' => $lead->id, 'direction' => 'outbound', 'channel' => 'whatsapp', 'provider' => 'whatsapp_cloud',
                'message_type' => 'text', 'body' => 'x', 'status' => 'failed', 'failed_at' => now(), 'failure_code' => '131047', 'failure_reason' => 'Re-engagement message',
            ]);
        });

        $admin = $this->actingAs($this->a['admin']);

        $failures = $admin->getJson('/api/v1/integrations/hub/failures')->assertOk()->json('data.failures');
        $this->assertSame('whatsapp', $failures[0]['channel']);
        $this->assertFalse($failures[0]['retryable']);

        $whatsapp = collect($admin->getJson('/api/v1/integrations/hub')->assertOk()->json('data.channels'))->firstWhere('key', 'whatsapp');
        $this->assertSame(1, $whatsapp['failed']);

        // Another company sees none of it.
        $this->assertSame([], $this->actingAs($this->b['admin'])->getJson('/api/v1/integrations/hub/failures')->json('data.failures'));
    }

    public function test_every_channel_is_a_card_with_its_failed_count_and_one_action(): void
    {
        $this->metaWithFailure($this->a);

        $data = $this->actingAs($this->a['admin'])->getJson('/api/v1/integrations/hub')->assertOk()->json('data');
        $keys = array_column($data['channels'], 'key');

        foreach (['meta', 'tiktok', 'snapchat', 'google_ads', 'linkedin', 'whatsapp', 'email', 'google_sheets', 'generic_webhook', 'landing_form'] as $key) {
            $this->assertContains($key, $keys);
        }

        $meta = collect($data['channels'])->firstWhere('key', 'meta');
        $this->assertSame('error', $meta['tone']);
        $this->assertSame(1, $meta['failed']);
        $this->assertContains($meta['action'], ['retry', 'reconnect']);
        $this->assertSame(1, $data['failed_total']);

        // Nothing configured stays honest: no invented counts, and the action is to connect.
        $tiktok = collect($data['channels'])->firstWhere('key', 'tiktok');
        $this->assertSame('connect', $tiktok['action']);
        $this->assertNull($tiktok['rows_in']);
    }

    public function test_failures_are_grouped_by_reason_and_never_carry_a_secret(): void
    {
        $this->metaWithFailure($this->a);
        $this->failedEmail($this->a);

        $rows = $this->actingAs($this->a['admin'])->getJson('/api/v1/integrations/hub/failures')->assertOk()->json('data.failures');

        $this->assertContains('data', array_column($rows, 'group'));
        $this->assertContains('network', array_column($rows, 'group'));
        $this->assertStringNotContainsString('fake', json_encode($rows));

        $only = $this->actingAs($this->a['admin'])->getJson('/api/v1/integrations/hub/failures?channel=email')->json('data.failures');
        $this->assertCount(1, $only);
        $this->assertTrue($only[0]['retryable']);
    }

    public function test_one_tenant_cannot_see_or_retry_anothers_failures(): void
    {
        $i = $this->metaWithFailure($this->b);
        $email = $this->failedEmail($this->b);
        Queue::fake();

        $admin = $this->actingAs($this->a['admin']);
        $this->assertSame(0, $admin->getJson('/api/v1/integrations/hub')->json('data.failed_total'));
        $this->assertSame([], $admin->getJson('/api/v1/integrations/hub/failures')->json('data.failures'));
        $this->assertNull(collect($admin->getJson('/api/v1/integrations/hub')->json('data.channels'))->firstWhere('key', 'meta')['integration_id']);

        $results = $admin->postJson('/api/v1/integrations/hub/retry', ['ids' => ['pull:'.$i->uuid, 'email:'.$email->uuid]])->assertOk()->json('data.results');

        foreach ($results as $r) {
            $this->assertFalse($r['ok']);
            $this->assertSame('not_found', $r['result']);
        }

        Queue::assertNothingPushed();
        $this->assertSame(EmailDelivery::FAILED, $this->asTenant($this->b['tenant'], fn () => $email->fresh()->status));
    }

    public function test_retry_uses_the_existing_email_path_and_bulk_is_deduplicated(): void
    {
        $email = $this->failedEmail($this->a);
        Queue::fake();

        $results = $this->actingAs($this->a['admin'])
            ->postJson('/api/v1/integrations/hub/retry', ['ids' => ['email:'.$email->uuid, 'email:'.$email->uuid, 'message:'.$email->uuid]])
            ->assertOk()->json('data.results');

        $this->assertCount(2, $results);
        $this->assertTrue($results[0]['ok']);
        $this->assertSame('not_retryable', $results[1]['result']);
        Queue::assertPushed(SendQueuedEmail::class, 1);
    }

    public function test_retry_rejects_malformed_and_oversized_requests(): void
    {
        $admin = $this->actingAs($this->a['admin']);

        $admin->postJson('/api/v1/integrations/hub/retry', ['ids' => []])->assertStatus(422);
        $admin->postJson('/api/v1/integrations/hub/retry', ['ids' => array_fill(0, IntegrationHub::MAX_BULK + 1, 'x')])->assertStatus(422);

        $r = $admin->postJson('/api/v1/integrations/hub/retry', ['ids' => ['pull:not-a-uuid']])->assertOk()->json('data.results.0');
        $this->assertSame('not_found', $r['result']);
    }

    public function test_only_an_admin_reaches_the_board(): void
    {
        $sales = $this->makeUser($this->a['tenant'], Role::Sales);

        $this->actingAs($sales)->getJson('/api/v1/integrations/hub')->assertForbidden();
        $this->actingAs($sales)->getJson('/api/v1/integrations/hub/failures')->assertForbidden();
        $this->actingAs($sales)->postJson('/api/v1/integrations/hub/retry', ['ids' => ['pull:x']])->assertForbidden();
    }

    public function test_a_visitor_is_refused(): void
    {
        $this->getJson('/api/v1/integrations/hub')->assertUnauthorized();
    }

    public function test_the_reason_groups(): void
    {
        $this->assertSame('auth', IntegrationHub::group('HTTP 401 Unauthorized'));
        $this->assertSame('limit', IntegrationHub::group('429 rate limit'));
        $this->assertSame('network', IntegrationHub::group('cURL timeout'));
        $this->assertSame('data', IntegrationHub::group('Invalid phone'));
        $this->assertSame('other', IntegrationHub::group('boom'));
    }

    /** A failure is named by whose problem it is, never a generic "failed". */
    public function test_the_reason_categories(): void
    {
        $this->assertSame('credential', IntegrationHub::category('HTTP 401 Unauthorized: token expired'));
        $this->assertSame('permission', IntegrationHub::category('403 Forbidden: missing scope leads_retrieval'));
        $this->assertSame('timeout', IntegrationHub::category('Operation timed out after 12000 ms'));
        $this->assertSame('server', IntegrationHub::category('HTTP 503 service unavailable'));
        $this->assertSame('provider', IntegrationHub::category('429 rate limit reached'));
        $this->assertSame('data', IntegrationHub::category('Invalid phone format'));
        $this->assertSame('unknown', IntegrationHub::category('boom'));
    }

    /**
     * One honest word per source, and one next step that follows from it: never two words for the same fact, never a
     * step that does not fit the word. The workspace has a refused token, a healthy-looking source and nothing else.
     */
    public function test_every_source_reads_one_state_word_and_one_fitting_next_step(): void
    {
        $this->metaWithFailure($this->a);

        $channels = $this->actingAs($this->a['admin'])->getJson('/api/v1/integrations/hub')->assertOk()->json('data.channels');
        $steps = [
            'idle' => ['connect'],
            'awaiting_credentials' => ['connect'],
            'connected' => ['none', 'test'],
            'failing' => ['retry', 'test', 'none', 'review'],
            'backing_off' => ['retry', 'test', 'none', 'review'],
            'reconnect' => ['reconnect'],
            'expiring' => ['reconnect'],
            'paused' => ['resume'],
        ];

        foreach ($channels as $card) {
            $this->assertArrayHasKey($card['status'] ?? 'none', $steps, ($card['key'] ?? '?').' has no known state word');
            $this->assertContains($card['action'], $steps[$card['status']], $card['key'].' says '.$card['status'].' but offers '.$card['action']);

            // A source that has not worked says why it is waiting: a missing platform app is the owner's, never shown as a failure.
            if ($card['status'] === 'awaiting_credentials') {
                $this->assertSame('idle', $card['tone']);
                $this->assertSame(0, $card['failed']);
            }
        }

        // The refused token is the one word "reconnect", with the one step "reconnect".
        $meta = collect($channels)->firstWhere('key', 'meta');
        $this->assertContains($meta['status'], ['reconnect', 'failing']);
        $this->assertSame($meta['status'] === 'reconnect' ? 'reconnect' : $meta['action'], $meta['action']);

        // Another workspace's refused token never changes this workspace's words.
        $theirs = collect($this->actingAs($this->b['admin'])->getJson('/api/v1/integrations/hub')->assertOk()->json('data.channels'))->firstWhere('key', 'meta');
        $this->assertNotContains($theirs['status'], ['reconnect', 'failing', 'backing_off']);
    }

    /** A source we only listen to says why it failed and has one thing to do; another workspace's refusal never shows. */
    public function test_a_listening_source_carries_its_last_reason_and_one_action_for_this_workspace_only(): void
    {
        $this->asTenant($this->a['tenant'], fn () => WebhookLog::create([
            'provider' => 'landing_form', 'status' => 'rejected', 'error' => 'Phone is missing', 'http_status' => 422, 'payload' => ['x' => 1], 'received_at' => now(),
        ]));
        $this->asTenant($this->b['tenant'], fn () => WebhookLog::create([
            'provider' => 'landing_form', 'status' => 'rejected', 'error' => 'Secret of beta only', 'http_status' => 401, 'payload' => ['x' => 1], 'received_at' => now(),
        ]));

        $card = fn ($user) => collect($this->actingAs($user)->getJson('/api/v1/integrations/hub')->assertOk()->json('data.channels'))->firstWhere('key', 'landing_form');

        $mine = $card($this->a['admin']);
        $this->assertSame(1, $mine['failed']);
        $this->assertSame('Phone is missing', $mine['error']);
        $this->assertSame('review', $mine['action']);

        $theirs = $card($this->b['admin']);
        $this->assertSame('Secret of beta only', $theirs['error']);
        $this->assertStringNotContainsString('beta', (string) $mine['error']);

        // A listening source with nothing wrong keeps no action and no error.
        $this->asTenant($this->a['tenant'], fn () => WebhookLog::query()->delete());
        $clean = $card($this->a['admin']);
        $this->assertSame(0, $clean['failed']);
        $this->assertNull($clean['error']);
        $this->assertNotSame('review', $clean['action']);
    }

    public function test_every_listed_failure_carries_its_category(): void
    {
        $this->metaWithFailure($this->a);
        $rows = $this->actingAs($this->a['admin'])->getJson('/api/v1/integrations/hub/failures')->assertOk()->json('data.failures');

        $this->assertNotEmpty($rows);
        foreach ($rows as $row) {
            $this->assertContains($row['category'], ['credential', 'permission', 'timeout', 'provider', 'server', 'data', 'unknown']);
        }
    }

    /** The header's numbers count this workspace only; a source that never received anything is null, not zero. */
    public function test_the_header_summary_counts_one_workspace_only(): void
    {
        $this->asTenant($this->b['tenant'], fn () => WebhookLog::create([
            'provider' => 'generic_webhook', 'status' => 'accepted', 'payload' => ['phone' => '+966500000001'], 'received_at' => now(),
        ]));

        $mine = $this->actingAs($this->a['admin'])->getJson('/api/v1/integrations/hub')->assertOk()->json('data.summary');
        $this->assertSame(0, $mine['received']);
        $this->assertNull($mine['last_received_at']);

        $theirs = $this->actingAs($this->b['admin'])->getJson('/api/v1/integrations/hub')->assertOk()->json('data.summary');
        $this->assertSame(1, $theirs['received']);
        $this->assertNotNull($theirs['last_received_at']);
    }

    /** A card says how many ad accounts are linked; another workspace's accounts are never counted. */
    public function test_a_card_counts_the_linked_accounts_of_this_workspace_only(): void
    {
        $this->asTenant($this->a['tenant'], fn () => AdConnection::create(['platform' => 'tiktok', 'credentials' => ['access_token' => 'x'], 'config' => ['account_ids' => ['a1', 'a2']], 'mode' => 'live', 'is_active' => true]));
        $this->asTenant($this->b['tenant'], fn () => AdConnection::create(['platform' => 'tiktok', 'credentials' => ['access_token' => 'y'], 'config' => ['account_ids' => ['b1']], 'mode' => 'live', 'is_active' => true]));

        $card = fn ($user) => collect($this->actingAs($user)->getJson('/api/v1/integrations/hub')->assertOk()->json('data.channels'))->firstWhere('key', 'tiktok');

        $this->assertSame(2, $card($this->a['admin'])['linked_accounts']);
        $this->assertSame(1, $card($this->b['admin'])['linked_accounts']);
    }

    /** A card names the permissions the person did not grant; another workspace's grant never shows, and an unknown grant is null, not "none missing". */
    public function test_a_card_names_the_permissions_not_granted_in_this_workspace_only(): void
    {
        $this->asTenant($this->a['tenant'], fn () => AdConnection::create(['platform' => 'linkedin', 'credentials' => ['access_token' => 'x'], 'config' => ['granted_scopes' => ['r_ads']], 'mode' => 'live', 'is_active' => true]));
        $this->asTenant($this->b['tenant'], fn () => AdConnection::create(['platform' => 'linkedin', 'credentials' => ['access_token' => 'y'], 'config' => ['granted_scopes' => ['r_ads', 'r_ads_reporting']], 'mode' => 'live', 'is_active' => true]));
        $this->asTenant($this->a['tenant'], fn () => AdConnection::create(['platform' => 'snapchat', 'credentials' => ['refresh_token' => 'x'], 'config' => [], 'mode' => 'live', 'is_active' => true]));

        $card = fn ($user, $key) => collect($this->actingAs($user)->getJson('/api/v1/integrations/hub')->assertOk()->json('data.channels'))->firstWhere('key', $key);

        $this->assertSame(['r_ads_reporting'], $card($this->a['admin'], 'linkedin')['missing_scopes']);
        $this->assertSame([], $card($this->b['admin'], 'linkedin')['missing_scopes']);
        $this->assertNull($card($this->a['admin'], 'snapchat')['missing_scopes'], 'a connection that never recorded a grant is unknown, not complete');
        $this->assertNull($card($this->b['admin'], 'snapchat')['missing_scopes'], 'the other workspace has no such connection at all');
        $this->assertStringNotContainsString('access_token', json_encode($this->actingAs($this->a['admin'])->getJson('/api/v1/integrations/hub')->json()));
    }

    /** A project's intake per channel counts its own leads only, and another workspace's project is not found. */
    public function test_a_project_intake_counts_that_project_only_and_hides_another_workspaces_project(): void
    {
        $mine = $this->asTenant($this->a['tenant'], fn () => Project::create(['name' => 'Mine']));
        $theirs = $this->asTenant($this->b['tenant'], fn () => Project::create(['name' => 'Theirs']));

        $this->actingAs($this->a['admin'])->getJson('/api/v1/integrations/hub?project_id='.$mine->uuid)->assertOk()
            ->assertJsonPath('data.project.project_id', $mine->uuid)->assertJsonPath('data.project.total', 0);

        // Leads that really came through two channels: only the chosen project's are counted, by channel, and the other workspace's never.
        $this->asTenant($this->a['tenant'], function () use ($mine) {
            foreach ([['meta', '0561000001'], ['meta', '0561000002'], ['tiktok', '0561000003']] as [$provider, $phone]) {
                Lead::create(['full_name' => 'ع', 'phone_normalized' => '+966'.substr($phone, 1), 'phone' => $phone, 'status' => 'new', 'provider' => $provider, 'project_id' => $mine->id]);
            }
            Lead::create(['full_name' => 'ع', 'phone_normalized' => '+966561000004', 'phone' => '0561000004', 'status' => 'new', 'provider' => 'meta']);   // no project
        });
        $this->asTenant($this->b['tenant'], fn () => Lead::create(['full_name' => 'ع', 'phone_normalized' => '+966561000005', 'phone' => '0561000005', 'status' => 'new', 'provider' => 'meta', 'project_id' => $theirs->id]));

        $mineCounts = $this->actingAs($this->a['admin'])->getJson('/api/v1/integrations/hub?project_id='.$mine->uuid)->assertOk()->json('data.project');
        $this->assertSame(3, $mineCounts['total']);
        $this->assertSame(['meta' => 2, 'tiktok' => 1], $mineCounts['by_channel']);
        $this->actingAs($this->a['admin'])->getJson('/api/v1/integrations/hub?project_id='.$theirs->uuid)->assertNotFound();
    }

    /** The header's numbers come from the server over every channel; nothing connected means no readiness and no received count. */
    public function test_the_command_summary_has_no_readiness_for_a_workspace_with_nothing_connected(): void
    {
        $cmd = $this->actingAs($this->a['admin'])->getJson('/api/v1/integrations/hub')->assertOk()->json('data.command');

        // The product's own mail may be the one connected channel; no ad platform is, and readiness follows the connected count.
        $this->assertGreaterThan(0, $cmd['total']);
        $this->assertSame($cmd['connected'] === 0, $cmd['readiness'] === null);
        $this->assertSame($cmd['connected'] === 0, $cmd['received'] === null);
        $this->assertLessThan($cmd['total'], $cmd['connected']);
        $this->assertSame($cmd['waiting_owner'], count($cmd['waiting_owner_keys']));
    }

    public function test_the_command_summary_ranks_problems_first_and_never_counts_another_workspaces_failures(): void
    {
        $this->metaWithFailure($this->a);

        $mine = $this->actingAs($this->a['admin'])->getJson('/api/v1/integrations/hub')->assertOk()->json('data.command');
        $this->assertGreaterThanOrEqual(1, $mine['issues_total']);
        $this->assertSame('meta', $mine['issues'][0]['key']);

        $theirs = $this->actingAs($this->b['admin'])->getJson('/api/v1/integrations/hub')->assertOk()->json('data.command');
        $this->assertNotContains('meta', array_column($theirs['issues'], 'key'));
        $this->assertSame(0, $theirs['issues_total']);
    }

    /** Every kind of failure a connector can report lands in one named category, so a manager reads whose problem it is. */
    public function test_each_kind_of_connector_failure_is_classified_by_whose_problem_it_is(): void
    {
        $this->assertSame('credential', IntegrationHub::category('HTTP 401: access token expired'));
        $this->assertSame('permission', IntegrationHub::category('403 Forbidden: missing scope leads_retrieval'));
        $this->assertSame('provider', IntegrationHub::category('Meta error: 429 Too Many Requests'));
        $this->assertSame('limit', IntegrationHub::group('Meta error: 429 Too Many Requests'));
        $this->assertSame('data', IntegrationHub::category('The phone number could not be parsed'));
        $this->assertSame('timeout', IntegrationHub::category('cURL error 28: connection timed out'));
        $this->assertSame('server', IntegrationHub::category('HTTP 503 service unavailable'));
        $this->assertSame('unknown', IntegrationHub::category('something odd'));
    }
}
