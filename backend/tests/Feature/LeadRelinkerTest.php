<?php

namespace Tests\Feature;

use App\Domain\Campaigns\LeadRelinker;
use App\Events\LeadCreated;
use App\Models\Ad;
use App\Models\AdSet;
use App\Models\AuditLog;
use App\Models\Campaign;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * A lead that arrived with ids the campaign table did not know yet is tied to its rows when a sync brings them.
 * Fake rows only; no platform is contacted.
 */
class LeadRelinkerTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        // The arrival event runs listeners that are not what these tests are about.
        Event::fake([LeadCreated::class]);
        $this->a = $this->provisionTenant('Relink A');
        $this->b = $this->provisionTenant('Relink B');
    }

    private function lead(array $t, array $attributes = []): Lead
    {
        return $this->asTenant($t['tenant'], fn () => Lead::create($attributes + [
            'full_name' => 'عميل', 'phone' => '0551234567', 'phone_normalized' => '+9665512'.self::uniqueDigits(5), 'platform' => 'snapchat', 'provider' => 'snapchat',
        ]));
    }

    /** @return array{0:Campaign,1:AdSet,2:Ad} */
    private function synced(array $t, string $campaign = 'c-1', string $adSet = 's-1', string $ad = 'a-1', string $platform = 'snapchat'): array
    {
        return $this->asTenant($t['tenant'], function () use ($campaign, $adSet, $ad, $platform) {
            $c = Campaign::create(['platform' => $platform, 'external_id' => $campaign, 'name' => 'حملة '.$campaign, 'origin' => 'synced']);
            $s = AdSet::create(['campaign_id' => $c->id, 'external_id' => $adSet, 'name' => 'مجموعة '.$adSet]);
            $a = Ad::create(['campaign_id' => $c->id, 'ad_set_id' => $s->id, 'external_id' => $ad, 'name' => 'إعلان '.$ad]);

            return [$c, $s, $a];
        });
    }

    private function relink(array $t): array
    {
        return $this->asTenant($t['tenant'], fn () => app(LeadRelinker::class)->run());
    }

    private function fresh(array $t, Lead $lead): Lead
    {
        return $this->asTenant($t['tenant'], fn () => Lead::query()->reorder()->findOrFail($lead->id));
    }

    public function test_a_lead_that_only_carried_an_ad_id_gets_the_whole_chain_from_the_synced_row(): void
    {
        [$c, $s, $a] = $this->synced($this->a);
        $lead = $this->lead($this->a, ['ad_id' => 'a-1']);

        $result = $this->relink($this->a);

        $row = $this->fresh($this->a, $lead);
        $this->assertSame($c->id, $row->campaign_ref_id);
        $this->assertSame($s->id, $row->ad_set_ref_id);
        $this->assertSame($a->id, $row->ad_ref_id);
        // Blank columns are filled from the very rows the id matched, and from nothing else.
        $this->assertSame('c-1', $row->campaign_id);
        $this->assertSame('حملة c-1', $row->campaign_name);
        $this->assertSame('s-1', $row->adset_id);
        $this->assertSame(1, $result['linked']);
        $this->assertSame(0, $result['conflicts']);
    }

    public function test_a_campaign_id_alone_finds_the_campaign_and_a_second_run_does_nothing(): void
    {
        [$c] = $this->synced($this->a);
        $lead = $this->lead($this->a, ['campaign_id' => 'c-1']);

        $this->assertSame(1, $this->relink($this->a)['linked']);
        $this->assertSame($c->id, $this->fresh($this->a, $lead)->campaign_ref_id);
        $this->assertNull($this->fresh($this->a, $lead)->ad_ref_id, 'no ad was named, so none is invented');

        $again = $this->relink($this->a);
        $this->assertSame(0, $again['linked']);
        $this->assertSame(0, $again['scanned'], 'a linked lead is no longer a candidate');
    }

    public function test_an_ad_that_appears_later_is_added_to_a_lead_that_already_has_its_campaign(): void
    {
        [$c, , $a] = $this->synced($this->a);
        $lead = $this->lead($this->a, ['campaign_id' => 'c-1', 'campaign_ref_id' => $c->id, 'ad_id' => 'a-1', 'campaign_name' => 'اسم كتبه شخص']);

        $this->relink($this->a);

        $row = $this->fresh($this->a, $lead);
        $this->assertSame($a->id, $row->ad_ref_id);
        $this->assertSame($c->id, $row->campaign_ref_id);
        $this->assertSame('اسم كتبه شخص', $row->campaign_name, 'a stored name is never overwritten');
    }

    public function test_an_ad_under_another_campaign_than_the_lead_has_is_a_conflict_and_changes_nothing(): void
    {
        [$c1] = $this->synced($this->a, 'c-1', 's-1', 'a-1');
        $this->synced($this->a, 'c-2', 's-2', 'a-2');
        $lead = $this->lead($this->a, ['campaign_ref_id' => $c1->id, 'campaign_id' => 'c-1', 'ad_id' => 'a-2']);

        $result = $this->relink($this->a);

        $this->assertSame(1, $result['conflicts']);
        $this->assertNull($this->fresh($this->a, $lead)->ad_ref_id);
    }

    public function test_a_platform_that_is_not_the_leads_is_never_matched(): void
    {
        $this->synced($this->a, 'c-1', 's-1', 'a-1', 'tiktok');
        $lead = $this->lead($this->a, ['ad_id' => 'a-1', 'platform' => 'snapchat']);

        $this->relink($this->a);

        $this->assertNull($this->fresh($this->a, $lead)->ad_ref_id);
    }

    public function test_one_workspace_cannot_link_or_be_linked_through_another(): void
    {
        // Workspace B owns the synced rows; workspace A's lead carries the very same ids.
        [$cb] = $this->synced($this->b, 'shared-c', 'shared-s', 'shared-a');
        $leadA = $this->lead($this->a, ['ad_id' => 'shared-a', 'campaign_id' => 'shared-c']);
        $leadB = $this->lead($this->b, ['ad_id' => 'shared-a']);

        $this->assertSame(0, $this->relink($this->a)['linked'], 'A has no such rows');
        $this->assertNull($this->fresh($this->a, $leadA)->campaign_ref_id);
        $this->assertNull($this->fresh($this->a, $leadA)->ad_ref_id);

        $this->assertSame(1, $this->relink($this->b)['linked']);
        $this->assertSame($cb->id, $this->fresh($this->b, $leadB)->campaign_ref_id);
        $this->assertNull($this->fresh($this->a, $leadA)->campaign_ref_id, 'running B did not touch A');
    }

    public function test_the_scheduled_sync_relinks_and_leaves_a_trail_in_that_workspaces_audit_log(): void
    {
        $this->synced($this->a);
        $lead = $this->lead($this->a, ['ad_id' => 'a-1']);

        Artisan::call('leadflow:sync-campaigns', ['--tenant' => $this->a['tenant']->slug]);

        $this->assertNotNull($this->fresh($this->a, $lead)->ad_ref_id);
        $entry = AuditLog::withoutGlobalScopes()->where('tenant_id', $this->a['tenant']->id)->where('action', 'campaigns.leads_relinked')->first();
        $this->assertNotNull($entry);
        $this->assertSame(1, $entry->changes['linked']);
        $this->assertSame(0, AuditLog::withoutGlobalScopes()->where('tenant_id', $this->b['tenant']->id)->where('action', 'campaigns.leads_relinked')->count());
    }
}
