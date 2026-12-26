<?php

namespace Tests\Feature;

use App\Domain\Integrations\NonAdSources;
use App\Models\IntakeEvent;
use App\Models\Lead;
use App\Models\LeadSourceEvent;
use App\Models\TrackingLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The four sources that need no platform's keys (site, external CRM, QR link, API key): each says one status word, the last
 * thing that got in, the last thing refused and why, and its numbers open lists of exactly the same length. Two workspaces
 * throughout: neither ever counts or lists the other's people.
 */
class NonAdSourcesTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->provisionTenant('Sources Alpha');
        $this->b = $this->provisionTenant('Sources Beta');
    }

    /** One person with a registration from a source: new, or returning on top of an earlier one. */
    private function arrive(array $t, string $provider, ?string $via, bool $returning = false, ?int $linkId = null, ?Lead $lead = null, int $hoursAgo = 2): Lead
    {
        return $this->asTenant($t['tenant'], function () use ($provider, $via, $returning, $linkId, $lead, $hoursAgo) {
            $lead ??= tap(Lead::create(['full_name' => 'P '.random_int(1, 99999), 'phone_normalized' => '+96650'.random_int(1000000, 9999999)]), fn (Lead $l) => $linkId ? $l->forceFill(['first_touch_link_id' => $linkId])->save() : null);
            LeadSourceEvent::create([
                'lead_id' => $lead->id, 'provider' => $provider, 'provider_lead_id' => 'e'.random_int(1, 9999999), 'was_duplicate' => $returning,
                'payload' => $via ? ['_via' => $via] : ['x' => 1], 'received_at' => now()->subHours($hoursAgo),
            ]);

            return $lead;
        });
    }

    private function sources(array $t): array
    {
        return collect($this->actingAs($t['admin'])->getJson('/api/v1/integrations/hub/sources')->assertOk()->json('data.sources'))->keyBy('key')->all();
    }

    private function listLength(array $t, string $key, string $kind): int
    {
        return (int) $this->actingAs($t['admin'])->getJson("/api/v1/leads?source_channel={$key}&source_kind={$kind}&source_days=30&per_page=100")->assertOk()->json('meta.total');
    }

    public function test_each_source_counts_only_its_own_people_and_every_number_opens_a_list_of_the_same_length(): void
    {
        $qr = $this->asTenant($this->a['tenant'], fn () => TrackingLink::create(['token' => 'srcqr'.random_int(100000, 999999), 'name' => 'QR', 'channel' => 'qr', 'kind' => 'qr']));
        $plain = $this->asTenant($this->a['tenant'], fn () => TrackingLink::create(['token' => 'srcln'.random_int(100000, 999999), 'name' => 'Link', 'channel' => 'meta', 'kind' => 'link']));

        // Site: 3 new people, one of them comes back once more; the returner is still one person.
        $site = [$this->arrive($this->a, 'landing_form', null), $this->arrive($this->a, 'landing_form', null), $this->arrive($this->a, 'landing_form', null)];
        $this->arrive($this->a, 'landing_form', null, true, lead: $site[0]);
        // External CRM: 2 new, no marker on an old event still counts here; API key: 4 new, none of them in the CRM's numbers.
        $this->arrive($this->a, 'generic_webhook', null);
        $this->arrive($this->a, 'generic_webhook', 'webhook');
        foreach (range(1, 4) as $i) {
            $this->arrive($this->a, 'generic_webhook', 'api_key');
        }
        // The product's own contact form is neither.
        $this->arrive($this->a, 'generic_webhook', 'contact_form');
        // QR: one person through the code, one through a plain link (not QR).
        $this->arrive($this->a, 'landing_form', null, linkId: $qr->id);
        $this->arrive($this->a, 'generic_webhook', null, linkId: $plain->id);
        // The other workspace has its own, in every source.
        foreach (['landing_form' => null, 'generic_webhook' => 'api_key'] as $provider => $via) {
            foreach (range(1, 5) as $i) {
                $this->arrive($this->b, $provider, $via);
            }
        }

        $s = $this->sources($this->a);

        // website: 3 + the QR one arrived through a landing form too = 4 new, 1 returning.
        $this->assertSame(4, $s['website']['received']);
        $this->assertSame(1, $s['website']['returning']);
        $this->assertSame(4, $s['website']['unique'], 'a person who came back is one person');
        $this->assertSame(3, $s['external_crm']['received'], 'unmarked, marked webhook and the plain-link one; never the API key or contact form');
        $this->assertSame(4, $s['api_key']['received']);
        $this->assertSame(1, $s['qr']['received']);

        foreach (NonAdSources::KEYS as $key) {
            $this->assertSame($s[$key]['received'], $this->listLength($this->a, $key, 'received'), "{$key} received opens a list of the same length");
            $this->assertSame($s[$key]['returning'], $this->listLength($this->a, $key, 'duplicates'), "{$key} returning");
            $this->assertSame($s[$key]['unique'], $this->listLength($this->a, $key, 'all'), "{$key} unique");
            $this->assertLessThanOrEqual($s[$key]['received'] + $s[$key]['returning'], $s[$key]['unique']);
        }

        // Isolation: the other workspace's 5 and 5 are theirs alone, and in the same lists.
        $theirs = $this->sources($this->b);
        $this->assertSame(5, $theirs['website']['received']);
        $this->assertSame(5, $theirs['api_key']['received']);
        $this->assertSame(0, $theirs['external_crm']['received']);
        $this->assertSame(0, $theirs['qr']['received']);
        $this->assertSame(5, $this->listLength($this->b, 'api_key', 'received'));
        $this->assertSame(0, $this->listLength($this->b, 'qr', 'all'));
    }

    public function test_a_refusal_is_the_last_error_with_its_reason_until_something_gets_in_after_it(): void
    {
        $this->arrive($this->a, 'landing_form', null, hoursAgo: 48);
        $this->asTenant($this->a['tenant'], fn () => IntakeEvent::unguarded(fn () => IntakeEvent::create([
            'uuid' => (string) Str::uuid(), 'channel' => 'landing_page', 'provider' => 'landing_form', 'event_type' => 'landing_submit',
            'first_seen_at' => now()->subHour(), 'last_seen_at' => now()->subHour(), 'occurred_at' => now()->subHour(), 'received_at' => now()->subHour(),
            'outcome' => IntakeEvent::REJECTED, 'outcome_reason' => 'The phone number could not be parsed into a valid format.',
        ])));
        // The other workspace's refusal is not ours.
        $this->asTenant($this->b['tenant'], fn () => IntakeEvent::unguarded(fn () => IntakeEvent::create([
            'uuid' => (string) Str::uuid(), 'channel' => 'landing_page', 'provider' => 'landing_form', 'event_type' => 'landing_submit',
            'first_seen_at' => now(), 'last_seen_at' => now(), 'occurred_at' => now(), 'received_at' => now(),
            'outcome' => IntakeEvent::FAILED, 'outcome_reason' => 'theirs_only',
        ])));

        $site = $this->sources($this->a)['website'];
        $this->assertSame('failing', $site['state']);
        $this->assertSame('phone_invalid', $site['last_error']['reason']);
        $this->assertNull($this->sources($this->a)['api_key']['last_error']);
        $this->assertSame('never', $this->sources($this->a)['api_key']['state']);

        // Something got in after the refusal: the source is fine again, and the error stays visible as the last one.
        $this->arrive($this->a, 'landing_form', null, hoursAgo: 0);
        $site = $this->sources($this->a)['website'];
        $this->assertSame('ok', $site['state']);
        $this->assertSame('phone_invalid', $site['last_error']['reason']);
    }

    public function test_the_status_word_is_the_capability_summarys_and_never_live_verified(): void
    {
        $words = collect($this->sources($this->a))->pluck('status', 'key');
        $this->assertSame('IMPLEMENTED_NOT_VERIFIED', $words['external_crm']);
        $this->assertSame('IMPLEMENTED_NOT_VERIFIED', $words['api_key']);
        $this->assertSame('IMPLEMENTED_NOT_VERIFIED', $words['qr']);
        $this->assertNotContains('LIVE_VERIFIED', $words->all());
    }
}
