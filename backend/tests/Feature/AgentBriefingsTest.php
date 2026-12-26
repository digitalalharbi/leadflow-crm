<?php

namespace Tests\Feature;

use App\Domain\Agents\Brain\AgentBrain;
use App\Domain\Agents\Brain\BrainFactory;
use App\Domain\Agents\Brain\BrainReply;
use App\Enums\Role;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The two explainable agent reads. Each finding's count is the list its rule opens, is read over everything the person may
 * see (not what a screen loaded), shows its evidence and says it uses no model. Isolation: workspace B never reaches A.
 */
class AgentBriefingsTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->provisionTenant('Briefing A');
        $this->b = $this->provisionTenant('Briefing B');
    }

    private function lead(array $t, array $over = []): Lead
    {
        return $this->asTenant($t['tenant'], fn () => Lead::create($over + ['full_name' => 'عميل', 'phone_normalized' => '+9665041'.self::uniqueDigits(5), 'status' => 'new']));
    }

    private function read(array $t, string $kind, $as = null): array
    {
        return $this->actingAs($as ?? $t['admin'])->getJson("/api/v1/agents/briefings/{$kind}")->assertOk()->json('data.briefing');
    }

    public function test_lost_risk_counts_everything_the_manager_may_see_and_shows_its_evidence(): void
    {
        for ($i = 0; $i < 7; $i++) {
            $this->lead($this->a, ['full_name' => "حار {$i}", 'temperature' => 'hot']);
        }
        $this->lead($this->b, ['temperature' => 'hot']);

        $brief = $this->read($this->a, 'lost-risk');

        $this->assertFalse($brief['uses_ai']);
        $hot = collect($brief['findings'])->firstWhere('metric', 'hot_unassigned');
        $this->assertSame(7, $hot['count'], 'all seven, though only five are shown as evidence; B is not counted');
        $this->assertCount(5, $hot['evidence']);
        $this->assertStringContainsString('7 عميل حار', $hot['why']);
        $this->assertSame(['signal_kind' => 'agent', 'signal_ref' => 'lost_risk:hot_unassigned', 'action' => 'assign_leads', 'owner_role' => 'manager', 'metric' => 'hot_unassigned', 'sensitive' => false], $hot['proposal']);

        // The same number is what the lead list opens and what a recommended action will count at approval.
        $this->assertSame(7, (int) $this->actingAs($this->a['admin'])->getJson('/api/v1/leads?per_page=100&view=hot_unassigned')->json('meta.total'));
        $filed = $this->actingAs($this->a['admin'])->postJson('/api/v1/recommended-actions', $hot['proposal'] + ['reason' => $hot['why']])->assertCreated()->json('data.action');
        $approved = $this->actingAs($this->a['admin'])->postJson("/api/v1/recommended-actions/{$filed['id']}/approve")->assertOk()->json('data.action');
        $this->assertSame(7, $approved['baseline']);
    }

    public function test_a_rep_reads_only_the_leads_assigned_to_them(): void
    {
        $rep = $this->asTenant($this->a['tenant'], fn () => $this->makeUser($this->a['tenant'], Role::Sales));
        $this->lead($this->a, ['temperature' => 'hot']);
        $this->lead($this->a, ['assigned_to' => $rep->id, 'status' => 'contacted', 'first_contact_at' => now()->subDays(4), 'last_contact_at' => now()->subDays(4), 'full_name' => 'ما ردّ']);
        $this->lead($this->a, ['status' => 'contacted', 'first_contact_at' => now()->subDays(4), 'last_contact_at' => now()->subDays(4), 'full_name' => 'لزميل']);

        $brief = $this->read($this->a, 'lost-risk', $rep);

        $this->assertSame('mine', $brief['scope']);
        $this->assertNull(collect($brief['findings'])->firstWhere('metric', 'hot_unassigned'), 'the unowned hot lead is not the rep\'s to see');
        $names = collect($brief['findings'])->flatMap(fn ($f) => array_column($f['evidence'], 'name'))->all();
        $this->assertNotContains('لزميل', $names);
        $this->assertContains('ما ردّ', $names);

        // A rep cannot file a recommended action; only the team that sees every lead can.
        $this->actingAs($rep)->postJson('/api/v1/recommended-actions', ['signal_kind' => 'agent', 'reason' => 'x', 'action' => 'follow_up', 'metric' => 'overdue'])->assertForbidden();
    }

    public function test_every_role_that_sees_all_leads_can_file_a_finding_and_nobody_else_can(): void
    {
        $this->lead($this->a, ['status' => 'contacted', 'first_contact_at' => now()->subDays(4), 'last_contact_at' => now()->subDays(4)]);
        $body = ['signal_kind' => 'agent', 'signal_ref' => 'lost_risk:no_reply_48h', 'reason' => 'ما ردّوا', 'action' => 'follow_up', 'metric' => 'no_reply_48h', 'owner_role' => 'sales'];

        foreach ([Role::Manager, Role::MarketingManager, Role::SalesManager] as $role) {
            $who = $this->asTenant($this->a['tenant'], fn () => $this->makeUser($this->a['tenant'], $role));
            $this->actingAs($who)->postJson('/api/v1/recommended-actions', $body)->assertCreated();
        }

        foreach ([Role::Sales, Role::ClientViewer, Role::BrokerViewer] as $role) {
            $who = $this->asTenant($this->a['tenant'], fn () => $this->makeUser($this->a['tenant'], $role));
            $this->actingAs($who)->postJson('/api/v1/recommended-actions', $body)->assertForbidden();
        }

        // Filing is not approving: a manager still cannot approve what the matrix reserves for approvers.
        $filed = $this->actingAs($this->a['admin'])->postJson('/api/v1/recommended-actions', $body)->assertCreated()->json('data.action');
        $this->assertSame('proposed', $filed['status']);

        // Another workspace's admin cannot see or approve it.
        $this->actingAs($this->b['admin'])->postJson("/api/v1/recommended-actions/{$filed['id']}/approve")->assertNotFound();
    }

    public function test_today_priorities_are_the_persons_own_queue_with_a_reason_each(): void
    {
        $rep = $this->asTenant($this->a['tenant'], fn () => $this->makeUser($this->a['tenant'], Role::Sales));
        $mine = $this->lead($this->a, ['assigned_to' => $rep->id, 'full_name' => 'جديد لي']);
        $this->lead($this->a, ['assigned_to' => null, 'full_name' => 'بلا مندوب']);
        $this->lead($this->b, ['full_name' => 'من مساحة ثانية']);

        $brief = $this->read($this->a, 'today', $rep);

        $this->assertFalse($brief['uses_ai']);
        $row = collect($brief['items'])->firstWhere('id', $mine->uuid);
        $this->assertNotNull($row);
        $this->assertNotSame('', $row['why']);
        $names = array_column($brief['items'], 'name');
        $this->assertNotContains('من مساحة ثانية', $names);
        $this->assertSame(count($brief['items']), $brief['counts']['total'], 'the queue is one lead per row and the count is its length');
        $this->assertSame('unassigned', collect($brief['items'])->firstWhere('name', 'بلا مندوب')['kind'] ?? null, 'the unowned pile is offered as a claim, and says so');
    }

    /** @return array<string,mixed> */
    private function stale(array $t, array $over): Lead
    {
        return $this->lead($t, $over + ['status' => 'contacted', 'first_contact_at' => now()->subDays(4), 'last_contact_at' => now()->subDays(4)]);
    }

    public function test_a_finding_names_the_source_campaign_and_ad_behind_it_and_each_count_is_the_list_it_opens(): void
    {
        // snap and snapchat are one source; two campaigns; one ad.
        $this->stale($this->a, ['platform' => 'snap', 'campaign_id' => 'c-1', 'campaign_name' => 'حملة أولى', 'ad_id' => 'ad-1', 'ad_name' => 'إعلان']);
        $this->stale($this->a, ['platform' => 'snapchat', 'campaign_id' => 'c-1', 'campaign_name' => 'حملة أولى', 'ad_id' => 'ad-1', 'ad_name' => 'إعلان']);
        $this->stale($this->a, ['platform' => 'meta', 'campaign_id' => 'c-2', 'campaign_name' => 'حملة ثانية']);
        // The same ids in another workspace change nothing here.
        $this->stale($this->b, ['platform' => 'snap', 'campaign_id' => 'c-1', 'ad_id' => 'ad-1']);

        $finding = collect($this->read($this->a, 'lost-risk')['findings'])->firstWhere('metric', 'no_reply_48h');
        $this->assertSame(3, $finding['count']);

        $by = collect($finding['scopes'])->groupBy('kind')->map->first();
        $this->assertSame(['snapchat', 2], [$by['source']['ref'], $by['source']['count']], 'the two spellings are one source');
        $this->assertSame(['c-1', 2], [$by['campaign']['ref'], $by['campaign']['count']]);
        $this->assertSame(['ad-1', 2], [$by['ad']['ref'], $by['ad']['count']]);

        foreach ($finding['scopes'] as $scope) {
            $list = $this->actingAs($this->a['admin'])->getJson('/api/v1'.$scope['list'].'&per_page=1')->assertOk()->json('meta.total');
            $this->assertSame($scope['count'], $list, "{$scope['kind']} chip equals the list it opens");
        }

        $other = collect($this->read($this->b, 'lost-risk')['findings'])->firstWhere('metric', 'no_reply_48h');
        $this->assertSame(1, $other['count'], 'workspace B counts only its own');
        $this->assertSame(0, $this->actingAs($this->b['admin'])->getJson('/api/v1/leads?view=no_reply_48h&campaign_ref=c-2&per_page=1')->json('meta.total'), "A's campaign is not B's list");
    }

    public function test_a_scoped_proposal_is_measured_on_its_own_source_and_nowhere_else(): void
    {
        $mine = $this->stale($this->a, ['platform' => 'snap', 'campaign_id' => 'c-1']);
        $this->stale($this->a, ['platform' => 'snapchat', 'campaign_id' => 'c-1']);
        $this->stale($this->a, ['platform' => 'meta', 'campaign_id' => 'c-2']);

        $finding = collect($this->read($this->a, 'lost-risk')['findings'])->firstWhere('metric', 'no_reply_48h');
        $scope = collect($finding['scopes'])->firstWhere('kind', 'source');
        $filed = $this->actingAs($this->a['admin'])->postJson('/api/v1/recommended-actions', $finding['proposal'] + ['reason' => $finding['why'], 'scope_kind' => 'source', 'scope_ref' => $scope['ref']])->assertCreated()->json('data.action');

        $approved = $this->actingAs($this->a['admin'])->postJson("/api/v1/recommended-actions/{$filed['id']}/approve")->assertOk()->json('data.action');
        $this->assertSame(2, $approved['baseline'], 'only the snap family, not the 3 of the workspace');

        $this->actingAs($this->a['admin'])->postJson("/api/v1/recommended-actions/{$filed['id']}/execute")->assertOk();
        $this->asTenant($this->a['tenant'], fn () => $mine->forceFill(['last_contact_at' => now()])->save());
        $measured = $this->actingAs($this->a['admin'])->postJson("/api/v1/recommended-actions/{$filed['id']}/measure")->assertOk()->json('data.measure');
        $this->assertSame(1, $measured['after']);
        $this->assertTrue($measured['improved']);

        // Another workspace cannot step it.
        $this->actingAs($this->b['admin'])->postJson("/api/v1/recommended-actions/{$filed['id']}/measure")->assertNotFound();
    }

    public function test_the_model_is_told_the_size_of_each_part_and_the_answer_cites_a_list_for_each(): void
    {
        $this->stale($this->a, ['platform' => 'snap', 'campaign_id' => 'c-1', 'campaign_name' => 'اسم حملة سري']);
        $this->fakeBrain('{"explanation":"أغلبها من سناب."}');

        $brief = $this->read($this->a, 'lost-risk');

        $scoped = collect($brief['ai']['sources'])->where('rule', 'no_reply_48h')->whereNotNull('scope');
        $this->assertTrue($scoped->contains(fn ($s) => $s['scope'] === 'source' && str_contains($s['list'], 'platform[]=snap')));
        $this->assertTrue($scoped->contains(fn ($s) => $s['scope'] === 'campaign' && $s['list'] === '/leads?view=no_reply_48h&campaign_ref=c-1'));
    }

    public function test_a_late_first_call_is_said_in_hours_or_days_not_thousands_of_minutes(): void
    {
        $late = $this->lead($this->a, ['full_name' => 'متأخر', 'status' => 'new', 'assigned_to' => $this->a['admin']->id]);
        $this->asTenant($this->a['tenant'], fn () => $late->forceFill(['created_at' => now()->subDays(20)])->save());

        $why = collect($this->read($this->a, 'today', $this->a['admin'])['items'])->pluck('why')->implode(' ');

        $this->assertStringNotContainsString('دقيقة', $why);
        $this->assertMatchesRegularExpression('/تأخرنا عليه \d+ (يوم|ساعة)/u', $why);
    }

    public function test_workspace_b_reads_its_own_findings_only(): void
    {
        $this->lead($this->a, ['temperature' => 'hot', 'full_name' => 'سرّ ألفا']);

        $brief = $this->read($this->b, 'lost-risk');

        $this->assertSame([], $brief['findings']);
        $this->assertStringNotContainsString('سرّ ألفا', json_encode($brief, JSON_UNESCAPED_UNICODE));
        $this->actingAs($this->b['admin'])->getJson('/api/v1/agents/briefings/other')->assertNotFound();
    }

    private function fakeBrain(?string $text, string $state = 'ready', bool $throws = false): void
    {
        $brain = new class($text, $state, $throws) implements AgentBrain
        {
            public array $seen = [];

            public function __construct(private ?string $text, private string $state, private bool $throws) {}

            public function status(): array
            {
                return ['state' => $this->state, 'reason' => $this->state === 'ready' ? null : 'platform_closed'];
            }

            public function think(string $agent, array $system, array $messages, array $tools): BrainReply
            {
                $this->seen = $messages;
                if ($this->throws) {
                    throw new \RuntimeException('down');
                }

                return new BrainReply((string) $this->text, [], [], 'end_turn', [], 'fake-model');
            }
        };
        $factory = \Mockery::mock(BrainFactory::class);
        $factory->shouldReceive('make')->andReturn($brain);
        $this->app->instance(BrainFactory::class, $factory);
    }

    private function twoRisks(): void
    {
        $this->lead($this->a, ['temperature' => 'hot', 'full_name' => 'سرّي الاسم']);
        $this->lead($this->a, ['status' => 'contacted', 'first_contact_at' => now()->subDays(4), 'last_contact_at' => now()->subDays(4)]);
    }

    public function test_with_a_model_the_explanation_and_order_are_added_but_numbers_and_names_stay_the_rules(): void
    {
        $this->twoRisks();
        $this->fakeBrain('```json'."\n".json_encode(['explanation' => 'عميل حار بلا مندوب أهم.', 'order' => ['no_reply_48h', 'hot_unassigned', 'invented']], JSON_UNESCAPED_UNICODE)."\n```");

        $brief = $this->read($this->a, 'lost-risk');

        $this->assertTrue($brief['uses_ai']);
        $this->assertSame('used', $brief['ai']['state']);
        $this->assertSame('fake-model', $brief['ai']['model']);
        $this->assertSame('low', $brief['ai']['confidence'], 'decided from how much data there is');
        $order = array_column($brief['findings'], 'metric');
        $this->assertSame(['no_reply_48h', 'hot_unassigned'], array_slice($order, 0, 2), 'reordered as asked');
        $this->assertNotContains('invented', $order, 'a rule the rules did not find is dropped');
        $this->assertSame(1, collect($brief['findings'])->firstWhere('metric', 'hot_unassigned')['count']);
        $this->assertSame('/leads?view=hot_unassigned', collect($brief['ai']['sources'])->firstWhere('rule', 'hot_unassigned')['list']);
    }

    public function test_the_model_never_sees_a_name_and_a_closed_or_failing_model_leaves_the_rules_marked_not_ai(): void
    {
        $this->twoRisks();
        $this->fakeBrain('not json at all');
        $this->assertFalse($this->read($this->a, 'lost-risk')['uses_ai']);

        $this->fakeBrain(null, 'blocked');
        $closed = $this->read($this->a, 'lost-risk');
        $this->assertFalse($closed['uses_ai']);
        $this->assertSame('platform_closed', $closed['ai']['reason']);
        $this->assertNotSame([], $closed['findings']);

        $this->fakeBrain(null, 'ready', true);
        $failed = $this->read($this->a, 'lost-risk');
        $this->assertFalse($failed['uses_ai']);
        $this->assertSame('model_error', $failed['ai']['reason']);
    }

    public function test_the_prompt_carries_counts_only_and_workspace_b_gets_nothing_to_explain(): void
    {
        $this->twoRisks();
        $this->fakeBrain(json_encode(['explanation' => 'ok', 'order' => []]));
        $this->read($this->a, 'lost-risk');
        $brain = app(BrainFactory::class)->make();
        $sent = json_encode($brain->seen, JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('سرّي الاسم', $sent);
        $this->assertStringContainsString('hot_unassigned', $sent);

        $b = $this->read($this->b, 'lost-risk');
        $this->assertFalse($b['uses_ai']);
        $this->assertSame('nothing_to_explain', $b['ai']['state']);
    }

    public function test_today_and_conversion_are_explained_by_the_model_from_counts_with_server_confidence(): void
    {
        $rep = $this->asTenant($this->a['tenant'], fn () => $this->makeUser($this->a['tenant'], Role::Sales));
        $this->lead($this->a, ['assigned_to' => $rep->id, 'full_name' => 'اسم سرّي']);
        $won = $this->lead($this->a, ['status' => 'won']);
        $this->asTenant($this->a['tenant'], fn () => $won->forceFill(['first_attempt_at' => now()->subDays(3), 'first_reached_at' => now()->subDays(3)])->save());
        $this->fakeBrain(json_encode(['explanation' => 'ابدأ بالجديد.']));

        $today = $this->read($this->a, 'today', $rep);
        $this->assertTrue($today['uses_ai']);
        $this->assertSame('low', $today['ai']['confidence']);

        $conv = $this->read($this->a, 'conversion');
        $this->assertTrue($conv['uses_ai']);
        $this->assertSame(2, $conv['total']);
        $this->assertSame(['attempted', 'reached', 'cohort_qualified', 'cohort_visit', 'cohort_won'], array_column($conv['steps'], 'step'));
        $this->assertSame(1, $conv['steps'][0]['count']);
        $this->assertSame(50.0, (float) $conv['steps'][0]['rate'], 'a step is a share of the step before it');

        $sent = json_encode(app(BrainFactory::class)->make()->seen, JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('اسم سرّي', $sent);

        // Without a model both stay the rules, marked as such.
        $this->fakeBrain(null, 'blocked');
        $this->assertFalse($this->read($this->a, 'conversion')['uses_ai']);
        $this->assertFalse($this->read($this->a, 'today', $rep)['uses_ai']);

        // Workspace B's funnel is empty and never contains A's.
        $this->assertSame(0, $this->read($this->b, 'conversion')['total']);
    }

    public function test_a_customer_journey_is_read_only_for_a_lead_the_person_may_see_and_carries_no_name(): void
    {
        $rep = $this->asTenant($this->a['tenant'], fn () => $this->makeUser($this->a['tenant'], Role::Sales));
        $mine = $this->lead($this->a, ['assigned_to' => $rep->id, 'full_name' => 'اسم سرّي', 'last_contact_at' => now()->subDays(2)]);
        $theirs = $this->lead($this->a, ['full_name' => 'لزميل']);
        $this->fakeBrain(json_encode(['explanation' => 'تواصل معه اليوم.']));

        $brief = $this->actingAs($rep)->getJson("/api/v1/agents/briefings/journey/{$mine->uuid}")->assertOk()->json('data.briefing');
        $this->assertTrue($brief['uses_ai']);
        $this->assertSame(2, $brief['facts']['days_since_contact']);
        $this->assertStringNotContainsString('اسم سرّي', json_encode(app(BrainFactory::class)->make()->seen, JSON_UNESCAPED_UNICODE));

        $this->actingAs($rep)->getJson("/api/v1/agents/briefings/journey/{$theirs->uuid}")->assertNotFound();
        $this->actingAs($this->b['admin'])->getJson("/api/v1/agents/briefings/journey/{$mine->uuid}")->assertNotFound();
    }
}
