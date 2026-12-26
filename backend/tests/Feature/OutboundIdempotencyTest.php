<?php

namespace Tests\Feature;

use App\Domain\Automation\ActionExecutor;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\MessageTemplate;
use App\Services\Email\EmailSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The same intention to write to a customer, asked twice, is one message: an email from a rule step, and an email sent under a
 * caller's key. (WhatsApp is pinned in WslaOutboundTest, report email in ReportEmailDeliveryTest.) A person's own send and a plan step
 * carry no key on purpose: the person chose to send again.
 *
 * Tenant isolation: test_another_workspaces_message_with_the_same_key_text_is_not_ours reads the key across workspaces.
 */
class OutboundIdempotencyTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    private Lead $lead;

    private MessageTemplate $template;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeMailer(true);
        $this->t = $this->provisionTenant('Idempotent Co');
        $this->lead = $this->asTenant($this->t['tenant'], fn () => Lead::create(['full_name' => 'سلمان', 'phone_normalized' => '+966551234567', 'email' => 'salman@example.com']));
        $this->template = $this->asTenant($this->t['tenant'], fn () => MessageTemplate::create(['name' => 'ترحيب', 'subject' => 'أهلًا', 'body' => 'مرحبًا {{name}}', 'channel' => 'email', 'is_active' => true]));
    }

    public function test_an_email_sent_twice_under_one_key_is_one_message(): void
    {
        $count = $this->asTenant($this->t['tenant'], function () {
            $sender = app(EmailSender::class);
            $a = $sender->sendSaved($this->lead, $this->template, null, idempotencyKey: 'k:1');
            $b = $sender->sendSaved($this->lead, $this->template, null, idempotencyKey: 'k:1');
            $this->assertSame($a->id, $b->id);

            return LeadMessage::query()->where('idempotency_key', 'k:1')->count();
        });

        $this->assertSame(1, $count);
    }

    public function test_a_rules_email_step_run_twice_is_one_email(): void
    {
        $action = ['type' => 'send_email', 'template_uuid' => $this->template->uuid, 'idempotency_key' => 'rule:step:1'];

        $count = $this->asTenant($this->t['tenant'], function () use ($action) {
            $executor = app(ActionExecutor::class);
            $executor->execute($this->lead->fresh(), $action);
            $executor->execute($this->lead->fresh(), $action);

            return LeadMessage::query()->where('lead_id', $this->lead->id)->where('channel', 'email')->count();
        });

        $this->assertSame(1, $count);
    }

    public function test_another_workspaces_message_with_the_same_key_text_is_not_ours(): void
    {
        $rival = $this->provisionTenant('Rival Idempotent Co');
        $theirs = $this->asTenant($rival['tenant'], fn () => Lead::create(['full_name' => 'x', 'phone_normalized' => '+966551234000', 'email' => 'x@example.com']));
        $tpl = $this->asTenant($rival['tenant'], fn () => MessageTemplate::create(['name' => 't', 'subject' => 's', 'body' => 'b', 'channel' => 'email', 'is_active' => true]));
        $this->asTenant($rival['tenant'], fn () => app(EmailSender::class)->sendSaved($theirs, $tpl, null, idempotencyKey: 'k:shared'));

        $ours = $this->asTenant($this->t['tenant'], fn () => LeadMessage::query()->where('idempotency_key', 'k:shared')->count());

        $this->assertSame(0, $ours);
    }
}
