<?php

namespace Tests\Feature;

use App\Domain\Conversions\ConversionEvent;
use App\Domain\Conversions\ConversionLedger;
use App\Domain\Conversions\ConversionRecorder;
use App\Domain\Conversions\ExporterRegistry;
use App\Domain\Conversions\OutcomeCapabilities;
use App\Jobs\SendConversionExport;
use App\Models\ConversionExport;
use App\Models\ConversionExportAttempt;
use App\Models\Integration;
use App\Models\Lead;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The outcome-feedback ledger: stable event ids, the off-by-default gate, consent re-checked at the moment of
 * sending, the response log, the preview, retry — and that none of it crosses a workspace.
 */
class ConversionLedgerTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = $this->provisionTenant('Ledger Co');
    }

    private function lead(?array $tenant = null, array $attributes = []): Lead
    {
        return $this->asTenant(($tenant ?? $this->t)['tenant'], function () use ($attributes) {
            $consent = $attributes['tracking_consent'] ?? null;
            unset($attributes['tracking_consent']);

            $lead = Lead::create(array_merge([
                'full_name' => 'عميل', 'phone_normalized' => '+9665006'.self::uniqueDigits(5), 'email' => 'person'.self::uniqueDigits(4).'@example.test',
                'status' => 'new', 'platform' => 'meta',
            ], $attributes));

            if ($consent) {
                $lead->forceFill(['tracking_consent' => $consent])->save();
            }

            return $lead;
        });
    }

    private function record(Lead $lead, ConversionEvent $event = ConversionEvent::Won, ?array $tenant = null): ConversionExport
    {
        return $this->asTenant(($tenant ?? $this->t)['tenant'], fn () => app(ConversionRecorder::class)->record($lead, $event));
    }

    private function connect(string $provider = 'meta', ?array $credentials = null, ?array $tenant = null): void
    {
        $this->asTenant(($tenant ?? $this->t)['tenant'], fn () => Integration::create([
            'provider' => $provider, 'name' => $provider, 'status' => Integration::CONNECTED, 'is_active' => true,
            'credentials' => $credentials ?? ['pixel_id' => '123', 'access_token' => 'tok-secret-value'],
        ]));
    }

    private function send(ConversionExport $export): void
    {
        (new SendConversionExport($export->id))->handle(app(ExporterRegistry::class), app(TenantContext::class));
    }

    private function fresh(ConversionExport $export): ConversionExport
    {
        return $this->asTenant($this->t['tenant'], fn () => ConversionExport::query()->findOrFail($export->id));
    }

    public function test_the_event_id_is_stable_for_the_same_outcome(): void
    {
        $lead = $this->lead();
        $a = $this->record($lead);
        $b = $this->record($lead);

        $this->assertSame($a->event_id, $b->event_id);
        $this->assertSame(ConversionExport::eventIdFor($this->t['tenant']->id, $lead->id, 'meta', 'won'), $a->event_id);
        $this->assertNotSame($a->event_id, $this->record($lead, ConversionEvent::Qualified)->event_id);
        $this->assertNotSame($a->event_id, $this->record($this->lead())->event_id);
    }

    public function test_the_platform_is_told_the_stable_id_not_a_row_number(): void
    {
        config(['integrations.outcome_feedback.meta' => true]);
        Http::fake(['graph.facebook.com/*' => Http::response(['events_received' => 1], 200)]);
        $this->connect();
        $export = $this->record($this->lead());

        $this->send($export);

        Http::assertSent(fn ($r) => ($r->data()['data'][0]['event_id'] ?? null) === $export->event_id);
    }

    public function test_sending_is_off_until_the_platform_is_switched_on(): void
    {
        Http::fake();
        $this->connect();
        $export = $this->record($this->lead());

        $this->assertSame(ConversionExport::AWAITING_APPROVAL, $export->status);
        $this->assertSame('provider_not_approved', $export->blocked_reason);

        $this->send($export);

        Http::assertNothingSent();
        $this->assertSame(ConversionExport::AWAITING_APPROVAL, $this->fresh($export)->status);
    }

    public function test_switching_a_platform_on_brings_the_waiting_outcomes_forward_and_they_are_sent(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['events_received' => 1], 200)]);
        Bus::fake();
        $this->connect();
        $export = $this->record($this->lead());

        config(['integrations.outcome_feedback.meta' => true]);
        $this->artisan('leadflow:sweep-conversions')->assertSuccessful();

        $this->assertSame(ConversionExport::PENDING, $this->fresh($export)->status);
        Bus::assertDispatched(SendConversionExport::class, fn ($job) => $job->exportId === $export->id);
    }

    public function test_an_unconfirmed_platform_is_never_sent_even_when_switched_on(): void
    {
        config(['integrations.outcome_feedback.tiktok' => true]);
        Http::fake();
        $export = $this->record($this->lead(attributes: ['platform' => 'tiktok']));

        $this->assertSame(ConversionExport::UNSUPPORTED, $export->status);
        $this->assertFalse(OutcomeCapabilities::sendable('tiktok', ConversionEvent::Won));
        $this->send($export);
        Http::assertNothingSent();
    }

    public function test_consent_refused_is_written_down_and_never_sent(): void
    {
        config(['integrations.outcome_feedback.meta' => true]);
        $export = $this->record($this->lead(attributes: ['tracking_consent' => 'denied']));

        $this->assertSame(ConversionExport::BLOCKED_CONSENT, $export->status);
        $this->assertSame('denied', $export->consent_state);
    }

    public function test_consent_withdrawn_after_recording_is_honoured_at_the_moment_of_sending(): void
    {
        config(['integrations.outcome_feedback.meta' => true]);
        Http::fake();
        $this->connect();
        $lead = $this->lead();
        $export = $this->record($lead);
        $this->asTenant($this->t['tenant'], fn () => $lead->forceFill(['tracking_consent' => 'denied'])->save());

        $this->send($export);

        Http::assertNothingSent();
        $this->assertSame(ConversionExport::BLOCKED_CONSENT, $this->fresh($export)->status);
        $this->assertSame('blocked', $this->asTenant($this->t['tenant'], fn () => ConversionExportAttempt::query()->first()->outcome));
    }

    public function test_an_accepted_send_is_logged_without_identifiers_or_tokens(): void
    {
        config(['integrations.outcome_feedback.meta' => true]);
        Http::fake(['graph.facebook.com/*' => Http::response(['events_received' => 1, 'access_token' => 'tok-secret-value'], 200)]);
        $this->connect();
        $export = $this->record($this->lead(attributes: ['phone_normalized' => '+966500111999']));

        $this->send($export);

        $attempt = $this->asTenant($this->t['tenant'], fn () => ConversionExportAttempt::query()->firstOrFail());
        $this->assertSame('accepted', $attempt->outcome);
        $this->assertSame(200, $attempt->http_status);
        $this->assertSame($export->event_id, $attempt->event_id);
        $blob = json_encode($attempt->toArray());
        $this->assertStringNotContainsString('tok-secret-value', $blob);
        $this->assertStringNotContainsString('966500111999', $blob);
        $this->assertSame(ConversionExport::SENT, $this->fresh($export)->status);
    }

    public function test_a_rejection_is_logged_with_the_platforms_status(): void
    {
        config(['integrations.outcome_feedback.meta' => true]);
        Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'Invalid OAuth access token']], 400)]);
        $this->connect();
        $export = $this->record($this->lead());

        $this->send($export);

        $attempt = $this->asTenant($this->t['tenant'], fn () => ConversionExportAttempt::query()->firstOrFail());
        $this->assertSame('rejected', $attempt->outcome);
        $this->assertSame(400, $attempt->http_status);
        $this->assertSame(ConversionExport::FAILED, $this->fresh($export)->status);
    }

    public function test_a_conditional_platform_needs_the_event_mapped(): void
    {
        config(['integrations.outcome_feedback.google_ads' => true]);
        Http::fake();
        $this->connect('google_ads', ['customer_id' => '1', 'developer_token' => 'd', 'client_id' => 'c', 'client_secret' => 's', 'refresh_token' => 'r', 'conversion_action_id' => '99']);

        $qualified = $this->record($this->lead(attributes: ['platform' => 'google_ads', 'click_id' => 'g1']), ConversionEvent::Qualified);
        $this->send($qualified);

        $this->assertSame(ConversionExport::UNSUPPORTED, $this->fresh($qualified)->status);
        $this->assertSame('event_not_mapped', $this->fresh($qualified)->blocked_reason);
        Http::assertNothingSent();
        $this->assertTrue(OutcomeCapabilities::mapped('google_ads', ConversionEvent::Won, ['conversion_action_id' => '99']));
    }

    public function test_a_worker_cannot_send_what_another_worker_holds(): void
    {
        config(['integrations.outcome_feedback.meta' => true]);
        Http::fake();
        $this->connect();
        $export = $this->record($this->lead());
        $this->asTenant($this->t['tenant'], fn () => ConversionExport::query()->whereKey($export->id)->update(['status' => ConversionExport::SENDING]));

        $this->send($export);

        Http::assertNothingSent();
    }

    public function test_a_stalled_sending_row_goes_back_in_the_queue(): void
    {
        Bus::fake();
        $export = $this->record($this->lead());
        $this->asTenant($this->t['tenant'], fn () => ConversionExport::query()->whereKey($export->id)->update(['status' => ConversionExport::SENDING, 'updated_at' => now()->subHour()]));

        $this->artisan('leadflow:sweep-conversions')->assertSuccessful();

        $this->assertContains($this->fresh($export)->status, [ConversionExport::PENDING, ConversionExport::AWAITING_APPROVAL]);
    }

    public function test_the_meta_request_carries_no_name(): void
    {
        $lead = $this->lead(attributes: ['first_name' => 'Fahad', 'last_name' => 'Alharbi']);
        $export = $this->record($lead);

        $shape = $this->asTenant($this->t['tenant'], fn () => app(ExporterRegistry::class)->get('meta')->preview($export->load('lead')));

        $this->assertNotContains('fn', $shape['fields_sent'] ?? []);
        $this->assertSame(['phone', 'email'], $shape['identifiers']);
    }

    public function test_the_excerpt_masks_tokens_hashes_emails_and_numbers(): void
    {
        $out = ConversionLedger::excerpt('{"access_token":"abc123secret","h":"'.hash('sha256', 'x').'","e":"a.b@example.com","p":"966500111222"}');

        $this->assertStringNotContainsString('abc123secret', $out);
        $this->assertStringNotContainsString(hash('sha256', 'x'), $out);
        $this->assertStringNotContainsString('a.b@example.com', $out);
        $this->assertStringNotContainsString('966500111222', $out);
        $this->assertLessThanOrEqual(300, mb_strlen($out));
    }

    public function test_the_capability_matrix_names_every_platform_and_event(): void
    {
        $this->actingAs($this->t['admin'])->getJson('/api/v1/conversions/capabilities')
            ->assertOk()
            ->assertJsonPath('data.matrix.0.platform', 'meta')
            ->assertJsonPath('data.matrix.0.approved', false)
            ->assertJsonCount(6, 'data.matrix');
    }

    public function test_the_ledger_lists_outcomes_with_totals_and_a_preview_without_identifiers(): void
    {
        $lead = $this->lead(attributes: ['phone_normalized' => '+966500222333', 'email' => 'secret.person@example.test']);
        $export = $this->record($lead);

        $list = $this->actingAs($this->t['admin'])->getJson('/api/v1/conversions/ledger')->assertOk();
        $list->assertJsonPath('data.items.0.event_id', $export->event_id)
            ->assertJsonPath('data.totals.awaiting_provider_approval', 1);

        $show = $this->actingAs($this->t['admin'])->getJson('/api/v1/conversions/ledger/'.$export->event_id)->assertOk();
        $show->assertJsonPath('data.preview.would_send', false)->assertJsonPath('data.preview.held_because', 'provider_not_approved');
        $blob = $show->getContent();
        $this->assertStringNotContainsString('966500222333', $blob);
        $this->assertStringNotContainsString('secret.person@example.test', $blob);
        $this->assertStringNotContainsString(hash('sha256', 'secret.person@example.test'), $blob);
    }

    public function test_retry_is_refused_while_the_platform_is_off_and_queues_when_it_is_on(): void
    {
        Bus::fake();
        $this->connect();
        $export = $this->record($this->lead());

        $this->actingAs($this->t['admin'])->postJson("/api/v1/conversions/ledger/{$export->event_id}/retry")
            ->assertStatus(422)->assertJsonPath('message', 'provider_not_approved');
        Bus::assertNotDispatched(SendConversionExport::class);

        config(['integrations.outcome_feedback.meta' => true]);
        $this->actingAs($this->t['admin'])->postJson("/api/v1/conversions/ledger/{$export->event_id}/retry")->assertOk();
        Bus::assertDispatched(SendConversionExport::class);
    }

    public function test_a_sent_outcome_cannot_be_retried(): void
    {
        $export = $this->record($this->lead());
        $this->asTenant($this->t['tenant'], fn () => ConversionExport::query()->whereKey($export->id)->update(['status' => ConversionExport::SENT]));

        $this->actingAs($this->t['admin'])->postJson("/api/v1/conversions/ledger/{$export->event_id}/retry")->assertStatus(409);
    }

    public function test_one_workspace_cannot_see_or_retry_anothers_outcomes(): void
    {
        $other = $this->provisionTenant('Elsewhere Ledger');
        $theirs = $this->record($this->lead($other), tenant: $other);
        $mine = $this->record($this->lead());

        $list = $this->actingAs($this->t['admin'])->getJson('/api/v1/conversions/ledger')->assertOk();
        $this->assertSame([$mine->event_id], array_column($list->json('data.items'), 'event_id'));

        $this->actingAs($this->t['admin'])->getJson('/api/v1/conversions/ledger/'.$theirs->event_id)->assertNotFound();
        $this->actingAs($this->t['admin'])->postJson("/api/v1/conversions/ledger/{$theirs->event_id}/retry")->assertNotFound();
    }

    public function test_a_malformed_event_id_is_not_found(): void
    {
        $this->actingAs($this->t['admin'])->getJson('/api/v1/conversions/ledger/not-an-id')->assertNotFound();
    }

    public function test_the_response_log_of_one_workspace_is_invisible_to_another(): void
    {
        config(['integrations.outcome_feedback.meta' => true]);
        Http::fake(['graph.facebook.com/*' => Http::response([], 200)]);
        $this->connect();
        $this->send($this->record($this->lead()));

        $other = $this->provisionTenant('Another Ledger');
        $this->assertSame(0, $this->asTenant($other['tenant'], fn () => ConversionExportAttempt::query()->count()));
        $this->assertSame(1, $this->asTenant($this->t['tenant'], fn () => ConversionExportAttempt::query()->count()));
    }
}
