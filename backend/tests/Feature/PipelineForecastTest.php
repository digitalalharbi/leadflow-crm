<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\LostReason;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PipelineForecastTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private function lead(array $attributes = []): Lead
    {
        $this->n++;
        $stalledSince = $attributes['stalled_days'] ?? null;
        unset($attributes['stalled_days']);

        $lead = Lead::create(array_merge([
            'full_name' => 'عميل '.$this->n,
            'phone_normalized' => '+9665'.str_pad((string) (20000000 + $this->n), 8, '0', STR_PAD_LEFT),
            'status' => 'new',
        ], $attributes));

        if ($stalledSince) {
            $lead->forceFill(['created_at' => now()->subDays($stalledSince + 1), 'last_contact_at' => now()->subDays($stalledSince)])->save();
        }

        return $lead;
    }

    private function stage(array $data, string $status): array
    {
        return collect($data['stages'])->firstWhere('status', $status);
    }

    public function test_a_stage_with_no_entered_value_is_a_dash_never_zero_or_a_guess(): void
    {
        $t = $this->provisionTenant('Forecast Dash Co');

        $this->asTenant($t['tenant'], function () {
            // A budget and a project price exist, but nobody entered an expected value.
            $this->lead(['status' => 'qualified', 'budget_max' => 900000]);
            $this->lead(['status' => 'contacted', 'expected_value_minor' => 5000000]);
        });

        $data = $this->actingAs($t['admin'])->getJson('/api/v1/pipeline/forecast')->assertOk()->json('data');

        $this->assertNull($this->stage($data, 'qualified')['stage_value']);
        $this->assertNull($this->stage($data, 'qualified')['weighted_value']);
        $this->assertSame(50000.0, (float) $this->stage($data, 'contacted')['stage_value']);
        $this->assertSame(50000.0, (float) $data['totals']['pipeline_value']);
        $this->assertSame(1, $this->stage($data, 'contacted')['valued']);
        // Nobody has set a chance and there is no history to derive one from: no weighted figure.
        $this->assertNull($this->stage($data, 'contacted')['probability']);
        $this->assertNull($data['totals']['weighted_value']);
    }

    public function test_the_workspace_sets_the_chance_and_the_weighted_forecast_follows(): void
    {
        $t = $this->provisionTenant('Forecast Weighted Co');

        $this->asTenant($t['tenant'], function () {
            $this->lead(['status' => 'qualified', 'expected_value_minor' => 10000000]);
            $this->lead(['status' => 'qualified', 'expected_value_minor' => 30000000]);
            $this->lead(['status' => 'appointment', 'expected_value_minor' => 20000000]);
        });

        $this->actingAs($t['admin'])->putJson('/api/v1/pipeline/stage-probabilities', ['probabilities' => ['qualified' => 25]])->assertOk()
            ->assertJsonPath('data.configured.qualified', 25);

        $data = $this->actingAs($t['admin'])->getJson('/api/v1/pipeline/forecast')->assertOk()->json('data');
        $q = $this->stage($data, 'qualified');

        $this->assertSame(400000.0, (float) $q['stage_value']);
        $this->assertSame(25.0, (float) $q['probability']);
        $this->assertSame('workspace', $q['probability_source']);
        $this->assertSame(100000.0, (float) $q['weighted_value']);
        // Appointment holds value but has no chance: the weighted total is partial and says so.
        $this->assertNull($this->stage($data, 'appointment')['weighted_value']);
        $this->assertSame(100000.0, (float) $data['totals']['weighted_value']);
        $this->assertFalse($data['totals']['weighted_complete']);
        $this->assertSame(600000.0, (float) $data['totals']['pipeline_value']);

        // Putting it back to null returns the stage to "from history".
        $this->actingAs($t['admin'])->putJson('/api/v1/pipeline/stage-probabilities', ['probabilities' => ['qualified' => null]])->assertOk();
        $this->assertNull($this->stage($this->actingAs($t['admin'])->getJson('/api/v1/pipeline/forecast')->json('data'), 'qualified')['probability']);
    }

    public function test_the_default_chance_comes_from_history_only_when_there_is_enough_of_it(): void
    {
        $t = $this->provisionTenant('Forecast History Co');

        $this->asTenant($t['tenant'], function () {
            // 12 leads that reached contacted, 3 of which won: 25%. Only 2 ever reached replied, too few to say.
            foreach (range(1, 9) as $i) {
                $this->lead(['status' => 'contacted', 'first_contact_at' => now()]);
            }
            foreach (range(1, 3) as $i) {
                $this->lead(['status' => 'won', 'first_contact_at' => now(), 'deal_value_minor' => 100000]);
            }
            $this->lead(['status' => 'contacted', 'first_contact_at' => now(), 'expected_value_minor' => 1000000]);
        });

        $data = $this->actingAs($t['admin'])->getJson('/api/v1/pipeline/forecast')->assertOk()->json('data');
        $contacted = $this->stage($data, 'contacted');

        $this->assertSame('history', $contacted['probability_source']);
        $this->assertSame(round(3 / 13 * 100, 1), (float) $contacted['probability']);
        $this->assertNotNull($contacted['weighted_value']);
        // Negotiation was reached by only the 3 winners: below the minimum sample, so a dash.
        $this->assertNull($this->stage($data, 'negotiation')['probability']);
    }

    public function test_stalled_counts_equal_the_list_they_open_and_are_nudgeable(): void
    {
        $t = $this->provisionTenant('Forecast Stalled Co');

        $this->asTenant($t['tenant'], function () {
            $this->lead(['status' => 'contacted', 'stalled_days' => 9]);
            $this->lead(['status' => 'contacted', 'stalled_days' => 12]);
            $this->lead(['status' => 'contacted', 'stalled_days' => 1]);
            $this->lead(['status' => 'qualified', 'stalled_days' => 20]);
        });

        $data = $this->actingAs($t['admin'])->getJson('/api/v1/pipeline/forecast')->assertOk()->json('data');
        $contacted = $this->stage($data, 'contacted');

        $this->assertSame(2, $contacted['stalled']);
        $this->assertCount(2, $contacted['stalled_leads']);
        // Longest quiet first.
        $this->assertGreaterThanOrEqual($contacted['stalled_leads'][1]['idle_days'], $contacted['stalled_leads'][0]['idle_days']);
        $this->assertSame(3, $data['totals']['stalled']);

        foreach (['contacted', 'qualified'] as $status) {
            $list = $this->actingAs($t['admin'])->getJson("/api/v1/leads?status[]={$status}&stalled=1")->assertOk()->json('meta.total');
            $this->assertSame($this->stage($data, $status)['stalled'], $list);
        }

        $this->assertSame($contacted['count'], $this->actingAs($t['admin'])->getJson('/api/v1/leads?status[]=contacted')->json('meta.total'));
    }

    public function test_an_expected_value_is_set_chip_style_and_can_be_removed(): void
    {
        $t = $this->provisionTenant('Forecast Value Co');
        $lead = $this->asTenant($t['tenant'], fn () => $this->lead(['status' => 'qualified']));
        $won = $this->asTenant($t['tenant'], fn () => $this->lead(['status' => 'won']));

        $this->actingAs($t['admin'])->putJson("/api/v1/pipeline/leads/{$lead->uuid}/value", ['expected_value' => 75000])->assertOk()
            ->assertJsonPath('data.expected_value', 75000);
        $this->assertSame(7500000, (int) $this->asTenant($t['tenant'], fn () => $lead->fresh()->expected_value_minor));

        $this->actingAs($t['admin'])->putJson("/api/v1/pipeline/leads/{$lead->uuid}/value", ['expected_value' => -5])->assertUnprocessable();
        $this->actingAs($t['admin'])->putJson("/api/v1/pipeline/leads/{$won->uuid}/value", ['expected_value' => 1000])->assertUnprocessable();

        $this->actingAs($t['admin'])->putJson("/api/v1/pipeline/leads/{$lead->uuid}/value", ['expected_value' => null])->assertOk()
            ->assertJsonPath('data.expected_value', null);
        $this->assertNull($this->asTenant($t['tenant'], fn () => $lead->fresh()->expected_value_minor));
    }

    public function test_only_an_admin_changes_the_chances_and_a_rep_only_values_their_own_leads(): void
    {
        $t = $this->provisionTenant('Forecast Rights Co');
        $rep = $this->makeUser($t['tenant']);
        $mine = $this->asTenant($t['tenant'], fn () => $this->lead(['status' => 'contacted', 'assigned_to' => $rep->id]));
        $theirs = $this->asTenant($t['tenant'], fn () => $this->lead(['status' => 'contacted']));

        $this->actingAs($rep)->putJson('/api/v1/pipeline/stage-probabilities', ['probabilities' => ['new' => 50]])->assertForbidden();
        $this->actingAs($rep)->putJson("/api/v1/pipeline/leads/{$mine->uuid}/value", ['expected_value' => 1000])->assertOk();
        $this->actingAs($rep)->putJson("/api/v1/pipeline/leads/{$theirs->uuid}/value", ['expected_value' => 1000])->assertStatus(403);
        // The rep forecasts only the leads they may see.
        $this->assertSame(1, $this->actingAs($rep)->getJson('/api/v1/pipeline/forecast')->json('data.totals.count'));

        $this->actingAs($t['admin'])->putJson('/api/v1/pipeline/stage-probabilities', ['probabilities' => ['bogus' => 50]])->assertUnprocessable();
        $this->actingAs($t['admin'])->putJson('/api/v1/pipeline/stage-probabilities', ['probabilities' => ['new' => 120]])->assertUnprocessable();
    }

    public function test_one_workspace_cannot_see_or_change_the_forecast_of_another(): void
    {
        $a = $this->provisionTenant('Forecast Iso A');
        $b = $this->provisionTenant('Forecast Iso B');

        $leadB = $this->asTenant($b['tenant'], fn () => $this->lead(['status' => 'qualified', 'expected_value_minor' => 99900000, 'stalled_days' => 30]));
        $this->asTenant($a['tenant'], fn () => $this->lead(['status' => 'qualified', 'expected_value_minor' => 100000]));
        $this->actingAs($b['admin'])->putJson('/api/v1/pipeline/stage-probabilities', ['probabilities' => ['qualified' => 90]])->assertOk();

        $data = $this->actingAs($a['admin'])->getJson('/api/v1/pipeline/forecast')->assertOk()->json('data');

        $this->assertSame(1000.0, (float) $data['totals']['pipeline_value']);
        $this->assertSame(0, $data['totals']['stalled']);
        $this->assertSame(1, $data['totals']['count']);
        // B's 90% is B's own: A has no chance set.
        $this->assertNull($this->stage($data, 'qualified')['probability']);
        $this->assertStringNotContainsString($leadB->uuid, json_encode($data));

        // By its exact uuid, another workspace's lead is not found, and not valued.
        $this->actingAs($a['admin'])->putJson("/api/v1/pipeline/leads/{$leadB->uuid}/value", ['expected_value' => 1])->assertNotFound();
        $this->assertSame(99900000, (int) $this->asTenant($b['tenant'], fn () => $leadB->fresh()->expected_value_minor));

        $wl = $this->actingAs($a['admin'])->getJson('/api/v1/pipeline/win-loss')->assertOk()->json('data');
        $this->assertSame(0, $wl['closed']['won'] + $wl['closed']['lost']);
    }

    public function test_win_loss_rates_by_source_campaign_owner_and_reason_equal_their_lists(): void
    {
        $t = $this->provisionTenant('WinLoss Co');
        $rep = $this->makeUser($t['tenant']);
        $b = $this->provisionTenant('WinLoss Other');

        $this->asTenant($t['tenant'], function () use ($t, $rep) {
            $price = LostReason::where('key', 'price')->firstOrFail();

            foreach ([['meta', 'Spring', 1], ['meta', 'Spring', 1], ['meta', 'Spring', 0], ['snapchat', 'Summer', 0], ['snapchat', 'Summer', 0]] as [$platform, $campaign, $win]) {
                $this->lead(array_filter([
                    'status' => $win ? 'won' : 'lost',
                    'platform' => $platform,
                    'campaign_name' => $campaign,
                    'assigned_to' => $win ? $rep->id : $t['admin']->id,
                    'lost_reason_id' => $win ? null : $price->id,
                ], fn ($v) => $v !== null));
            }
            $this->lead(['status' => 'contacted', 'platform' => 'meta']);
            // A closed lead with no platform and no campaign is left out of those two views, not invented into one.
            $this->lead(['status' => 'lost']);
        });
        $this->asTenant($b['tenant'], fn () => $this->lead(['status' => 'won', 'platform' => 'meta', 'campaign_name' => 'Spring']));

        $data = $this->actingAs($t['admin'])->getJson('/api/v1/pipeline/win-loss')->assertOk()->json('data');

        $this->assertSame(2, $data['closed']['won']);
        $this->assertSame(4, $data['closed']['lost']);
        $this->assertSame(33.3, (float) $data['closed']['win_rate']);

        $meta = collect($data['source'])->firstWhere('key', 'meta');
        $this->assertSame([2, 1, 66.7], [$meta['won'], $meta['lost'], (float) $meta['win_rate']]);
        $snap = collect($data['source'])->firstWhere('key', 'snapchat');
        $this->assertSame(0.0, (float) $snap['win_rate']);
        $this->assertCount(2, $data['campaign']);

        $owner = collect($data['owner'])->firstWhere('key', $rep->uuid);
        $this->assertSame([2, 0, 100.0], [$owner['won'], $owner['lost'], (float) $owner['win_rate']]);
        $this->assertNotNull(collect($data['owner'])->firstWhere('key', $t['admin']->uuid));

        $price = collect($data['reason']['rows'])->firstWhere('key', 'price');
        $this->assertSame(3, $price['count']);
        $this->assertNotNull(collect($data['reason']['rows'])->firstWhere('key', 'unspecified'));

        // Every count equals the list it opens.
        $list = fn (string $q) => $this->actingAs($t['admin'])->getJson("/api/v1/leads?{$q}")->assertOk()->json('meta.total');
        $this->assertSame($meta['won'], $list('status[]=won&platform[]=meta'));
        $this->assertSame($meta['lost'], $list('status[]=lost&platform[]=meta'));
        $this->assertSame($owner['won'], $list('status[]=won&assigned_to[]='.$rep->uuid));
        $this->assertSame($price['count'], $list('status[]=lost&lost_reason[]=price'));
        $this->assertSame(collect($data['reason']['rows'])->firstWhere('key', 'unspecified')['count'], $list('status[]=lost&lost_reason[]=unspecified'));
        $this->assertSame(2, $list('status[]=won&campaign_name=Spring'));
    }
}
