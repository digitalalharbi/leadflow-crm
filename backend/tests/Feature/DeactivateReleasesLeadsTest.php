<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Deactivating a rep can hand their open leads back to the unassigned pool, so nothing waits on someone who cannot act.
 * Without the flag nothing moves. Won and lost leads keep their owner. Another workspace's leads are never touched.
 */
class DeactivateReleasesLeadsTest extends TestCase
{
    use RefreshDatabase;

    private function lead(array $t, $owner, string $status): Lead
    {
        return $this->asTenant($t['tenant'], fn () => Lead::create([
            'full_name' => 'عميل', 'phone_normalized' => '+9665'.self::uniqueDigits(8), 'status' => $status,
            'assigned_to' => $owner->id, 'assigned_at' => now(),
        ]));
    }

    public function test_only_the_open_leads_of_that_rep_in_that_workspace_are_released_and_only_when_asked(): void
    {
        $a = $this->provisionTenant('Release A');
        $b = $this->provisionTenant('Release B');
        $repA = $this->makeUser($a['tenant'], Role::Sales);
        $repB = $this->makeUser($b['tenant'], Role::Sales);
        $open = $this->lead($a, $repA, 'new');
        $won = $this->lead($a, $repA, 'won');
        $other = $this->lead($b, $repB, 'new');

        // Without the flag nothing moves.
        $this->actingAs($a['admin'])->patchJson("/api/v1/users/{$repA->uuid}", ['is_active' => false])->assertOk();
        $this->assertSame($repA->id, $this->asTenant($a['tenant'], fn () => $open->fresh()->assigned_to));

        $this->actingAs($a['admin'])->patchJson("/api/v1/users/{$repA->uuid}", ['is_active' => true])->assertOk();
        $this->actingAs($a['admin'])->patchJson("/api/v1/users/{$repA->uuid}", ['is_active' => false, 'release_leads' => true])->assertOk();

        $this->assertNull($this->asTenant($a['tenant'], fn () => $open->fresh()->assigned_to));
        $this->assertNull($this->asTenant($a['tenant'], fn () => $open->fresh()->assigned_at));
        $this->assertSame($repA->id, $this->asTenant($a['tenant'], fn () => $won->fresh()->assigned_to));
        // Tenant isolation: the other workspace's lead keeps its owner.
        $this->assertSame($repB->id, $this->asTenant($b['tenant'], fn () => $other->fresh()->assigned_to));
        $this->assertSame(1, AuditLog::where('action', 'user.deactivated')->latest('id')->first()->changes['released_leads'] ?? null);
    }

    public function test_the_flag_alone_does_nothing_for_someone_who_stays_active(): void
    {
        $a = $this->provisionTenant('Release C');
        $rep = $this->makeUser($a['tenant'], Role::Sales);
        $lead = $this->lead($a, $rep, 'new');

        $this->actingAs($a['admin'])->patchJson("/api/v1/users/{$rep->uuid}", ['name' => 'اسم جديد', 'release_leads' => true])->assertOk();
        $this->assertSame($rep->id, $this->asTenant($a['tenant'], fn () => $lead->fresh()->assigned_to));
    }
}
