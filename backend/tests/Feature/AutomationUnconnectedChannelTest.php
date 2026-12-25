<?php

namespace Tests\Feature;

use App\Domain\Automation\ActionExecutor;
use App\Jobs\RunScheduledAction;
use App\Models\AutomationActionLog;
use App\Models\Integration;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\MessageTemplate;
use App\Models\ScheduledAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * A step for a channel the workspace never connected is not a failure to retry: nothing is queued or sent (no fake
 * provider here, nothing real either), the step is skipped with its reason, and a lead automation has not reached goes
 * to a person once.
 *
 * Tenant isolation: `test_another_workspaces_connection_does_not_count` — workspace B being connected does not let
 * workspace A's rule send.
 */
class AutomationUnconnectedChannelTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake([RunScheduledAction::class]);
        $this->a = $this->provisionTenant('Unconnected A');
        $this->b = $this->provisionTenant('Unconnected B');
        // A real workspace is not the sandbox: only there is "not connected" a fact about the workspace.
        $this->app['env'] = 'production';
    }

    private function lead(array $t): Lead
    {
        return $this->asTenant($t['tenant'], function () use ($t) {
            MessageTemplate::create(['name' => 'ترحيب', 'body' => 'مرحبًا {{name}}', 'channel' => 'whatsapp', 'purpose' => 'reminder', 'is_active' => true]);

            return Lead::create(['full_name' => 'سعد', 'phone' => '0551234567', 'phone_normalized' => '+9665512'.self::uniqueDigits(5), 'status' => 'new', 'assigned_to' => $t['admin']->id]);
        });
    }

    public function test_an_unconnected_whatsapp_is_skipped_with_its_reason_and_the_lead_goes_to_a_person(): void
    {
        $lead = $this->lead($this->a);

        $result = $this->asTenant($this->a['tenant'], fn () => app(ActionExecutor::class)->execute($lead->fresh(), ['type' => 'send_whatsapp', 'purpose' => 'reminder']));

        $this->assertTrue($result['ok']);
        $this->assertSame(AutomationActionLog::NEEDS_HUMAN, $result['result']);
        $this->assertStringContainsString('غير مربوط', $result['description']);
        $this->assertSame(0, LeadMessage::withoutGlobalScopes()->count());
        $this->assertSame(0, ScheduledAction::withoutGlobalScopes()->count());
        $this->assertSame(Lead::AUTOMATION_HANDED_OFF, $lead->fresh()->automation_state);
    }

    public function test_a_lead_already_with_a_person_is_only_skipped_never_handed_again(): void
    {
        $lead = $this->lead($this->a);
        $lead->forceFill(['automation_state' => Lead::AUTOMATION_HANDED_OFF])->saveQuietly();

        $result = $this->asTenant($this->a['tenant'], fn () => app(ActionExecutor::class)->execute($lead->fresh(), ['type' => 'ask_qualification']));

        $this->assertSame(AutomationActionLog::SKIPPED, $result['result']);
    }

    public function test_another_workspaces_connection_does_not_count(): void
    {
        $this->asTenant($this->b['tenant'], fn () => Integration::create([
            'provider' => 'whatsapp', 'name' => 'WhatsApp Business', 'status' => Integration::CONNECTED,
            'config' => ['phone_number_id' => '1555000777'], 'credentials' => ['verify_token' => 'v', 'app_secret' => 's'], 'is_active' => true,
        ]));
        $lead = $this->lead($this->a);

        $result = $this->asTenant($this->a['tenant'], fn () => app(ActionExecutor::class)->execute($lead->fresh(), ['type' => 'send_whatsapp', 'purpose' => 'reminder']));

        $this->assertSame(AutomationActionLog::NEEDS_HUMAN, $result['result']);
        $this->assertSame(0, LeadMessage::withoutGlobalScopes()->count());
    }
}
