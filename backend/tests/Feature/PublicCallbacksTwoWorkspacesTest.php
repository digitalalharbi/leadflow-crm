<?php

namespace Tests\Feature;

use App\Enums\IntegrationProvider;
use App\Jobs\SyncSheetSource;
use App\Models\AuditLog;
use App\Models\Integration;
use App\Models\SheetSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Two workspaces, two public callbacks.
 *
 * Meta's deauthorisation and a sheet's ping are public URLs, so they find their workspace from
 * what they carry (a signed Meta user id, a path secret) rather than from a signed-in person.
 * These tests prove that what one workspace's callback does stays inside that workspace:
 * the audit entry, the queued work, and the other workspace's token.
 */
class PublicCallbacksTwoWorkspacesTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'meta-app-secret-for-tests';

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();

        $this->a = $this->provisionTenant('Callback A');
        $this->b = $this->provisionTenant('Callback B');

        config([
            'integrations.meta.app_id' => '123456789',
            'integrations.meta.app_secret' => self::SECRET,
        ]);
    }

    private function signed(array $data): string
    {
        $payload = rtrim(strtr(base64_encode(json_encode($data + ['algorithm' => 'HMAC-SHA256'])), '+/', '-_'), '=');
        $sig = rtrim(strtr(base64_encode(hash_hmac('sha256', $payload, self::SECRET, true)), '+/', '-_'), '=');

        return $sig.'.'.$payload;
    }

    private function meta(array $workspace, string $userId): Integration
    {
        return $this->asTenant($workspace['tenant'], fn () => Integration::create([
            'provider' => 'meta',
            'name' => 'Meta',
            'status' => Integration::CONNECTED,
            'credentials' => ['access_token' => 'tok-'.$userId],
            'config' => ['meta_user_id' => $userId],
        ]));
    }

    private function sheet(array $workspace, string $name): SheetSource
    {
        return $this->asTenant($workspace['tenant'], function () use ($name) {
            $connection = Integration::create([
                'provider' => IntegrationProvider::GoogleSheets->value,
                'name' => 'Google Sheets',
                'status' => Integration::CONNECTED,
                'credentials' => ['access_token' => 'at', 'refresh_token' => 'rt'],
                'is_active' => true,
            ]);

            return SheetSource::create([
                'integration_id' => $connection->id,
                'spreadsheet_id' => 'sheet-'.$name,
                'spreadsheet_name' => $name,
                'sheet_name' => 'Leads',
                'header_row' => 1,
            ]);
        });
    }

    public function test_a_deauthorize_for_one_workspaces_person_writes_its_audit_entry_only_in_that_workspace(): void
    {
        $mine = $this->meta($this->a, '5551234');
        $theirs = $this->meta($this->b, '777');

        $this->postJson('/api/v1/integrations/meta/deauthorize', ['signed_request' => $this->signed(['user_id' => '5551234'])])
            ->assertOk();

        $this->assertSame(Integration::NOT_CONNECTED, $mine->fresh()->status);
        $this->assertSame(Integration::CONNECTED, $theirs->fresh()->status);
        $this->assertSame('tok-777', $theirs->fresh()->credentials['access_token']);

        $this->assertSame(1, AuditLog::withoutGlobalScopes()->where('tenant_id', $this->a['tenant']->id)->where('action', 'meta.deauthorized')->count());
        $this->assertSame(0, AuditLog::withoutGlobalScopes()->where('tenant_id', $this->b['tenant']->id)->where('action', 'meta.deauthorized')->count());
    }

    public function test_a_data_deletion_for_one_workspaces_person_leaves_the_other_workspace_connected_and_uncounted(): void
    {
        $mine = $this->meta($this->a, '5551234');
        $theirs = $this->meta($this->b, '777');

        $code = $this->postJson('/api/v1/integrations/meta/data-deletion', ['signed_request' => $this->signed(['user_id' => '5551234'])])
            ->assertOk()
            ->json('confirmation_code');

        $this->assertEmpty($mine->fresh()->credentials);
        $this->assertSame('tok-777', $theirs->fresh()->credentials['access_token']);
        $this->assertSame('777', $theirs->fresh()->config['meta_user_id']);

        // The status page counts one clearing and names nothing of either workspace.
        $this->get(route('meta.deletion.status', ['code' => $code]))
            ->assertOk()
            ->assertDontSee('Callback A')
            ->assertDontSee('Callback B');
    }

    public function test_the_same_person_in_two_workspaces_is_cleared_in_both_and_each_audits_its_own(): void
    {
        $inA = $this->meta($this->a, '4242');
        $inB = $this->meta($this->b, '4242');

        $this->postJson('/api/v1/integrations/meta/deauthorize', ['signed_request' => $this->signed(['user_id' => '4242'])])
            ->assertOk();

        $this->assertSame(Integration::NOT_CONNECTED, $inA->fresh()->status);
        $this->assertSame(Integration::NOT_CONNECTED, $inB->fresh()->status);

        foreach ([$this->a, $this->b] as $workspace) {
            $this->assertSame(1, AuditLog::withoutGlobalScopes()->where('tenant_id', $workspace['tenant']->id)->where('action', 'meta.deauthorized')->count());
        }
    }

    public function test_a_sheet_ping_needs_its_own_workspaces_token_and_queues_only_that_sheet(): void
    {
        Queue::fake();
        $inA = $this->sheet($this->a, 'A');
        $inB = $this->sheet($this->b, 'B');

        // B's address with A's secret, and the other way round: both are the same plain 404.
        $this->postJson("/api/v1/integrations/sheets/{$inB->uuid}/ping/{$inA->push_token}")->assertNotFound();
        $this->postJson("/api/v1/integrations/sheets/{$inA->uuid}/ping/{$inB->push_token}")->assertNotFound();
        Queue::assertNothingPushed();
        $this->assertNull($inA->fresh()->last_push_at);
        $this->assertNull($inB->fresh()->last_push_at);

        $this->postJson("/api/v1/integrations/sheets/{$inA->uuid}/ping/{$inA->push_token}")->assertOk();

        Queue::assertPushed(SyncSheetSource::class, 1);
        Queue::assertPushed(SyncSheetSource::class, fn ($job) => $job->uniqueId() === 'sheet-'.$inA->id);
        $this->assertNotNull($inA->fresh()->last_push_at);
        $this->assertNull($inB->fresh()->last_push_at);
    }

    public function test_a_ping_answers_nothing_that_tells_a_real_sheet_from_a_missing_one(): void
    {
        Queue::fake();
        $inA = $this->sheet($this->a, 'A');

        $wrongToken = $this->postJson("/api/v1/integrations/sheets/{$inA->uuid}/ping/not-the-token");
        $missing = $this->postJson('/api/v1/integrations/sheets/'.fake()->uuid().'/ping/not-the-token');

        $this->assertSame($wrongToken->getStatusCode(), $missing->getStatusCode());
        $this->assertSame($wrongToken->getContent(), $missing->getContent());
    }
}
