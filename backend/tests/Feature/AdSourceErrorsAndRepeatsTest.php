<?php

namespace Tests\Feature;

use App\Events\LeadAssigned;
use App\Events\LeadCreated;
use App\Events\LeadQualified;
use App\Events\LeadReplied;
use App\Events\LeadSignal;
use App\Events\LeadStageChanged;
use App\Models\Integration;
use App\Models\Lead;
use App\Services\Integrations\LeadPuller;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Ad-platform sources read by pulling: a dead token is a named state on the board, and asking again never doubles a lead. */
class AdSourceErrorsAndRepeatsTest extends TestCase
{
    use RefreshDatabase;

    private function tiktok(array $t): Integration
    {
        return $this->asTenant($t['tenant'], fn () => Integration::create([
            'provider' => 'tiktok', 'name' => 'TikTok', 'status' => Integration::CONNECTED, 'is_active' => true,
            'credentials' => ['access_token' => 'tok', 'advertiser_id' => 'adv'], 'config' => ['page_id' => 'p'],
        ]));
    }

    private function pull(array $t, Integration $i): array
    {
        return $this->asTenant($t['tenant'], fn () => app(LeadPuller::class)->pull($t['tenant'], $i));
    }

    private function row(array $board, string $provider): array
    {
        return collect($board['sources'])->firstWhere('provider', $provider);
    }

    public function test_a_revoked_token_the_provider_reports_inside_a_200_is_a_named_reconnect_on_the_board(): void
    {
        $a = $this->provisionTenant('Err A');
        $b = $this->provisionTenant('Err B');
        $i = $this->tiktok($a);
        $this->tiktok($b);
        Http::fake(['business-api.tiktok.com/*' => Http::sequence()->push(['code' => 40105, 'message' => 'Access token is revoked'], 200)->push(['data' => ['list' => []]])]);

        $this->pull($a, $i);

        $row = $this->row($this->actingAs($a['admin'])->getJson('/api/v1/integrations/sync-health')->assertOk()->json('data'), 'tiktok');
        $this->assertSame('reconnect', $row['connection']['status']);
        $this->assertSame('token_refused', $row['connection']['reason']);

        // The other workspace's source of the same kind is untouched.
        $other = $this->row($this->actingAs($b['admin'])->getJson('/api/v1/integrations/sync-health')->assertOk()->json('data'), 'tiktok');
        $this->assertSame('connected', $other['connection']['status']);
    }

    public function test_asking_again_never_doubles_a_lead_whatever_the_number_looks_like(): void
    {
        Event::fake([LeadAssigned::class, LeadCreated::class, LeadReplied::class, LeadSignal::class, LeadStageChanged::class, LeadQualified::class]);
        $a = $this->provisionTenant('Rep A');
        $b = $this->provisionTenant('Rep B');
        $ia = $this->tiktok($a);
        $ib = $this->tiktok($b);

        Http::fake(['business-api.tiktok.com/*' => Http::sequence()
            ->push(['data' => ['list' => [['lead_id' => 'tt-1', 'name' => 'نورة', 'phone_number' => '0512345678']]]])
            // the same lead again, then the same person under new ids in the other four forms
            ->push(['data' => ['list' => [['lead_id' => 'tt-1', 'name' => 'نورة', 'phone_number' => '+966 51 234 5678']]]])
            ->push(['data' => ['list' => [
                ['lead_id' => 'tt-2', 'name' => 'نورة', 'phone_number' => '512345678'],
                ['lead_id' => 'tt-3', 'name' => 'نورة', 'phone_number' => '966512345678'],
                ['lead_id' => 'tt-4', 'name' => 'نورة', 'phone_number' => '٠٥١٢٣٤٥٦٧٨'],
            ]]])
            ->push(['data' => ['list' => [['lead_id' => 'tt-9', 'name' => 'نورة ب', 'phone_number' => '0512345678']]]])]);

        $this->pull($a, $ia);
        $this->pull($a, $ia);
        $this->pull($a, $ia);

        $this->assertSame(1, Lead::withoutGlobalScopes()->where('tenant_id', $a['tenant']->id)->count());

        $this->pull($b, $ib);
        $this->assertSame(1, Lead::withoutGlobalScopes()->where('tenant_id', $a['tenant']->id)->count());
        $this->assertSame(1, Lead::withoutGlobalScopes()->where('tenant_id', $b['tenant']->id)->count());
    }

    public function test_a_rate_limit_is_a_backoff_not_a_reconnect_and_a_meta_expired_token_is_a_reconnect(): void
    {
        $a = $this->provisionTenant('Lim A');
        $limited = $this->tiktok($a);
        Http::fake(['business-api.tiktok.com/*' => Http::response(['message' => 'too many requests'], 429)]);

        $this->pull($a, $limited);

        $row = $this->row($this->actingAs($a['admin'])->getJson('/api/v1/integrations/sync-health')->assertOk()->json('data'), 'tiktok');
        $this->assertNotSame('reconnect', $row['connection']['status']);
        $this->assertContains($row['delivery']['reason'], ['backoff', 'read_failed']);

        $b = $this->provisionTenant('Lim B');
        $meta = $this->asTenant($b['tenant'], fn () => Integration::create([
            'provider' => 'meta', 'name' => 'Meta', 'status' => Integration::CONNECTED, 'is_active' => true,
            'credentials' => ['access_token' => 'old'], 'config' => ['form_id' => '777'],
        ]));
        Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['code' => 190, 'type' => 'OAuthException', 'message' => 'Error validating access token: Session has expired']], 400)]);

        $this->pull($b, $meta);

        $row = $this->row($this->actingAs($b['admin'])->getJson('/api/v1/integrations/sync-health')->assertOk()->json('data'), 'meta');
        $this->assertSame('reconnect', $row['connection']['status']);
    }
}
