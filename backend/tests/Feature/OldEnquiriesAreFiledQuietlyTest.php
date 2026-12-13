<?php

namespace Tests\Feature;

use App\Events\LeadCreated;
use App\Events\LeadSignal;
use App\Jobs\ImportSourceHistory;
use App\Models\Integration;
use App\Models\Lead;
use App\Services\Integrations\LeadPuller;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** An enquiry from months ago must never be greeted, chased or counted as today's. */
class OldEnquiriesAreFiledQuietlyTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    private Integration $integration;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = $this->provisionTenant('History Co');
        $this->integration = $this->asTenant($this->t['tenant'], fn () => Integration::create([
            'provider' => 'meta', 'name' => 'Meta', 'status' => 'connected',
            'credentials' => ['access_token' => 'token'], 'config' => ['form_id' => 'F1'],
        ]));
    }

    private function row(string $id, string $phone, $at): array
    {
        return ['id' => $id, 'created_time' => $at->toIso8601String(), 'field_data' => [
            ['name' => 'full_name', 'values' => ['سالم']], ['name' => 'phone_number', 'values' => [$phone]],
        ]];
    }

    private function pull(array $rows, bool $history = false): array
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['data' => $rows])]);

        return $this->asTenant($this->t['tenant'], fn () => app(LeadPuller::class)->pull($this->t['tenant'], $this->integration->fresh(), $history));
    }

    private function lead(string $phone): Lead
    {
        return Lead::withoutGlobalScopes()->where('tenant_id', $this->t['tenant']->id)->where('phone_normalized', $phone)->sole();
    }

    public function test_an_old_row_is_dated_then_and_tells_nobody(): void
    {
        Event::fake([LeadCreated::class, LeadSignal::class]);

        $result = $this->pull([$this->row('a', '+966500000041', now()->subMonths(4)), $this->row('b', '+966500000042', now()->subHour())]);

        $this->assertSame(2, $result['created']);
        $old = $this->lead('+966500000041');
        $this->assertNotNull($old->history_imported_at);
        $this->assertNull($old->assigned_to);
        $this->assertTrue($old->created_at->lt(now()->subMonths(3)));
        $this->assertNull($this->lead('+966500000042')->history_imported_at);
        Event::assertDispatchedTimes(LeadCreated::class, 1);
    }

    public function test_an_old_row_for_somebody_already_here_changes_nothing(): void
    {
        $this->pull([$this->row('b', '+966500000042', now()->subHour())]);
        $this->asTenant($this->t['tenant'], fn () => Lead::query()->update(['status' => 'lost', 'lost_at' => now()]));
        Event::fake([LeadCreated::class, LeadSignal::class]);

        $this->pull([$this->row('old', '+966500000042', now()->subMonths(2))], history: true);

        $lead = $this->lead('+966500000042');
        $this->assertSame('lost', $lead->status->value);
        $this->assertSame(0, $lead->re_engaged_count);
        Event::assertNothingDispatched();
    }

    public function test_history_is_read_from_the_beginning_without_moving_the_saved_setting(): void
    {
        $this->integration->forceFill(['last_synced_at' => now()])->save();

        $this->pull([$this->row('c', '+966500000043', now()->subYear())], history: true);

        Http::assertSent(fn ($r) => ! str_contains(urldecode($r->url()), 'time_created'));
        $this->assertArrayNotHasKey('all_history', $this->integration->fresh()->config);
    }

    public function test_only_an_admin_of_the_same_company_asks_for_it(): void
    {
        Queue::fake();
        $url = "/api/v1/integrations/{$this->integration->uuid}/history";
        $other = $this->provisionTenant('Other History');

        $this->actingAs($other['admin'])->postJson($url)->assertNotFound();
        $this->actingAs($this->makeUser($this->t['tenant']))->postJson($url)->assertForbidden();
        Queue::assertNothingPushed();

        $this->actingAs($this->t['admin'])->postJson($url)->assertOk();
        Queue::assertPushed(ImportSourceHistory::class, 1);
    }

    public function test_an_approved_account_reads_every_form_of_its_pages_with_the_page_token(): void
    {
        $this->integration->forceFill(['config' => [], 'credentials' => ['access_token' => 'user', 'page_tokens' => ['P1' => 'page-token']]])->save();
        Http::fake([
            'graph.facebook.com/*/P1/leadgen_forms*' => Http::response(['data' => [['id' => 'F9', 'name' => 'نموذج الفلل']]]),
            'graph.facebook.com/*/F9/leads*' => Http::response(['data' => [$this->row('z', '+966500000044', now()->subHour())]]),
        ]);

        $result = $this->asTenant($this->t['tenant'], fn () => app(LeadPuller::class)->pull($this->t['tenant'], $this->integration->fresh()));

        $this->assertNull($result['error']);
        $this->assertSame('نموذج الفلل', $this->lead('+966500000044')->form_name);
        Http::assertSent(fn ($r) => $r->header('Authorization')[0] === 'Bearer page-token');
    }
}
