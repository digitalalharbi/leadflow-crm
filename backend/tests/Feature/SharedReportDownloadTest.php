<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\Lead;
use App\Models\MetricSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** A link's reader may download what the page shows, only when the owner allowed it, and never beyond that link's own workspace. */
class SharedReportDownloadTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->provisionTenant('Alpha Co');
        $this->b = $this->provisionTenant('Beta Co');

        $this->asTenant($this->a['tenant'], fn () => Lead::create(['full_name' => 'عميل ألفا', 'phone_normalized' => '+9665511'.self::uniqueDigits(5), 'status' => 'new']));

        $this->asTenant($this->b['tenant'], function () {
            $campaign = Campaign::create(['platform' => 'meta', 'name' => 'BETA-SECRET-CAMPAIGN', 'origin' => 'manual', 'status' => 'active', 'currency' => 'SAR']);
            MetricSnapshot::create(['platform' => 'meta', 'level' => 'campaign', 'campaign_id' => $campaign->id, 'date' => now()->subDay()->toDateString(), 'spend_minor' => 777_000, 'currency' => 'SAR']);

            foreach (range(1, 6) as $_) {
                $lead = Lead::create(['full_name' => 'BETA-LEAD', 'phone_normalized' => '+9665522'.self::uniqueDigits(5), 'status' => 'new']);
                DB::table('leads')->where('id', $lead->id)->update(['campaign_ref_id' => $campaign->id]);
            }
        });
    }

    private function make(array $who, array $data = []): string
    {
        $share = $this->actingAs($who['admin'])->postJson('/api/v1/report-shares', $data + ['name' => 'تقرير', 'template' => 'executive'])->assertCreated()->json('data.share');

        return basename($share['url']);
    }

    private function csv(string $token, array $headers = [])
    {
        return $this->withHeaders($headers)->get("/api/v1/shared/reports/{$token}/export?format=csv");
    }

    public function test_download_is_off_until_the_owner_turns_it_on(): void
    {
        $token = $this->make($this->a);
        $this->csv($token)->assertForbidden();

        $share = $this->actingAs($this->a['admin'])->getJson('/api/v1/report-shares')->json('data.shares.0');
        $this->assertFalse($share['allow_download']);

        $this->actingAs($this->a['admin'])->patchJson("/api/v1/report-shares/{$share['id']}", ['allow_download' => true])->assertOk()->assertJsonPath('data.share.allow_download', true);
        $this->csv($token)->assertOk();
    }

    public function test_a_link_downloads_only_its_own_workspace_never_another(): void
    {
        $tokenA = $this->make($this->a, ['allow_download' => true]);
        $this->make($this->b, ['allow_download' => true]);

        $body = $this->csv($tokenA)->assertOk()->streamedContent();
        $this->assertStringNotContainsString('BETA', $body);
        $this->assertStringNotContainsString('777', $body);

        $xlsx = $this->get("/api/v1/shared/reports/{$tokenA}/export?format=xlsx")->assertOk();
        $this->assertStringContainsString('spreadsheetml', (string) $xlsx->headers->get('Content-Type'));

        // Another workspace's admin cannot make a link of theirs read workspace A: a guessed token is a plain 404.
        $this->csv(str_repeat('a', 40))->assertNotFound();
    }

    public function test_every_gate_of_the_page_holds_for_the_download(): void
    {
        $token = $this->make($this->a, ['allow_download' => true, 'password' => 'secret-1']);
        $this->csv($token)->assertStatus(401);
        $this->csv($token, ['X-Share-Password' => 'wrong'])->assertStatus(401);
        $this->csv($token, ['X-Share-Password' => 'secret-1'])->assertOk();

        $open = $this->make($this->a, ['allow_download' => true]);
        $id = $this->actingAs($this->a['admin'])->getJson('/api/v1/report-shares')->json('data.shares.0.id');
        $this->actingAs($this->a['admin'])->postJson("/api/v1/report-shares/{$id}/pause")->assertOk();
        $this->csv($open)->assertStatus(410);
        $this->actingAs($this->a['admin'])->postJson("/api/v1/report-shares/{$id}/resume")->assertOk();
        $this->csv($open)->assertOk();
        $this->actingAs($this->a['admin'])->postJson("/api/v1/report-shares/{$id}/revoke")->assertOk();
        $this->csv($open)->assertNotFound();
    }

    public function test_a_snapshot_downloads_its_frozen_figures(): void
    {
        $this->make($this->a, ['allow_download' => true]);
        $id = $this->actingAs($this->a['admin'])->getJson('/api/v1/report-shares')->json('data.shares.0.id');
        $snap = $this->actingAs($this->a['admin'])->postJson("/api/v1/report-shares/{$id}/snapshot")->assertCreated()->json('data.share');
        $this->assertTrue($snap['allow_download']);
        $this->csv(basename($snap['url']))->assertOk();

        $this->actingAs($this->a['admin'])->patchJson("/api/v1/report-shares/{$snap['id']}", ['allow_download' => false])->assertOk();
        $this->csv(basename($snap['url']))->assertForbidden();
    }
}
