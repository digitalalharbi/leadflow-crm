<?php

namespace Tests\Feature;

use App\Enums\LeadStatus;
use App\Enums\Role;
use App\Models\AutomationActionLog;
use App\Models\AutomationRule;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Whatever writes to a customer waits for a person who may approve it, and the server decides by the acting
 * person's role: every customer-reaching action type, every role, in two workspaces.
 */
class ApprovalGateEveryPathTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        $this->a = $this->provisionTenant('Gate A');
        $this->b = $this->provisionTenant('Gate B');
    }

    /** @return array<string, array{0:array<string,mixed>}> */
    public static function customerActions(): array
    {
        return [
            'send_whatsapp' => [['type' => 'send_whatsapp', 'purpose' => 'welcome']],
            'send_email' => [['type' => 'send_email', 'purpose' => 'welcome']],
            'ask_qualification' => [['type' => 'ask_qualification']],
            'request_appointment' => [['type' => 'request_appointment']],
            'start_nurture' => [['type' => 'start_nurture']],
            'share_report' => [['type' => 'share_report']],
            'share_file' => [['type' => 'share_file', 'send' => true, 'channel' => 'whatsapp']],
        ];
    }

    private function rule(array $t, array $action): AutomationRule
    {
        return $this->asTenant($t['tenant'], fn () => AutomationRule::create([
            'name' => 'قاعدة '.self::uniqueDigits(4), 'trigger' => 'lead_created', 'conditions' => [], 'actions' => [$action],
            'is_enabled' => false, 'priority' => 100,
        ]));
    }

    /** Ids of the enabled rules that can write to a customer, in every workspace. */
    private function sendingNow(): array
    {
        return AutomationRule::withoutGlobalScopes()->where('is_enabled', true)->get()
            ->filter(fn (AutomationRule $r) => $r->reachesCustomers())->pluck('id')->sort()->values()->all();
    }

    /** @dataProvider customerActions */
    public function test_switching_on_a_rule_that_reaches_customers_is_an_admins_alone_in_every_role(array $action): void
    {
        foreach (Role::cases() as $role) {
            if ($role === Role::SuperAdmin) {
                continue;
            }

            $rule = $this->rule($this->a, $action);
            $user = $this->makeUser($this->a['tenant'], $role);

            $response = $this->actingAs($user)->patchJson("/api/v1/automation/rules/{$rule->uuid}", ['is_enabled' => true, 'approved_preview' => true]);
            $fresh = AutomationRule::withoutGlobalScopes()->find($rule->id);

            if ($role === Role::Admin) {
                $response->assertOk();
                $this->assertTrue($fresh->is_enabled, $role->value);
                $this->assertTrue($fresh->isApproved(), 'the admin who switched it on is the one who approved it');
                $this->assertSame($user->id, (int) $fresh->approved_by);
            } else {
                $this->assertContains($response->status(), [403, 404], $role->value.' must not switch it on');
                $this->assertFalse($fresh->is_enabled, $role->value);
            }
        }
    }

    /** @dataProvider customerActions */
    public function test_a_rule_written_enabled_is_born_off_for_every_role_that_may_write_one(array $action): void
    {
        $baseline = $this->sendingNow();

        foreach (Role::cases() as $role) {
            if ($role === Role::SuperAdmin) {
                continue;
            }

            $response = $this->actingAs($this->makeUser($this->a['tenant'], $role))->postJson('/api/v1/automation/rules', [
                'name' => 'جديدة '.self::uniqueDigits(4), 'trigger' => 'lead_created', 'conditions' => [], 'actions' => [$action], 'is_enabled' => true,
            ]);

            if ($response->status() === 201) {
                $this->assertFalse((bool) $response->json('data.rule.is_enabled'), $role->value.' wrote a rule that is on');
            }
        }

        $this->assertSame($this->sendingNow(), $baseline, 'no role switched on a rule that writes to customers');
    }

    /** @dataProvider customerActions */
    public function test_another_workspaces_admin_can_neither_see_nor_approve_it(array $action): void
    {
        $rule = $this->rule($this->a, $action);

        $this->actingAs($this->b['admin'])->patchJson("/api/v1/automation/rules/{$rule->uuid}", ['is_enabled' => true, 'approved_preview' => true])->assertNotFound();
        $this->assertFalse(AutomationRule::withoutGlobalScopes()->find($rule->id)->is_enabled);
    }

    /** @dataProvider customerActions */
    public function test_a_message_waiting_in_history_is_sent_only_after_an_allowed_person_approves(array $action): void
    {
        $send = $action['type'] === 'send_email' ? 'email' : 'whatsapp';

        foreach (Role::cases() as $role) {
            if ($role === Role::SuperAdmin) {
                continue;
            }

            $lead = $this->asTenant($this->a['tenant'], fn () => Lead::create([
                'full_name' => 'عميل', 'phone' => '0551234567', 'phone_normalized' => '+9665'.self::uniqueDigits(8),
                'email' => self::uniqueDigits(6).'@customer.test', 'status' => LeadStatus::New,
            ]));
            $log = $this->asTenant($this->a['tenant'], fn () => AutomationActionLog::create([
                'lead_id' => $lead->id, 'rule_name' => 'قاعدة', 'trigger' => 'lead_created', 'action_type' => $action['type'], 'channel' => $send,
                'mode' => AutomationRule::MODE_RECOMMEND, 'result' => AutomationActionLog::NEEDS_HUMAN, 'action' => $action, 'happened_at' => now(),
            ]));

            // Admin and manager decisions are exercised by the communication tests; here the refusals.
            if (in_array($role, [Role::Admin, Role::Manager], true)) {
                continue;
            }

            $user = $this->makeUser($this->a['tenant'], $role);
            $response = $this->actingAs($user)->postJson("/api/v1/automation/history/{$log->uuid}/approve");

            $this->assertContains($response->status(), [403, 404], $role->value);
            $this->assertSame(AutomationActionLog::NEEDS_HUMAN, AutomationActionLog::withoutGlobalScopes()->find($log->id)->result, $role->value.' decided it');

            // Another workspace's admin never finds the row.
            $this->actingAs($this->b['admin'])->postJson("/api/v1/automation/history/{$log->uuid}/approve")->assertNotFound();
        }

        $this->assertSame(0, LeadMessage::withoutGlobalScopes()->where('tenant_id', $this->b['tenant']->id)->count());
    }

    public function test_the_one_press_pack_switches_a_customer_journey_on_only_for_an_admin(): void
    {
        $project = $this->asTenant($this->a['tenant'], fn () => Project::create(['name' => 'المرجان']));

        // The test helper switches template rules on; production installs them off, so put them back as installed.
        AutomationRule::withoutGlobalScopes()->whereNotNull('template_key')->update(['is_enabled' => false]);
        $baseline = $this->sendingNow();

        foreach ([Role::Manager, Role::SalesManager, Role::MarketingManager, Role::ProjectManager, Role::Finance, Role::Sales] as $role) {
            $this->actingAs($this->makeUser($this->a['tenant'], $role))->postJson("/api/v1/projects/{$project->uuid}/automation-pack/activate");

            $this->assertSame($baseline, $this->sendingNow(), $role->value.' switched on a rule that writes to customers without an admin');
        }

        $this->actingAs($this->a['admin'])->postJson("/api/v1/projects/{$project->uuid}/automation-pack/activate")->assertOk();

        $journey = AutomationRule::withoutGlobalScopes()->where('tenant_id', $this->a['tenant']->id)->where('template_key', 'lead_journey')->sole();
        $this->assertTrue($journey->is_enabled);
        $this->assertTrue($journey->isApproved(), 'the admin who pressed is the one who approved it');
        $this->assertSame($this->a['admin']->id, (int) $journey->approved_by);

        // The other workspace was never touched.
        $this->assertSame(0, AutomationRule::withoutGlobalScopes()->where('tenant_id', $this->b['tenant']->id)->where('is_enabled', true)->count());
    }
}
