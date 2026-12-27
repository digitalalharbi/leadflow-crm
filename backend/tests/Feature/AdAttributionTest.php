<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\LeadAttribution;
use App\Models\LeadSourceEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** One ad's leads split by how sure the attribution is: the parts add up, each opens its own list, another workspace changes nothing. */
class AdAttributionTest extends TestCase
{
    use RefreshDatabase;

    private function lead(array $t, ?string $status, bool $current = true, bool $event = true): void
    {
        $this->asTenant($t['tenant'], function () use ($t, $status, $current, $event) {
            $lead = Lead::create(['full_name' => 'ع', 'phone_normalized' => '+9665063'.self::uniqueDigits(5), 'status' => 'new', 'platform' => 'meta', 'campaign_id' => 'C1', 'ad_id' => 'A1', 'assigned_to' => $t['admin']->id]);
            $event && LeadSourceEvent::create(['lead_id' => $lead->id, 'provider' => 'meta', 'provider_lead_id' => 'pl-'.$lead->id, 'received_at' => now(), 'was_duplicate' => false]);
            $status && LeadAttribution::create(['lead_id' => $lead->id, 'status' => $status, 'window_days' => 30, 'is_current' => $current, 'computed_at' => now()]);
        });
    }

    public function test_the_split_adds_up_each_part_opens_its_list_and_another_workspace_is_not_in_it(): void
    {
        $a = $this->provisionTenant('Attr A');
        $b = $this->provisionTenant('Attr B');
        $c = $this->provisionTenant('Attr C');
        $this->lead($a, 'verified');
        $this->lead($a, 'verified');
        $this->lead($a, 'inferred');
        $this->lead($a, 'unattributed', true, false);
        $this->lead($a, 'verified', false); // an old, superseded row: this lead has no current one
        $this->lead($a, null);
        // The same ad id in another workspace, all verified.
        $this->lead($b, 'verified');
        $this->lead($b, 'verified');

        $r = $this->actingAs($a['admin'])->getJson('/api/v1/ad-attribution?source=meta&ad=A1')->assertOk()->json('data.attribution');
        $this->assertSame(6, $r['unique']['count']);
        $this->assertSame(5, $r['registrations']); // the typed lead with no event is not a registration
        $this->assertSame(2, $r['classes']['verified']['count']);
        $this->assertSame(1, $r['classes']['inferred']['count']);
        $this->assertSame(1, $r['classes']['unattributed']['count']);
        $this->assertSame(2, $r['classes']['none']['count']);
        $this->assertSame($r['unique']['count'], collect($r['classes'])->sum('count'));

        foreach ([...array_values($r['classes']), $r['unique']] as $part) {
            $q = parse_url($part['href'], PHP_URL_QUERY);
            $this->assertSame($part['count'], (int) $this->getJson('/api/v1/leads?'.$q.'&per_page=100')->assertOk()->json('meta.total'));
        }

        $rb = $this->actingAs($b['admin'])->getJson('/api/v1/ad-attribution?source=meta&ad=A1')->json('data.attribution');
        $this->assertSame(2, $rb['unique']['count']);
        $this->assertSame(2, $rb['classes']['verified']['count']);

        // A workspace with no such ad has nothing: registrations is a dash (null), never zero.
        $rc = $this->actingAs($c['admin'])->getJson('/api/v1/ad-attribution?source=meta&ad=A1')->json('data.attribution');
        $this->assertSame(0, $rc['unique']['count']);
        $this->assertNull($rc['registrations']);
    }
}
