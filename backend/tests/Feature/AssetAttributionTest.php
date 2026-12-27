<?php

namespace Tests\Feature;

use App\Domain\Tracking\AttributionKeys;
use App\Models\Lead;
use App\Models\WebhookEndpoint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * A lead remembers the provider's id of the video or image it came from, only when its own payload named one. The
 * content level counts by it, a row's number equals the list it opens, another workspace's same id changes nothing, and
 * a lead that never carried the id is absent (null), not an invented zero.
 */
class AssetAttributionTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'test-secret-0123456789abcdefghij';

    private function send(array $t, array $payload): void
    {
        $endpoint = $this->asTenant($t['tenant'], fn () => WebhookEndpoint::first());
        $endpoint->forceFill(['secret_hash' => Hash::make(self::SECRET)])->saveQuietly();
        $this->withHeader('X-Webhook-Secret', self::SECRET)->postJson('/api/v1/integrations/webhooks/'.$endpoint->key.'/leads', $payload)->assertSuccessful();
    }

    private function lead(array $t, string $phone, array $attrs): Lead
    {
        return $this->asTenant($t['tenant'], fn () => Lead::create($attrs + ['full_name' => 'ع', 'phone_normalized' => '+966'.$phone, 'status' => 'new', 'platform' => 'meta', 'campaign_id' => 'C1', 'assigned_to' => $t['admin']->id]));
    }

    public function test_the_payload_keys_that_name_an_asset_and_only_those(): void
    {
        $this->assertSame('V1', AttributionKeys::asset(['video_id' => 'V1']));
        $this->assertSame('H9', AttributionKeys::asset(['Image-Hash' => 'H9']));
        $this->assertSame('M2', AttributionKeys::asset(['nested' => ['mediaId' => 'M2']]));
        // `creative_id` is an ad id in this product, a url or a name never becomes an asset.
        $this->assertNull(AttributionKeys::asset(['creative_id' => 'AD7', 'ad_name' => 'video_id', 'media_url' => 'https://x/v.mp4']));
        $this->assertNull(AttributionKeys::asset(['video_id' => '  ']));
    }

    public function test_a_webhook_lead_keeps_the_asset_id_only_when_the_payload_named_it_and_content_rows_equal_their_lists(): void
    {
        $a = $this->provisionTenant('Asset A');
        $b = $this->provisionTenant('Asset B');

        $this->send($a, ['name' => 'ا', 'phone' => '0501110001', 'platform' => 'meta', 'campaign_id' => 'C1', 'video_id' => 'V1']);
        $this->send($a, ['name' => 'ب', 'phone' => '0501110002', 'platform' => 'meta', 'campaign_id' => 'C1', 'video_id' => 'V1']);
        $this->send($a, ['name' => 'ج', 'phone' => '0501110003', 'platform' => 'meta', 'campaign_id' => 'C1', 'image_hash' => 'H9']);
        // No asset key at all, and a creative_id that is an ad id: neither becomes an asset.
        $this->send($a, ['name' => 'د', 'phone' => '0501110004', 'platform' => 'meta', 'campaign_id' => 'C1', 'creative_id' => 'AD7']);
        // Another workspace, the very same asset id.
        $this->send($b, ['name' => 'هـ', 'phone' => '0501110005', 'platform' => 'meta', 'campaign_id' => 'C1', 'video_id' => 'V1']);

        $stored = $this->asTenant($a['tenant'], fn () => Lead::query()->orderBy('id')->pluck('asset_external_id', 'phone_normalized')->values()->all());
        $this->assertSame(['V1', 'V1', 'H9', null], $stored);

        $this->actingAs($a['admin']);
        $rows = $this->getJson('/api/v1/ad-hierarchy?level=content&hier[source]=meta&hier[campaign]=C1')->assertOk()->json('data.rows');
        $by = collect($rows)->keyBy(fn ($r) => $r['id'] ?? 'none');
        $this->assertSame(2, $by['V1']['leads']);
        $this->assertSame(1, $by['H9']['leads']);
        $this->assertSame(1, $by['none']['leads']);
        $this->assertArrayNotHasKey('V1x', $by->all());

        foreach ($rows as $r) {
            $q = parse_url($r['href'], PHP_URL_QUERY);
            $this->assertSame($r['leads'], (int) $this->getJson('/api/v1/leads?'.$q.'&per_page=100')->assertOk()->json('meta.total'), ($r['id'] ?? 'none').' is not its list');
        }
    }

    public function test_content_rows_equal_their_lists_and_another_workspace_with_the_same_id_changes_nothing(): void
    {
        $a = $this->provisionTenant('Asset Rows A');
        $b = $this->provisionTenant('Asset Rows B');
        $this->lead($a, '501110021', ['asset_external_id' => 'V1']);
        $this->lead($a, '501110022', ['asset_external_id' => 'V1']);
        $this->lead($a, '501110023', ['asset_external_id' => 'H9']);
        $this->lead($a, '501110024', []);
        $this->lead($b, '501110025', ['asset_external_id' => 'V1']);

        $this->actingAs($a['admin']);
        $rows = $this->getJson('/api/v1/ad-hierarchy?level=content&hier[source]=meta&hier[campaign]=C1')->assertOk()->json('data.rows');
        $by = collect($rows)->keyBy(fn ($r) => $r['id'] ?? 'none');
        $this->assertSame(2, $by['V1']['leads']);
        $this->assertSame(1, $by['H9']['leads']);
        $this->assertSame(1, $by['none']['leads']);

        foreach ($rows as $r) {
            $q = parse_url($r['href'], PHP_URL_QUERY);
            $this->assertSame($r['leads'], (int) $this->getJson('/api/v1/leads?'.$q.'&per_page=100')->assertOk()->json('meta.total'), ($r['id'] ?? 'none').' is not its list');
        }
    }

    public function test_the_content_rows_carry_no_personal_data(): void
    {
        $a = $this->provisionTenant('Asset Privacy');
        $this->lead($a, '501110009', ['full_name' => 'سري جدًا', 'phone' => '0501110009', 'email' => 'secret@example.com', 'asset_external_id' => 'V1']);

        $this->actingAs($a['admin']);
        $json = $this->getJson('/api/v1/ad-hierarchy?level=content&hier[source]=meta')->assertOk()->getContent();
        foreach (['سري', 'secret@example.com', '0501110009', '966501110009'] as $needle) {
            $this->assertStringNotContainsString($needle, $json);
        }
    }

    public function test_the_migration_goes_down_and_up_without_touching_rows(): void
    {
        $a = $this->provisionTenant('Asset Migration');
        $this->lead($a, '501110010', ['asset_external_id' => 'V1']);

        $migration = require base_path('database/migrations/2027_01_02_100000_add_asset_external_id_to_leads.php');
        $migration->down();
        $this->assertFalse(Schema::hasColumn('leads', 'asset_external_id'));
        $this->assertSame(1, Lead::withoutGlobalScopes()->count());
        $migration->up();
        $this->assertTrue(Schema::hasColumn('leads', 'asset_external_id'));
        // Rolled back, the id is gone and nothing was invented back.
        $this->assertNull(Lead::withoutGlobalScopes()->first()->asset_external_id);
    }
}
