<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Lead;
use App\Models\LeadActivity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The trail is filtered by what a row really holds, on the server: the action, the lead it was done to, and the
 * period. Another workspace's rows and leads never show, even when named by their exact identifier.
 */
class AuditServerFiltersTest extends TestCase
{
    use RefreshDatabase;

    private function log(array $t, string $action, string $when = 'now'): void
    {
        $this->asTenant($t['tenant'], function () use ($t, $action, $when) {
            $row = AuditLog::create(['user_id' => $t['admin']->id, 'action' => $action, 'changes' => ['name' => 'x']]);
            $row->forceFill(['created_at' => now()->modify($when)])->save();
        });
    }

    private function lead(array $t): Lead
    {
        return $this->asTenant($t['tenant'], function () use ($t) {
            $lead = (new Lead)->forceFill(['uuid' => (string) Str::uuid(), 'tenant_id' => $t['tenant']->id, 'full_name' => 'عميل', 'phone_normalized' => '+9665512'.self::uniqueDigits(5), 'status' => 'new']);
            Lead::withoutEvents(fn () => $lead->save());

            return $lead;
        });
    }

    private function actions(array $t, string $query): array
    {
        $this->app['auth']->forgetGuards();

        return collect($this->actingAs($t['admin'])->getJson('/api/v1/audit?'.$query)->assertOk()->json('data.entries'))->pluck('action')->all();
    }

    public function test_the_action_and_the_period_filter_on_the_server_and_another_workspace_never_shows(): void
    {
        $a = $this->provisionTenant('Audit A');
        $b = $this->provisionTenant('Audit B');
        $this->log($a, 'user.updated');
        $this->log($a, 'integration.updated');
        $this->log($a, 'user.updated', '-40 days');
        $this->log($b, 'user.updated');

        $this->assertSame(['user.updated'], $this->actions($a, 'action=user.updated&days=30'));
        $this->assertCount(2, $this->actions($a, 'action=user.updated&days=90'));
        $this->assertSame([], $this->actions($a, 'action=user.updated&from='.now()->addDay()->toDateString()));
        $this->assertSame(['user.updated'], $this->actions($a, 'action=user.updated&from='.now()->subDays(2)->toDateString().'&to='.now()->toDateString()));
        $this->assertSame([], $this->actions($a, 'action=lead.note'));
    }

    public function test_the_lead_filter_returns_that_leads_trail_and_a_foreign_lead_returns_nothing(): void
    {
        $a = $this->provisionTenant('Audit C');
        $b = $this->provisionTenant('Audit D');
        $mine = $this->lead($a);
        $theirs = $this->lead($b);
        $this->asTenant($a['tenant'], function () use ($a, $mine) {
            (new LeadActivity)->forceFill(['lead_id' => $mine->id, 'user_id' => $a['admin']->id, 'type' => 'assigned', 'tenant_id' => $a['tenant']->id])->save();
        });
        $this->asTenant($b['tenant'], function () use ($b, $theirs) {
            (new LeadActivity)->forceFill(['lead_id' => $theirs->id, 'user_id' => $b['admin']->id, 'type' => 'assigned', 'tenant_id' => $b['tenant']->id])->save();
        });

        $this->assertSame(['lead.assigned'], $this->actions($a, "lead={$mine->uuid}"));
        $this->assertSame([], $this->actions($a, "lead={$theirs->uuid}"));
    }
}
