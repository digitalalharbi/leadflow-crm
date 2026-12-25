<?php

namespace Tests\Feature;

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

    public function test_workspace_b_reads_its_own_findings_only(): void
    {
        $this->lead($this->a, ['temperature' => 'hot', 'full_name' => 'سرّ ألفا']);

        $brief = $this->read($this->b, 'lost-risk');

        $this->assertSame([], $brief['findings']);
        $this->assertStringNotContainsString('سرّ ألفا', json_encode($brief, JSON_UNESCAPED_UNICODE));
        $this->actingAs($this->b['admin'])->getJson('/api/v1/agents/briefings/other')->assertNotFound();
    }
}
