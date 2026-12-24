<?php

namespace Tests\Feature;

use App\Domain\Tracking\LeadOrigins;
use App\Enums\Role;
use App\Models\Ad;
use App\Models\AdSet;
use App\Models\AuditLog;
use App\Models\Campaign;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * The preview-then-apply run that re-attributes paid leads from what they already stored: counted as matched, enriched,
 * unmatched and duplicate, shown against the report totals, applied behind a confirmation, audited once, idempotent, and never
 * choosing a campaign for a lead with no evidence. Snapchat rows with partial raw data; fake rows only, no platform contacted.
 */
class AttributionRunTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->a = $this->provisionTenant('Run A');
        $this->b = $this->provisionTenant('Run B');
    }

    private function lead(array $t, array $attributes = []): Lead
    {
        return $this->asTenant($t['tenant'], fn () => Lead::create($attributes + ['full_name' => 'عميل', 'phone' => '0551234567', 'phone_normalized' => '+9665512'.self::uniqueDigits(5), 'platform' => 'snapchat', 'provider' => 'snapchat']));
    }

    /** One workspace's Snapchat backlog, each row a different amount of raw data. @return array<string,Lead> */
    private function backlog(array $t): array
    {
        $this->asTenant($t['tenant'], function () {
            $campaign = Campaign::create(['platform' => 'snapchat', 'external_id' => 'sc-1', 'name' => 'حملة الهدايا', 'origin' => Campaign::ORIGIN_SYNC]);
            $set = AdSet::create(['campaign_id' => $campaign->id, 'external_id' => 'sq-1', 'name' => 'مجموعة 1']);
            Ad::create(['campaign_id' => $campaign->id, 'ad_set_id' => $set->id, 'external_id' => 'ad-1', 'name' => 'إعلان 1']);
        });

        $original = $this->lead($t, ['provider_lead_id' => 'SC-1']);

        return [
            'named' => $this->lead($t, ['provider_payload' => ['Campaign Name' => 'حملة الشتاء', 'ad_squad_id' => 'sq-9']]),
            'structure' => $this->lead($t, ['provider_payload' => ['Ad ID' => 'ad-1']]),
            'ad_only' => $this->lead($t, ['provider_payload' => ['Ad Name' => 'إعلان بلا حملة']]),
            'noise' => $this->lead($t, ['provider_payload' => ['notes' => 'x', 'city' => 'الرياض']]),
            'empty' => $this->lead($t),
            'original' => $original,
            'repeat' => $this->lead($t, ['provider_lead_id' => 'SC-1', 'provider_payload' => ['Campaign Name' => 'حملة الشتاء']]),
            'already' => $this->lead($t, ['campaign_name' => 'حملة قائمة']),
        ];
    }

    private function preview(array $t, string $platform = 'snapchat'): array
    {
        return $this->actingAs($t['admin'])->getJson('/api/v1/data-quality/attribution-run/preview?platform='.$platform)->assertOk()->json('data');
    }

    private function apply(array $t, string $token, array $extra = [], string $platform = 'snapchat')
    {
        return $this->actingAs($t['admin'])->postJson('/api/v1/data-quality/attribution-run/apply', ['platform' => $platform, 'token' => $token] + $extra);
    }

    public function test_the_preview_counts_matched_enriched_unmatched_and_duplicate_and_writes_nothing(): void
    {
        $rows = $this->backlog($this->a);
        $p = $this->preview($this->a);

        // named + structure = matched; ad_only + already (names a campaign, no row yet) = enriched; noise, empty, original = unmatched; repeat = duplicate.
        $this->assertSame(['scanned' => 8, 'matched' => 2, 'enriched' => 2, 'unmatched' => 3, 'duplicate' => 1], $p['counts']);
        $this->assertSame(8, $p['effect']['before']['leads']);
        $this->assertSame(1, $p['effect']['before']['with_campaign']);
        $this->assertSame(7, $p['effect']['before']['unknown']);
        $this->assertSame(3, $p['effect']['after']['with_campaign'], 'only the two matched leads gain a campaign');
        $this->assertSame(5, $p['effect']['after']['unknown']);
        $this->assertContains('حملة الشتاء', array_column($p['effect']['campaigns'], 'name'));
        $this->assertTrue($p['can_apply']);

        foreach ($rows as $lead) {
            $this->assertSame($lead->campaign_name, $lead->fresh()->campaign_name, 'a preview wrote nothing');
        }
        $this->assertSame(1, $this->asTenant($this->a['tenant'], fn () => Campaign::query()->count()), 'no campaign row was created');
    }

    public function test_apply_needs_confirmation_and_the_token_of_the_current_preview(): void
    {
        $rows = $this->backlog($this->a);
        $p = $this->preview($this->a);

        $this->apply($this->a, $p['token'])->assertStatus(422);
        $this->apply($this->a, $p['token'], ['confirm' => false])->assertStatus(422);
        $this->apply($this->a, str_repeat('a', 40), ['confirm' => true])->assertStatus(409);
        $this->assertNull($rows['named']->fresh()->campaign_name);

        // A row that moves on after the preview makes the preview stale.
        $this->backlogExtra();
        $this->apply($this->a, $p['token'], ['confirm' => true])->assertStatus(409);
        $this->assertNull($rows['named']->fresh()->campaign_name, 'a stale preview wrote nothing');
    }

    private function backlogExtra(): void
    {
        $this->lead($this->a, ['provider_payload' => ['Campaign Name' => 'حملة جديدة بعد المعاينة']]);
    }

    public function test_apply_fills_only_what_has_evidence_audits_once_and_a_second_run_finds_nothing(): void
    {
        $rows = $this->backlog($this->a);
        $p = $this->preview($this->a);

        $result = $this->apply($this->a, $p['token'], ['confirm' => true])->assertOk()->json('data');

        $this->assertSame(4, $result['applied']);
        $this->assertTrue($result['matches_preview'], 'the real totals equal the previewed ones');
        $this->assertSame('حملة الشتاء', $rows['named']->fresh()->campaign_name);
        $this->assertNotNull($rows['named']->fresh()->campaign_ref_id);
        $this->assertSame('sc-1', $rows['structure']->fresh()->campaign_id, 'an ad id that belongs to exactly one synced campaign');
        $this->assertSame('إعلان بلا حملة', $rows['ad_only']->fresh()->ad_name);
        $this->assertNull($rows['ad_only']->fresh()->campaign_name, 'no campaign is invented from an ad name');

        foreach (['noise', 'empty', 'original'] as $unknown) {
            $this->assertNull($rows[$unknown]->fresh()->campaign_name);
            $this->assertNull($rows[$unknown]->fresh()->campaign_id);
            $this->assertNull($rows[$unknown]->fresh()->campaign_ref_id, "{$unknown} stays unknown");
        }
        $this->assertNull($rows['repeat']->fresh()->campaign_name, 'a repeat delivery of the same provider row is left to the duplicate repair');

        $audit = AuditLog::withoutGlobalScopes()->where('action', 'attribution.run.applied')->where('tenant_id', $this->a['tenant']->id)->get();
        $this->assertCount(1, $audit);
        $this->assertSame(4, $audit->first()->changes['applied']);

        // Idempotent: nothing left to match, and applying again changes no total.
        $again = $this->preview($this->a);
        $this->assertSame(0, $again['counts']['matched']);
        $this->assertSame($result['actual_after']['with_campaign'], $again['effect']['before']['with_campaign']);
        $second = $this->apply($this->a, $again['token'], ['confirm' => true])->assertOk()->json('data');
        $this->assertSame(0, $second['applied']);
        $this->assertSame($result['actual_after'], $second['actual_after']);
    }

    public function test_the_report_numbers_equal_the_list_after_the_run(): void
    {
        $this->backlog($this->a);
        $p = $this->preview($this->a);
        $this->apply($this->a, $p['token'], ['confirm' => true])->assertOk();

        $origins = $this->asTenant($this->a['tenant'], fn () => (new LeadOrigins)->build(now()->subYears(5), now()->addDay()));
        $listWithCampaign = $this->asTenant($this->a['tenant'], fn () => Lead::query()->where('platform', 'snapchat')->whereRaw("coalesce(nullif(campaign_name,''), nullif(campaign_id,'')) is not null")->count());

        $this->assertSame($p['effect']['after']['with_campaign'], $listWithCampaign);
        $this->assertSame($p['effect']['after']['unknown'], $origins['paid']['missing'], 'the origins report counts the same unknown leads the preview promised');
    }

    public function test_a_rep_cannot_preview_or_apply(): void
    {
        $this->backlog($this->a);
        $rep = $this->makeUser($this->a['tenant'], Role::Sales);

        $this->actingAs($rep)->getJson('/api/v1/data-quality/attribution-run/preview')->assertForbidden();
        $this->actingAs($rep)->postJson('/api/v1/data-quality/attribution-run/apply', ['token' => str_repeat('a', 40), 'confirm' => true])->assertForbidden();
    }

    public function test_one_workspace_never_previews_or_writes_another_workspaces_leads(): void
    {
        $mine = $this->backlog($this->a);
        $theirs = $this->backlog($this->b);
        $pa = $this->preview($this->a);

        $this->assertSame(8, $pa['counts']['scanned'], 'only this workspace is read');
        $this->apply($this->b, $pa['token'], ['confirm' => true])->assertStatus(409);
        $this->apply($this->a, $pa['token'], ['confirm' => true])->assertOk();

        $this->assertSame('حملة الشتاء', $mine['named']->fresh()->campaign_name);
        $this->assertNull($theirs['named']->fresh()->campaign_name);
        $this->assertNull($theirs['named']->fresh()->campaign_ref_id);
        $this->assertSame(1, $this->asTenant($this->b['tenant'], fn () => Campaign::query()->count()));
        $this->assertFalse(AuditLog::withoutGlobalScopes()->where('action', 'attribution.run.applied')->where('tenant_id', $this->b['tenant']->id)->exists());
    }
}
