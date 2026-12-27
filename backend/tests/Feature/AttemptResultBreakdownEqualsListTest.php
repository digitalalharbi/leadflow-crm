<?php

namespace Tests\Feature;

use App\Enums\ActivityType;
use App\Events\LeadAssigned;
use App\Events\LeadCreated;
use App\Events\LeadSignal;
use App\Events\LeadStageChanged;
use App\Events\LeadWon;
use App\Models\Lead;
use App\Models\User;
use App\Services\Leads\ActivityLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * "What came of the call" and "how was the customer tried": the newest attempt a person made, as a breakdown dimension and as the
 * list its rows open. An automatic message is never an attempt. A row's count is the length of its list for the admin, for a rep
 * (own leads only) and inside a second workspace.
 */
class AttemptResultBreakdownEqualsListTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([LeadCreated::class, LeadSignal::class, LeadAssigned::class, LeadStageChanged::class, LeadWon::class]);
    }

    private function lead(array $t, ?int $owner = null): Lead
    {
        return $this->asTenant($t['tenant'], fn () => Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+9665'.self::uniqueDigits(8), 'assigned_to' => $owner ?? $t['admin']->id]));
    }

    private function log(array $t, Lead $lead, ActivityType $type, ?User $by, array $meta = []): void
    {
        $this->asTenant($t['tenant'], fn () => app(ActivityLogger::class)->log($lead->fresh(), $type, $by, null, $meta));
    }

    /** @return array<string,array{count:int,href:?string}> */
    private function rows(User $who, string $dimension): array
    {
        $data = $this->actingAs($who)->getJson('/api/v1/analytics/breakdown?dimension='.$dimension)->assertOk()->json('data');

        return collect($data['rows'])->mapWithKeys(fn ($r) => [$r['value'] ?? '_none' => $r])->all();
    }

    private function listCount(User $who, ?string $href): int
    {
        return (int) $this->actingAs($who)->getJson(str_replace('/leads?', '/api/v1/leads?', $href).'&per_page=100')->assertOk()->json('meta.total');
    }

    public function test_every_row_opens_a_list_as_long_as_its_count_for_admin_rep_and_other_workspace(): void
    {
        $a = $this->provisionTenant('Attempt A');
        $b = $this->provisionTenant('Attempt B');
        $rep = $this->makeUser($a['tenant']);
        $admin = $a['admin'];

        [$first, $second, $third, , $auto] = [$this->lead($a), $this->lead($a, $rep->id), $this->lead($a, $rep->id), $this->lead($a), $this->lead($a)];
        $this->log($a, $first, ActivityType::Called, $admin, ['attempt_outcome' => 'busy']);
        $this->log($a, $first, ActivityType::NoAnswer, $admin);                         // newest: no answer, by phone
        $this->log($a, $second, ActivityType::WhatsappClicked, $rep);                   // pending, by WhatsApp
        $this->log($a, $third, ActivityType::Called, $rep, ['attempt_outcome' => 'reached']);
        $this->log($a, $auto, ActivityType::WhatsappSent, null, ['attempt_outcome' => 'reached']); // a rule, never an attempt
        $foreign = $this->lead($b);
        $this->log($b, $foreign, ActivityType::Called, $b['admin'], ['attempt_outcome' => 'declined']);

        $result = $this->rows($admin, 'attempt_result');
        $this->assertSame(1, $result['no_answer']['count']);
        $this->assertSame(1, $result['pending']['count']);
        $this->assertSame(1, $result['reached']['count']);
        $this->assertSame(2, $result['_none']['count'], 'untried and automatic-only leads have no result');
        $this->assertNull($result['_none']['href']);
        $this->assertArrayNotHasKey('declined', $result, 'another workspace is never counted');

        $channel = $this->rows($admin, 'attempt_channel');
        $this->assertSame(2, $channel['call']['count']);
        $this->assertSame(1, $channel['whatsapp']['count']);

        foreach (['attempt_result', 'attempt_channel'] as $dimension) {
            foreach ($this->rows($admin, $dimension) as $row) {
                if ($row['href'] !== null) {
                    $this->assertSame($row['count'], $this->listCount($admin, $row['href']), $dimension);
                }
            }
        }

        // A rep is not given the analytics board, but the list filter still obeys what they may see: their own leads only.
        $this->assertSame(1, $this->listCount($rep, '/leads?attempt_result[]=reached'));
        $this->assertSame(1, $this->listCount($rep, '/leads?attempt_result[]=pending'));
        $this->assertSame(0, $this->listCount($rep, '/leads?attempt_result[]=no_answer'), 'that one belongs to the admin');
        // Another workspace never answers for this one.
        $this->assertSame(0, $this->listCount($b['admin'], '/leads?attempt_result[]=no_answer'));
        $this->assertSame(1, $this->listCount($b['admin'], '/leads?attempt_result[]=declined'));
    }

    public function test_the_attempt_dimensions_cross_with_each_other_and_with_a_column_and_every_cell_is_its_list(): void
    {
        $a = $this->provisionTenant('Attempt X');
        $b = $this->provisionTenant('Attempt Y');
        $admin = $a['admin'];

        [$one, $two, $three, $four] = [$this->lead($a), $this->lead($a), $this->lead($a), $this->lead($a)];
        $this->log($a, $one, ActivityType::Called, $admin, ['attempt_outcome' => 'reached']);
        $this->log($a, $two, ActivityType::NoAnswer, $admin);
        $this->log($a, $three, ActivityType::WhatsappClicked, $admin);
        $this->log($a, $four, ActivityType::NoAnswer, $admin);
        $foreign = $this->lead($b);
        $this->log($b, $foreign, ActivityType::NoAnswer, $b['admin']);

        foreach ([['attempt_result', 'attempt_channel', 4], ['attempt_channel', 'attempt_result', 4], ['attempt_result', 'status', 4], ['status', 'attempt_channel', 4]] as [$dimension, $by, $total]) {
            $grid = $this->actingAs($admin)->getJson("/api/v1/analytics/breakdown?dimension={$dimension}&by={$by}")->assertOk()->json('data');

            $this->assertSame($total, $grid['total'], "{$dimension} x {$by}: another workspace is never counted");
            $this->assertSame(0, $grid['outside']);
            $this->assertSame($total, array_sum(array_column($grid['cells'], 'count')));
            foreach ($grid['cells'] as $cell) {
                $this->assertNotNull($cell['href']);
                $this->assertSame($cell['count'], $this->listCount($admin, $cell['href']), "{$dimension} x {$by}");
            }
        }

        $grid = $this->actingAs($admin)->getJson('/api/v1/analytics/breakdown?dimension=attempt_result&by=attempt_channel')->json('data');
        $cell = collect($grid['cells'])->first(fn ($c) => $c['row'] === 'no_answer' && $c['col'] === 'call');
        $this->assertSame(2, $cell['count']);
        $this->actingAs($admin)->getJson('/api/v1/analytics/breakdown?dimension=attempt_result&by=attempt_result')->assertUnprocessable();
    }
}
