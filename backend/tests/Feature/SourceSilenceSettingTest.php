<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Integration;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The owner sets, per pushed source, how many quiet hours make it silent; the board reads that number for that source
 * only, in that workspace only, and a source we pull has none.
 */
class SourceSilenceSettingTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->provisionTenant('Silence A');
        $this->b = $this->provisionTenant('Silence B');
    }

    private function source(array $t, string $provider, array $config = [], string $name = 'مصدر'): Integration
    {
        return $this->asTenant($t['tenant'], fn () => Integration::create([
            'provider' => $provider, 'name' => $name, 'status' => Integration::CONNECTED, 'is_active' => true,
            'credentials' => ['access_token' => 'tok', 'advertiser_id' => 'adv', 'ad_account_id' => 'acc'], 'config' => $config,
        ]));
    }

    private function board(array $t): array
    {
        return $this->actingAs($t['admin'])->getJson('/api/v1/integrations/sync-health')->assertOk()->json('data.sources');
    }

    private function row(array $t, string $provider): array
    {
        return collect($this->board($t))->firstWhere('provider', $provider);
    }

    private function set(array $t, Integration $i, ?int $hours)
    {
        return $this->actingAs($t['admin'])->patchJson("/api/v1/integrations/{$i->uuid}/silence", ['hours' => $hours]);
    }

    public function test_the_owner_sets_one_sources_number_and_the_board_reads_it_back(): void
    {
        $snap = $this->source($this->a, 'snapchat');
        $this->assertNull($this->row($this->a, 'snapchat')['silence']['owner']);

        $this->set($this->a, $snap, 6)->assertOk()->assertJsonPath('data.silence.hours', 6)->assertJsonPath('data.silence.owner', 6);
        $this->assertSame(['hours' => 6, 'owner' => 6], $this->row($this->a, 'snapchat')['silence']);

        $this->set($this->a, $snap, null)->assertOk()->assertJsonPath('data.silence.owner', null);
        $this->assertNull($this->row($this->a, 'snapchat')['silence']['owner']);
    }

    public function test_two_sources_of_one_kind_each_keep_their_own_number(): void
    {
        $quick = $this->source($this->a, 'generic_webhook', [], 'سريع');
        $slow = $this->source($this->a, 'generic_webhook', [], 'بطيء');
        $this->set($this->a, $quick, 6)->assertOk();
        $this->set($this->a, $slow, 72)->assertOk();

        $hours = collect($this->board($this->a))->whereIn('name', ['سريع', 'بطيء'])->pluck('silence.hours', 'name')->all();

        $this->assertSame(['سريع' => 6, 'بطيء' => 72], $hours);
    }

    public function test_saving_it_keeps_the_rest_of_the_source_config_including_the_refusal_tally(): void
    {
        $snap = $this->source($this->a, 'snapchat', ['inbound_outcomes' => ['refused' => ['count' => 4, 'last_at' => CarbonImmutable::now()->toIso8601String()]], 'rejected_signatures' => ['count' => 2, 'last_at' => null]]);

        $this->set($this->a, $snap, 12)->assertOk();

        $config = $snap->fresh()->config;
        $this->assertSame(12, $config['silent_after_hours']);
        $this->assertSame(4, $config['inbound_outcomes']['refused']['count']);
        $this->assertSame(2, $config['rejected_signatures']['count']);
    }

    public function test_the_number_is_bounded_and_a_pulled_source_has_none(): void
    {
        $snap = $this->source($this->a, 'snapchat');
        $this->set($this->a, $snap, 0)->assertStatus(422);
        $this->set($this->a, $snap, 24 * 46)->assertStatus(422);
        $this->actingAs($this->a['admin'])->patchJson("/api/v1/integrations/{$snap->uuid}/silence", [])->assertStatus(422);

        $meta = $this->source($this->a, 'meta');
        $this->set($this->a, $meta, 12)->assertStatus(422);
        $this->assertNull($this->row($this->a, 'meta')['silence']);
    }

    public function test_one_workspace_can_neither_set_nor_see_another_workspaces_number(): void
    {
        $theirs = $this->source($this->b, 'snapchat');
        $this->source($this->a, 'snapchat');

        $this->set($this->a, $theirs, 5)->assertNotFound();
        $this->assertNull($theirs->fresh()->config['silent_after_hours'] ?? null);

        $this->set($this->b, $theirs, 48)->assertOk();
        $this->assertNull($this->row($this->a, 'snapchat')['silence']['owner'], 'A reads its own source, never B’s number');
    }

    public function test_a_salesperson_cannot_change_it(): void
    {
        $snap = $this->source($this->a, 'snapchat');
        $sales = $this->makeUser($this->a['tenant'], Role::Sales);

        $this->actingAs($sales)->patchJson("/api/v1/integrations/{$snap->uuid}/silence", ['hours' => 6])->assertForbidden();
        $this->assertNull($snap->fresh()->config['silent_after_hours'] ?? null);
    }
}
