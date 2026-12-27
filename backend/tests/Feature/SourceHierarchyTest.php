<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\LeadSourceEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The top of the hierarchy holds ad platforms and every other door together, each with a mark. A row's number is the length
 * of the list it opens, spellings of one source are one row, and another workspace's leads are in none of them.
 *
 * Tenant isolation: `test_rows_equal_their_lists_and_another_workspace_is_in_none`.
 */
class SourceHierarchyTest extends TestCase
{
    use RefreshDatabase;

    private function lead(array $t, string $platform, bool $event = true): void
    {
        $this->asTenant($t['tenant'], function () use ($t, $platform, $event) {
            $lead = Lead::create(['platform' => $platform, 'full_name' => 'ع', 'phone_normalized' => '+9665063'.self::uniqueDigits(5), 'status' => 'new', 'assigned_to' => $t['admin']->id]);
            $event && LeadSourceEvent::create(['lead_id' => $lead->id, 'provider' => $platform, 'provider_lead_id' => 'pl-'.$lead->id, 'received_at' => now(), 'was_duplicate' => false]);
        });
    }

    public function test_rows_equal_their_lists_and_another_workspace_is_in_none(): void
    {
        $a = $this->provisionTenant('Src A');
        $b = $this->provisionTenant('Src B');

        foreach (['meta', 'facebook', 'snapchat', 'snap'] as $p) {
            $this->lead($a, $p);
        }
        $this->lead($a, 'landing_page');
        $this->lead($a, 'website');
        $this->lead($a, 'webhook', false);
        $this->lead($a, 'whatsapp');
        $this->lead($a, 'manual', false);
        $this->lead($b, 'meta');
        $this->lead($b, 'landing_page');
        $this->lead($b, 'whatsapp');

        $this->actingAs($a['admin']);
        $rows = collect($this->getJson('/api/v1/ad-hierarchy?level=source')->assertOk()->json('data.rows'));
        $by = $rows->keyBy('id');

        $this->assertSame(2, $by['meta']['leads'], 'meta and facebook are one source');
        $this->assertSame(2, $by['snapchat']['leads']);
        $this->assertSame(2, $by['landing_page']['leads']);
        $this->assertSame('ad', $by['meta']['kind']);
        $this->assertSame('form', $by['landing_page']['kind']);
        $this->assertSame('webhook', $by['webhook']['kind']);
        $this->assertSame('chat', $by['whatsapp']['kind']);
        $this->assertSame('manual', $by['manual']['kind']);
        $this->assertSame(9, $rows->sum('leads'));

        // A source with no events has no registration figure (a dash), not zero.
        $this->assertNull($by['webhook']['registrations']);
        $this->assertNull($by['manual']['registrations']);
        $this->assertSame(2, $by['meta']['registrations']);

        // What a kind can give below it is said: WhatsApp never gives an ad set.
        $this->assertSame('no', $by['whatsapp']['levels']['ad_set']);
        $this->assertNull($by['manual']['levels']['ad_set']);

        foreach ($rows as $r) {
            $q = parse_url($r['href'], PHP_URL_QUERY);
            $this->assertSame($r['leads'], (int) $this->getJson('/api/v1/leads?'.$q.'&per_page=100')->assertOk()->json('meta.total'), "{$r['id']} is not its list");
        }
    }
}
