<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Ad;
use App\Models\AdSet;
use App\Models\Campaign;
use App\Models\Lead;
use App\Models\MetricSnapshot;
use App\Models\Project;
use App\Models\RecommendedAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Recommendation to action to effect for a campaign that buys leads nobody qualifies: flagged on its own numbers against
 * the workspace's, proposed through the shared recommended-action contract (a sensitive action, approved by a person),
 * and measured before and since once it was carried out. Isolation: another workspace's action on the same campaign
 * reference, and its leads, never reach the first workspace's advice.
 */
class CampaignAdviceTest extends TestCase
{
    use RefreshDatabase;

    private function leads(array $t, Campaign $c, int $n, string $status, int $daysAgo = 1, ?Ad $ad = null): void
    {
        $this->asTenant($t['tenant'], function () use ($c, $n, $status, $daysAgo, $ad) {
            foreach (range(1, $n) as $i) {
                $lead = Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+9665516'.self::uniqueDigits(5), 'status' => $status, 'platform' => $c->platform]);
                DB::table('leads')->where('id', $lead->id)->update(['campaign_ref_id' => $c->id, 'campaign_id' => $c->external_id, 'ad_ref_id' => $ad?->id, 'ad_id' => $ad?->external_id, 'created_at' => now()->subDays($daysAgo)]);
            }
        });
    }

    public function test_a_noisy_campaign_is_advised_proposed_approved_carried_out_and_measured_and_another_workspace_is_not_in_it(): void
    {
        $t = $this->provisionTenant('Advice Co');
        [$noisy, $good] = $this->asTenant($t['tenant'], fn () => [
            Campaign::create(['platform' => 'snapchat', 'external_id' => 'n1', 'name' => 'مزعجة', 'origin' => Campaign::ORIGIN_SYNC, 'status' => 'active']),
            Campaign::create(['platform' => 'tiktok', 'external_id' => 'g1', 'name' => 'جيدة', 'origin' => Campaign::ORIGIN_SYNC, 'status' => 'active']),
        ]);
        $ad = $this->asTenant($t['tenant'], function () use ($noisy) {
            $set = AdSet::create(['campaign_id' => $noisy->id, 'external_id' => 'ns1', 'name' => 'م']);

            return Ad::create(['campaign_id' => $noisy->id, 'ad_set_id' => $set->id, 'external_id' => 'na1', 'name' => 'إعلان مزعج', 'status' => 'active']);
        });
        $this->leads($t, $noisy, 11, 'new', 1, $ad);
        $this->leads($t, $noisy, 1, 'qualified', 1, $ad);
        $goodAd = $this->asTenant($t['tenant'], function () use ($good) {
            $set = AdSet::create(['campaign_id' => $good->id, 'external_id' => 'gs1', 'name' => 'م']);

            return Ad::create(['campaign_id' => $good->id, 'ad_set_id' => $set->id, 'external_id' => 'ga1', 'name' => 'إعلان جيد', 'status' => 'active']);
        });
        $this->leads($t, $good, 2, 'new', 1, $goodAd);
        $this->leads($t, $good, 8, 'qualified', 1, $goodAd);

        $other = $this->provisionTenant('Else Advice Co');
        $this->asTenant($other['tenant'], fn () => RecommendedAction::create([
            'signal_kind' => 'recommendation', 'signal_ref' => $noisy->uuid, 'reason' => 'x', 'action' => 'pause_campaign', 'sensitive' => true,
            'metric' => 'wrong_fit', 'status' => 'executed', 'executed_at' => now()->subDay(),
        ]));

        $advice = fn () => collect($this->actingAs($t['admin'])->getJson('/api/v1/campaigns/advice?days=30')->assertOk()->json('data.advice'));

        // The noisy campaign, its source and its ad are flagged, each on its own level's base; the good ones are not, and the
        // other workspace's executed action on the same reference is not seen.
        $all = $advice();
        $this->assertEqualsCanonicalizing(['campaign', 'source', 'ad'], $all->pluck('level')->all());
        $this->assertSame('review_source', $all->firstWhere('level', 'source')['action']);
        $this->assertSame('snapchat', $all->firstWhere('level', 'source')['subject']['id']);
        $this->assertSame($ad->uuid, $all->firstWhere('level', 'ad')['subject']['id']);
        $this->assertSame('advice', $all->firstWhere('level', 'source')['state']);
        $campaignOnly = fn () => $advice()->where('level', 'campaign')->values();
        $rows = $campaignOnly();
        $this->assertCount(1, $rows);
        $this->assertSame($noisy->uuid, $rows[0]['subject']['id']);
        $this->assertSame('advice', $rows[0]['state']);
        $this->assertSame('pause_campaign', $rows[0]['action']);
        $this->assertEquals(8.3, $rows[0]['what']['rate']);
        $this->assertNull($rows[0]['recommended']);

        // Every row says what the server measures it on: the lead column the shared contract counts.
        $this->assertSame(['kind' => 'campaign', 'ref' => 'n1'], $rows[0]['scope']);
        $this->assertSame(['kind' => 'source', 'ref' => 'snapchat'], $all->firstWhere('level', 'source')['scope']);
        $this->assertSame(['kind' => 'ad', 'ref' => 'na1'], $all->firstWhere('level', 'ad')['scope']);
        $this->assertArrayNotHasKey('impact', $rows[0]);

        // Three of the campaign's leads are flagged wrong fit; another workspace has leads flagged on the very same campaign reference.
        $this->asTenant($t['tenant'], fn () => Lead::query()->where('campaign_id', 'n1')->limit(3)->get()->each(fn ($l) => $l->forceFill(['wrong_fit' => true])->save()));
        $this->asTenant($other['tenant'], function () {
            foreach (range(1, 4) as $i) {
                $l = Lead::create(['full_name' => 'غريب', 'phone_normalized' => '+9665517'.self::uniqueDigits(5), 'status' => 'new', 'platform' => 'snapchat']);
                DB::table('leads')->where('id', $l->id)->update(['campaign_id' => 'n1', 'ad_id' => 'na1', 'wrong_fit' => true]);
            }
        });

        // A person proposes it through the contract, with the scope the row named; it waits, with who proposed it.
        $id = $this->actingAs($t['admin'])->postJson('/api/v1/recommended-actions', [
            'signal_kind' => 'recommendation', 'signal_ref' => $noisy->uuid, 'reason' => 'نسبة التأهيل أقل من نصف المتوسط', 'action' => 'pause_campaign', 'metric' => 'wrong_fit',
            'scope_kind' => $rows[0]['scope']['kind'], 'scope_ref' => $rows[0]['scope']['ref'],
        ])->assertCreated()->json('data.action.id');
        $this->assertSame('waiting', $campaignOnly()[0]['state']);
        $this->assertSame('proposed', $campaignOnly()[0]['recommended']['status']);

        // Approval counts the campaign's own leads, three, and none of the other workspace's four.
        $this->actingAs($t['admin'])->postJson("/api/v1/recommended-actions/{$id}/approve")->assertOk()->assertJsonPath('data.action.baseline', 3);
        $this->actingAs($t['admin'])->postJson("/api/v1/recommended-actions/{$id}/execute")->assertOk();

        // Two of the three were dealt with; measuring counts the same scope again, and reads it as an improvement.
        $this->asTenant($t['tenant'], fn () => Lead::query()->where('campaign_id', 'n1')->where('wrong_fit', true)->limit(2)->get()->each(fn ($l) => $l->forceFill(['wrong_fit' => false])->save()));
        $this->actingAs($t['admin'])->postJson("/api/v1/recommended-actions/{$id}/measure")->assertOk()
            ->assertJsonPath('data.measure.baseline', 3)->assertJsonPath('data.measure.after', 1)->assertJsonPath('data.measure.improved', true);

        $done = $campaignOnly()[0];
        $this->assertSame('done', $done['state']);
        $this->assertSame(3, $done['recommended']['baseline']);
        $this->assertSame(1, $done['recommended']['after']);
    }

    public function test_a_source_action_counts_every_spelling_of_the_source_and_nothing_of_another_workspace(): void
    {
        $t = $this->provisionTenant('Source Scope Co');
        $other = $this->provisionTenant('Else Source Co');

        foreach ([[$t, 'snap', 2], [$t, 'snapchat', 1], [$t, 'tiktok', 5], [$other, 'snapchat', 6]] as [$tenant, $platform, $n]) {
            $this->asTenant($tenant['tenant'], function () use ($platform, $n) {
                foreach (range(1, $n) as $i) {
                    $l = Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+9665518'.self::uniqueDigits(5), 'status' => 'new', 'platform' => $platform]);
                    DB::table('leads')->where('id', $l->id)->update(['wrong_fit' => true]);
                }
            });
        }

        $id = $this->actingAs($t['admin'])->postJson('/api/v1/recommended-actions', [
            'signal_kind' => 'recommendation', 'signal_ref' => 'snapchat', 'reason' => 'r', 'action' => 'review_source', 'metric' => 'wrong_fit', 'scope_kind' => 'source', 'scope_ref' => 'snapchat',
        ])->assertCreated()->json('data.action.id');

        $this->actingAs($t['admin'])->postJson("/api/v1/recommended-actions/{$id}/approve")->assertOk()->assertJsonPath('data.action.baseline', 3);
    }

    public function test_a_campaign_without_enough_leads_is_never_advised(): void
    {
        $t = $this->provisionTenant('Quiet Advice Co');
        $c = $this->asTenant($t['tenant'], fn () => Campaign::create(['platform' => 'meta', 'external_id' => 'q1', 'name' => 'قليلة', 'origin' => Campaign::ORIGIN_SYNC, 'status' => 'active']));
        $this->leads($t, $c, 5, 'new');

        $this->assertSame([], $this->actingAs($t['admin'])->getJson('/api/v1/campaigns/advice?days=30')->assertOk()->json('data.advice'));
    }

    public function test_a_project_limited_person_gets_advice_from_their_own_projects_only_and_a_rep_gets_none(): void
    {
        $t = $this->provisionTenant('Scoped Advice Co');
        [$mine, $theirs] = $this->asTenant($t['tenant'], fn () => [Project::create(['name' => 'مشروعي']), Project::create(['name' => 'مشروع غيري'])]);

        foreach ([[$mine, 'مزعجة لي', 'snapchat'], [$theirs, 'مزعجة لغيري', 'snapchat']] as [$project, $name, $platform]) {
            $c = $this->asTenant($t['tenant'], fn () => Campaign::create(['platform' => $platform, 'external_id' => $name, 'name' => $name, 'origin' => Campaign::ORIGIN_SYNC, 'status' => 'active', 'project_id' => $project->id]));
            $this->leads($t, $c, 11, 'new');
            $this->leads($t, $c, 1, 'qualified');
            DB::table('leads')->where('campaign_ref_id', $c->id)->update(['project_id' => $project->id]);
        }
        // A good campaign in each project keeps the averages honest, so the noisy ones stand out.
        foreach ([$mine, $theirs] as $project) {
            $g = $this->asTenant($t['tenant'], fn () => Campaign::create(['platform' => 'tiktok', 'external_id' => 'g'.$project->id, 'name' => 'جيدة '.$project->id, 'origin' => Campaign::ORIGIN_SYNC, 'status' => 'active', 'project_id' => $project->id]));
            $this->leads($t, $g, 2, 'new');
            $this->leads($t, $g, 8, 'qualified');
            DB::table('leads')->where('campaign_ref_id', $g->id)->update(['project_id' => $project->id]);
        }

        $pm = $this->makeUser($t['tenant'], Role::ProjectManager);
        $this->asTenant($t['tenant'], fn () => $pm->projects()->attach($mine->id));

        $json = $this->actingAs($pm)->getJson('/api/v1/campaigns/advice?days=30');

        $names = collect($json->assertOk()->json('data.advice'))->pluck('subject.name')->all();
        $this->assertContains('مزعجة لي', $names);
        $this->assertNotContains('مزعجة لغيري', $names);
        $this->assertNotContains('جيدة '.$theirs->id, $names);

        $rep = $this->makeUser($t['tenant'], Role::Sales);
        $this->actingAs($rep)->getJson('/api/v1/campaigns/advice?days=30')->assertForbidden();
    }

    public function test_every_advice_row_opens_the_leads_it_counted_and_another_workspace_is_not_in_them(): void
    {
        $t = $this->provisionTenant('Advice List Co');
        $other = $this->provisionTenant('Advice Other Co');
        [$noisy, $good] = $this->asTenant($t['tenant'], fn () => [
            Campaign::create(['platform' => 'snapchat', 'external_id' => 'ln1', 'name' => 'مزعجة', 'origin' => Campaign::ORIGIN_SYNC, 'status' => 'active']),
            Campaign::create(['platform' => 'tiktok', 'external_id' => 'lg1', 'name' => 'جيدة', 'origin' => Campaign::ORIGIN_SYNC, 'status' => 'active']),
        ]);
        $ad = $this->asTenant($t['tenant'], function () use ($noisy) {
            $set = AdSet::create(['campaign_id' => $noisy->id, 'external_id' => 'lns1', 'name' => 'م']);

            return Ad::create(['campaign_id' => $noisy->id, 'ad_set_id' => $set->id, 'external_id' => 'lna1', 'name' => 'إعلان مزعج', 'status' => 'active']);
        });
        $this->leads($t, $noisy, 11, 'new', 1, $ad);
        $this->leads($t, $noisy, 1, 'qualified', 1, $ad);
        $goodAd = $this->asTenant($t['tenant'], function () use ($good) {
            $set = AdSet::create(['campaign_id' => $good->id, 'external_id' => 'lgs1', 'name' => 'م']);

            return Ad::create(['campaign_id' => $good->id, 'ad_set_id' => $set->id, 'external_id' => 'lga1', 'name' => 'إعلان جيد', 'status' => 'active']);
        });
        $this->leads($t, $good, 2, 'new', 1, $goodAd);
        $this->leads($t, $good, 8, 'qualified', 1, $goodAd);
        // Another workspace with a campaign on the same platform: none of its leads may appear in a row or in the list behind it.
        $theirs = $this->asTenant($other['tenant'], fn () => Campaign::create(['platform' => 'snapchat', 'external_id' => 'ln1', 'name' => 'غيرها', 'origin' => Campaign::ORIGIN_SYNC, 'status' => 'active']));
        $this->leads($other, $theirs, 5, 'new', 1);

        $rows = collect($this->actingAs($t['admin'])->getJson('/api/v1/campaigns/advice?days=30')->assertOk()->json('data.advice'));
        $this->assertEqualsCanonicalizing(['campaign', 'source', 'ad'], $rows->pluck('level')->all());

        foreach ($rows as $row) {
            $list = $this->actingAs($t['admin'])->getJson('/api/v1'.$row['href'].'&per_page=100')->assertOk()->json('meta.total');
            $this->assertSame($row['what']['leads'], $list, "{$row['level']} row says {$row['what']['leads']} leads, its list holds {$list}");
        }

        // The other workspace's campaign id, asked for by the first workspace, matches nothing.
        $this->assertSame(0, $this->actingAs($t['admin'])->getJson('/api/v1/leads?campaign_ref='.$theirs->uuid)->assertOk()->json('meta.total'));
    }

    public function test_a_lead_carrying_only_one_of_the_two_campaign_columns_never_makes_a_row_differ_from_its_list(): void
    {
        $t = $this->provisionTenant('Advice Columns Co');
        $c = $this->asTenant($t['tenant'], fn () => Campaign::create(['platform' => 'snapchat', 'external_id' => 'col1', 'name' => 'أعمدة', 'origin' => Campaign::ORIGIN_SYNC, 'status' => 'active']));
        $this->leads($t, $c, 11, 'new', 1);
        $this->leads($t, $c, 1, 'qualified', 1);
        $g = $this->asTenant($t['tenant'], fn () => Campaign::create(['platform' => 'tiktok', 'external_id' => 'col2', 'name' => 'جيدة', 'origin' => Campaign::ORIGIN_SYNC, 'status' => 'active']));
        $this->leads($t, $g, 10, 'qualified', 1);
        // Three leads that carry only the platform's own id (no reference row) and three only the reference (no platform id).
        $this->asTenant($t['tenant'], function () use ($c) {
            foreach (['campaign_id' => $c->external_id, 'campaign_ref_id' => $c->id] as $col => $val) {
                foreach (range(1, 3) as $i) {
                    $lead = Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+9665517'.self::uniqueDigits(5), 'status' => 'new', 'platform' => 'snapchat']);
                    DB::table('leads')->where('id', $lead->id)->update([$col => $val, 'created_at' => now()->subDay()]);
                }
            }
        });

        $row = collect($this->actingAs($t['admin'])->getJson('/api/v1/campaigns/advice?days=30')->assertOk()->json('data.advice'))->firstWhere('level', 'campaign');
        $this->assertNotNull($row);
        // The row counts on the reference column, so its list opens on the same column: the number and the list cannot differ.
        $list = $this->actingAs($t['admin'])->getJson('/api/v1'.$row['href'].'&per_page=100')->assertOk()->json('meta.total');
        $this->assertSame($row['what']['leads'], $list);
        $this->assertSame(15, $list);
    }

    public function test_a_campaign_action_counts_leads_linked_by_the_synced_row_and_by_the_platform_id_once_and_not_another_workspaces(): void
    {
        $t = $this->provisionTenant('Both Columns Co');
        $other = $this->provisionTenant('Else Columns Co');
        $c = $this->asTenant($t['tenant'], fn () => Campaign::create(['platform' => 'meta', 'external_id' => 'k1', 'name' => 'ك', 'origin' => Campaign::ORIGIN_SYNC, 'status' => 'active']));

        $make = function (array $tenant, array $columns) {
            $this->asTenant($tenant['tenant'], function () use ($columns) {
                $l = Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+9665519'.self::uniqueDigits(5), 'status' => 'new', 'platform' => 'meta']);
                DB::table('leads')->where('id', $l->id)->update(['wrong_fit' => true] + $columns);
            });
        };
        $make($t, ['campaign_ref_id' => $c->id]);                               // linked by the synced row only
        $make($t, ['campaign_id' => 'k1']);                                     // carries the platform id only
        $make($t, ['campaign_ref_id' => $c->id, 'campaign_id' => 'k1']);        // both: still one lead
        $make($other, ['campaign_id' => 'k1']);                                 // another workspace, same reference

        $id = $this->actingAs($t['admin'])->postJson('/api/v1/recommended-actions', [
            'signal_kind' => 'recommendation', 'signal_ref' => $c->uuid, 'reason' => 'r', 'action' => 'pause_campaign', 'metric' => 'wrong_fit', 'scope_kind' => 'campaign', 'scope_ref' => 'k1',
        ])->assertCreated()->json('data.action.id');

        $this->actingAs($t['admin'])->postJson("/api/v1/recommended-actions/{$id}/approve")->assertOk()->assertJsonPath('data.action.baseline', 3);
    }

    public function test_moving_budget_from_the_weakest_to_the_strongest_is_a_proposal_that_waits_for_a_manager(): void
    {
        $t = $this->provisionTenant('Shift Co');
        [$weak, $strong] = $this->asTenant($t['tenant'], fn () => [
            Campaign::create(['platform' => 'snapchat', 'external_id' => 'w1', 'name' => 'ضعيفة', 'origin' => Campaign::ORIGIN_SYNC, 'status' => 'active', 'currency' => 'SAR']),
            Campaign::create(['platform' => 'tiktok', 'external_id' => 's1', 'name' => 'قوية', 'origin' => Campaign::ORIGIN_SYNC, 'status' => 'active', 'currency' => 'SAR']),
        ]);
        $this->leads($t, $weak, 11, 'new');
        $this->leads($t, $weak, 1, 'qualified');
        $this->leads($t, $strong, 2, 'new');
        $this->leads($t, $strong, 8, 'qualified');
        foreach ([$weak, $strong] as $c) {
            $this->asTenant($t['tenant'], fn () => MetricSnapshot::create(['platform' => $c->platform, 'level' => 'campaign', 'campaign_id' => $c->id, 'date' => now()->subDay()->toDateString(), 'spend_minor' => 50000, 'currency' => 'SAR']));
        }

        $row = collect($this->actingAs($t['admin'])->getJson('/api/v1/campaigns/advice?days=30')->assertOk()->json('data.advice'))->firstWhere('level', 'budget');
        $this->assertNotNull($row);
        $this->assertSame($weak->uuid, $row['subject']['id']);
        $this->assertSame($strong->uuid, $row['to']['id']);
        $this->assertSame('shift_budget', $row['action']);
        $this->assertSame('advice', $row['state']);

        // It spends money: sensitive, so it only ever waits for a person to approve it and nothing moves by itself.
        $id = $this->actingAs($t['admin'])->postJson('/api/v1/recommended-actions', [
            'signal_kind' => 'recommendation', 'signal_ref' => $weak->uuid, 'reason' => 'r', 'action' => 'shift_budget', 'metric' => 'wrong_fit', 'scope_kind' => 'campaign', 'scope_ref' => 'w1',
        ])->assertCreated()->assertJsonPath('data.action.sensitive', true)->json('data.action.id');
        $this->assertSame('waiting', collect($this->actingAs($t['admin'])->getJson('/api/v1/campaigns/advice?days=30')->json('data.advice'))->firstWhere('level', 'budget')['state']);

        // A rep cannot decide it, and another workspace sees no such advice.
        $rep = $this->makeUser($t['tenant'], Role::Sales);
        $this->actingAs($rep)->postJson("/api/v1/recommended-actions/{$id}/approve")->assertStatus(403);
        $other = $this->provisionTenant('Else Shift Co');
        $this->assertNull(collect($this->actingAs($other['admin'])->getJson('/api/v1/campaigns/advice?days=30')->json('data.advice'))->firstWhere('level', 'budget'));
    }
}
