<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Lead;
use App\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The recommended-action contract: signal, reason, action, suggested owner, status, and one metric measured before and
 * after. A sensitive action waits for an admin or a manager inside Mohtam, and another workspace never sees or counts
 * into it (isolation).
 */
class RecommendedActionTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->provisionTenant('Actions A');
        $this->b = $this->provisionTenant('Actions B');
    }

    private function unassigned(array $t, int $n): void
    {
        $this->asTenant($t['tenant'], function () use ($n) {
            for ($i = 0; $i < $n; $i++) {
                Lead::create(['full_name' => 'ع', 'phone_normalized' => '+9665031'.self::uniqueDigits(5), 'status' => 'new']);
            }
        });
    }

    private function propose(array $over = []): array
    {
        return $this->actingAs($this->a['admin'])->postJson('/api/v1/recommended-actions', $over + [
            'signal_kind' => 'anomaly', 'signal_ref' => 'abc', 'reason' => 'ارتفع المتأخر', 'action' => 'assign_leads', 'metric' => 'unassigned', 'owner_role' => 'sales_manager',
        ])->assertCreated()->json('data.action');
    }

    public function test_an_action_is_measured_before_and_after_on_the_list_its_metric_opens(): void
    {
        $this->unassigned($this->a, 3);
        $this->unassigned($this->b, 5);

        $action = $this->propose();
        $this->assertSame('proposed', $action['status']);

        $approved = $this->actingAs($this->a['admin'])->postJson("/api/v1/recommended-actions/{$action['id']}/approve")->assertOk()->json('data.action');
        $this->assertSame(3, $approved['baseline'], "workspace B's leads are not counted");
        $this->assertSame($approved['baseline'], (int) $this->actingAs($this->a['admin'])->getJson('/api/v1/leads?per_page=100&view=unassigned')->json('meta.total'));

        $this->actingAs($this->a['admin'])->postJson("/api/v1/recommended-actions/{$action['id']}/measure")->assertStatus(422);
        $this->actingAs($this->a['admin'])->postJson("/api/v1/recommended-actions/{$action['id']}/execute")->assertOk();

        $this->asTenant($this->a['tenant'], fn () => Lead::query()->limit(2)->update(['assigned_to' => $this->a['admin']->id]));

        $m = $this->actingAs($this->a['admin'])->postJson("/api/v1/recommended-actions/{$action['id']}/measure")->assertOk()->json('data.measure');
        $this->assertSame(['baseline' => 3, 'after' => 1, 'delta' => -2, 'improved' => true], $m);
        $this->assertTrue($this->actingAs($this->a['admin'])->getJson('/api/v1/recommended-actions')->json('data.actions.0.improved'));
    }

    public function test_a_sensitive_action_waits_for_an_admin_or_manager_and_a_foreign_one_is_not_found(): void
    {
        $rep = $this->makeUser($this->a['tenant'], Role::Sales);
        $this->assertTrue($this->propose(['action' => 'send_message', 'metric' => 'awaiting_contact'])['sensitive']);

        $sensitive = $this->propose(['action' => 'pause_campaign']);
        $this->assertTrue($sensitive['sensitive']);
        $this->actingAs($rep)->postJson("/api/v1/recommended-actions/{$sensitive['id']}/approve")->assertForbidden();

        $this->actingAs($this->b['admin'])->postJson("/api/v1/recommended-actions/{$sensitive['id']}/approve")->assertNotFound();
        $this->assertSame([], $this->actingAs($this->b['admin'])->getJson('/api/v1/recommended-actions')->json('data.actions'));

    }

    public function test_the_metric_must_be_a_lead_rule(): void
    {
        $this->actingAs($this->a['admin'])->postJson('/api/v1/recommended-actions', ['signal_kind' => 'anomaly', 'reason' => 'x', 'action' => 'follow_up', 'metric' => 'drop table'])->assertStatus(422);
    }

    public function test_an_action_about_one_project_measures_only_that_project(): void
    {
        $this->asTenant($this->a['tenant'], function () {
            $p = Project::create(['name' => 'مشروع']);
            Lead::create(['full_name' => 'ع', 'phone_normalized' => '+9665041'.self::uniqueDigits(5), 'status' => 'new', 'project_id' => $p->id]);
            Lead::create(['full_name' => 'ع', 'phone_normalized' => '+9665042'.self::uniqueDigits(5), 'status' => 'new']);
        });
        $projectId = $this->asTenant($this->a['tenant'], fn () => Project::query()->value('id'));

        $action = $this->propose(['project_id' => $projectId]);
        $approved = $this->actingAs($this->a['admin'])->postJson("/api/v1/recommended-actions/{$action['id']}/approve")->assertOk()->json('data.action');

        $this->assertSame(1, $approved['baseline'], 'only the project\'s own unassigned lead');
    }

    public function test_channel_actions_need_no_metric_and_only_who_manages_integrations_handles_them(): void
    {
        $manager = $this->makeUser($this->a['tenant'], Role::Manager);
        $rep = $this->makeUser($this->a['tenant'], Role::Sales);

        $retry = $this->actingAs($this->a['admin'])->postJson('/api/v1/recommended-actions', ['signal_kind' => 'insight', 'reason' => 'فشلت المزامنة', 'action' => 'retry_sync'])->assertCreated()->json('data.action');
        $this->assertFalse($retry['sensitive']);
        $this->assertNull($retry['metric']);
        $this->actingAs($this->a['admin'])->postJson("/api/v1/recommended-actions/{$retry['id']}/approve")->assertOk();
        $this->assertNull($this->actingAs($this->a['admin'])->postJson("/api/v1/recommended-actions/{$retry['id']}/measure")->json('data.measure.improved'));

        $reconnect = $this->actingAs($this->a['admin'])->postJson('/api/v1/recommended-actions', ['signal_kind' => 'insight', 'reason' => 'انتهى الربط', 'action' => 'reconnect_channel'])->assertCreated()->json('data.action');
        $this->assertTrue($reconnect['sensitive']);
        $this->actingAs($rep)->postJson("/api/v1/recommended-actions/{$reconnect['id']}/approve")->assertForbidden();
        $this->actingAs($manager)->postJson("/api/v1/recommended-actions/{$reconnect['id']}/approve")->assertForbidden();
        $this->actingAs($rep)->postJson('/api/v1/recommended-actions', ['signal_kind' => 'insight', 'reason' => 'x', 'action' => 'fix_channel'])->assertForbidden();

        $this->actingAs($this->b['admin'])->postJson("/api/v1/recommended-actions/{$reconnect['id']}/approve")->assertNotFound();
        $this->assertSame([], $this->actingAs($this->b['admin'])->getJson('/api/v1/recommended-actions')->json('data.actions'));
        $this->assertSame('approved', $this->actingAs($this->a['admin'])->postJson("/api/v1/recommended-actions/{$reconnect['id']}/approve")->json('data.action.status'));
    }

    public function test_an_action_about_one_campaign_or_ad_measures_only_its_leads_and_not_another_workspaces(): void
    {
        $make = fn (array $t, array $raw) => $this->asTenant($t['tenant'], function () use ($raw) {
            Lead::create(['full_name' => 'ع', 'phone_normalized' => '+9665051'.self::uniqueDigits(5), 'status' => 'new', 'platform' => $raw['platform'], 'campaign_id' => $raw['campaign'], 'ad_id' => $raw['ad']]);
        });
        $make($this->a, ['platform' => 'meta', 'campaign' => 'c1', 'ad' => 'ad1']);
        $make($this->a, ['platform' => 'meta', 'campaign' => 'c1', 'ad' => 'ad2']);
        $make($this->a, ['platform' => 'tiktok', 'campaign' => 'c2', 'ad' => 'ad3']);
        $make($this->b, ['platform' => 'meta', 'campaign' => 'c1', 'ad' => 'ad1']);

        foreach ([['source', 'meta', 2], ['campaign', 'c1', 2], ['ad', 'ad1', 1], ['source', 'tiktok', 1]] as [$kind, $ref, $expected]) {
            $action = $this->propose(['scope_kind' => $kind, 'scope_ref' => $ref]);
            $this->assertSame($kind, $action['scope_kind']);
            $approved = $this->actingAs($this->a['admin'])->postJson("/api/v1/recommended-actions/{$action['id']}/approve")->assertOk()->json('data.action');
            $this->assertSame($expected, $approved['baseline'], "{$kind} {$ref}: only its own leads, never workspace B's");
        }

        $this->actingAs($this->a['admin'])->postJson('/api/v1/recommended-actions', ['signal_kind' => 'anomaly', 'reason' => 'x', 'action' => 'follow_up', 'metric' => 'unassigned', 'scope_kind' => 'galaxy', 'scope_ref' => 'x'])->assertStatus(422);
    }

    public function test_an_unchanged_figure_is_not_reported_as_better_or_worse(): void
    {
        $this->unassigned($this->a, 2);
        $action = $this->propose();
        $this->actingAs($this->a['admin'])->postJson("/api/v1/recommended-actions/{$action['id']}/approve")->assertOk();
        $this->actingAs($this->a['admin'])->postJson("/api/v1/recommended-actions/{$action['id']}/execute")->assertOk();

        $m = $this->actingAs($this->a['admin'])->postJson("/api/v1/recommended-actions/{$action['id']}/measure")->assertOk()->json('data.measure');
        $this->assertSame(0, $m['delta']);
        $this->assertNull($m['improved'], 'no change is neither an improvement nor a regression');
    }
}
