<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Before a bulk action runs, the person is told how many leads would change and why the rest would not — and nothing is written. */
class LeadBulkPreviewTest extends TestCase
{
    use RefreshDatabase;

    private function lead(array $t, array $attributes = []): Lead
    {
        return $this->asTenant($t['tenant'], fn () => Lead::create(array_merge([
            'full_name' => 'عميل '.random_int(100, 999),
            'phone_normalized' => '+9665'.random_int(10000000, 99999999),
            'status' => 'new',
        ], $attributes)));
    }

    public function test_a_dry_run_counts_what_would_change_and_changes_nothing(): void
    {
        $t = $this->provisionTenant('Preview A');
        $new = $this->lead($t);
        $already = $this->lead($t, ['status' => 'contacted']);

        $res = $this->actingAs($t['admin'])->postJson('/api/v1/leads/bulk', [
            'action' => 'status', 'status' => 'contacted', 'ids' => [$new->uuid, $already->uuid], 'dry_run' => true,
        ])->assertOk();

        $this->assertSame(2, $res->json('data.requested'));
        $this->assertSame(1, $res->json('data.would_change'));
        $this->assertSame(1, $res->json('data.would_skip.unchanged'));
        $this->assertSame('new', $this->asTenant($t['tenant'], fn () => $new->fresh()->status->value));
    }

    public function test_another_workspace_leads_are_counted_as_not_found_never_as_changeable(): void
    {
        $a = $this->provisionTenant('Preview A');
        $b = $this->provisionTenant('Preview B');
        $mine = $this->lead($a);
        $theirs = $this->lead($b);

        $res = $this->actingAs($a['admin'])->postJson('/api/v1/leads/bulk', [
            'action' => 'status', 'status' => 'contacted', 'ids' => [$mine->uuid, $theirs->uuid], 'dry_run' => true,
        ])->assertOk();

        $this->assertSame(1, $res->json('data.would_change'));
        $this->assertSame(1, $res->json('data.would_skip.not_found'));
    }

    public function test_a_rep_is_told_that_leads_they_may_not_touch_would_be_refused(): void
    {
        $t = $this->provisionTenant('Preview A');
        $rep = $this->makeUser($t['tenant'], Role::Sales);
        $theirs = $this->lead($t, ['assigned_to' => $t['admin']->id]);

        $res = $this->actingAs($rep)->postJson('/api/v1/leads/bulk', [
            'action' => 'temperature', 'temperature' => 'hot', 'ids' => [$theirs->uuid], 'dry_run' => true,
        ])->assertOk();

        $this->assertSame(0, $res->json('data.would_change'));
    }

    public function test_deleting_can_be_previewed_without_the_confirmation(): void
    {
        $t = $this->provisionTenant('Preview A');
        $lead = $this->lead($t);

        $this->actingAs($t['admin'])->postJson('/api/v1/leads/bulk', ['action' => 'delete', 'ids' => [$lead->uuid], 'dry_run' => true])
            ->assertOk()->assertJsonPath('data.would_change', 1);

        $this->assertNotNull($this->asTenant($t['tenant'], fn () => Lead::find($lead->id)));
    }
}
