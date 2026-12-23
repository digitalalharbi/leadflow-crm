<?php

namespace Tests\Feature;

use App\Enums\IntegrationProvider;
use App\Enums\MessageChannel;
use App\Enums\MessageDirection;
use App\Enums\MessageStatus;
use App\Jobs\ExtractConversationFacts;
use App\Jobs\ImportSourceHistory;
use App\Jobs\MirrorLeadToSheet;
use App\Jobs\NotifyProposalApprovers;
use App\Jobs\PollWslaMessageStatus;
use App\Jobs\ProcessMetaLeadgen;
use App\Jobs\QueueHeartbeat;
use App\Jobs\RetryWhatsappMessage;
use App\Jobs\RunDataExport;
use App\Jobs\RunMessageCampaign;
use App\Jobs\SendEmailMessage;
use App\Jobs\SendQueuedEmail;
use App\Jobs\SendStaffWhatsappAlert;
use App\Jobs\SyncAdConnection;
use App\Jobs\SyncSheetSource;
use App\Models\ActionProposal;
use App\Models\AdConnection;
use App\Models\AuditLog;
use App\Models\DataExport;
use App\Models\EmailDelivery;
use App\Models\Integration;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\MessageCampaign;
use App\Models\MessageTemplate;
use App\Models\SheetSource;
use App\Models\StaffAlertLog;
use App\Support\JobFailures;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionClass;
use RuntimeException;
use Tests\TestCase;

/**
 * A job that fails for the last time must leave a trace where a person looks — on the row it was working for, and in the
 * company's own audit trail — and never the payload or a customer's details. Tenant isolation: one company's failure writes
 * only to that company's trail, and another company reads nothing of it.
 */
class JobFailedHandlersTest extends TestCase
{
    use RefreshDatabase;

    /** The detail a customer would be: a message that, if it leaked, would be a number and an address. */
    private const SECRET_MESSAGE = 'could not reach sara@customer.test on +966512345678';

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();

        $this->a = $this->provisionTenant('Failing Co');
        $this->b = $this->provisionTenant('Bystander Co');
    }

    private function boom(): RuntimeException
    {
        return new RuntimeException(self::SECRET_MESSAGE);
    }

    private function trail(array $tenant): array
    {
        return $this->asTenant($tenant['tenant'], fn () => AuditLog::where('action', JobFailures::ACTION)->get()->all());
    }

    private function lead(): Lead
    {
        return $this->asTenant($this->a['tenant'], fn () => Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+966500123456', 'email' => 'c@example.test']));
    }

    private function message(MessageStatus $status = MessageStatus::Pending, string $channel = 'whatsapp'): LeadMessage
    {
        $lead = $this->lead();

        return $this->asTenant($this->a['tenant'], fn () => LeadMessage::create([
            'lead_id' => $lead->id, 'direction' => MessageDirection::Outbound, 'channel' => $channel === 'email' ? MessageChannel::Email : MessageChannel::Whatsapp,
            'provider' => 'wsla', 'provider_message_id' => 'wamid.1', 'message_type' => 'text', 'body' => 'مرحبا', 'status' => $status,
        ]));
    }

    private function assertNothingLeaked(): void
    {
        $dump = json_encode($this->trail($this->a)).json_encode($this->trail($this->b));

        foreach (['sara@customer.test', '512345678', 'customer.test'] as $leak) {
            $this->assertStringNotContainsString($leak, $dump);
        }
    }

    // ------------------------------------------------------------ structure

    public function test_every_queued_job_has_a_failed_handler_or_a_stated_reason_not_to(): void
    {
        $exempt = [QueueHeartbeat::class => 'a missed pulse is itself the signal: the board shows the worker age'];
        $missing = [];

        foreach (glob(app_path('Jobs/*.php')) as $file) {
            $class = 'App\\Jobs\\'.basename($file, '.php');
            $reflection = new ReflectionClass($class);

            if ($reflection->implementsInterface(ShouldQueue::class) && ! $reflection->hasMethod('failed') && ! isset($exempt[$class])) {
                $missing[] = $class;
            }
        }

        $this->assertSame([], $missing, 'These jobs fail without leaving anything on the row they work for.');
    }

    // ------------------------------------------------------------ the helper

    public function test_the_reason_keeps_the_kind_of_failure_and_drops_a_persons_details(): void
    {
        $reason = JobFailures::reason($this->boom());

        $this->assertStringStartsWith('RuntimeException:', $reason);
        $this->assertStringNotContainsString('sara@customer.test', $reason);
        $this->assertStringNotContainsString('512345678', $reason);
        $this->assertSame('unknown', JobFailures::reason(null));
    }

    // ------------------------------------------------------- customer-visible

    public function test_a_whatsapp_retry_that_crashed_is_failed_not_left_pending(): void
    {
        $message = $this->message();

        (new RetryWhatsappMessage($message->id))->failed($this->boom());

        $fresh = LeadMessage::withoutGlobalScopes()->find($message->id);
        $this->assertSame(MessageStatus::Failed, $fresh->status);
        $this->assertSame('job_failed', $fresh->failure_code);
        $this->assertCount(1, $this->trail($this->a));
        $this->assertSame([], $this->trail($this->b));
        $this->assertNothingLeaked();
    }

    public function test_an_email_that_crashed_after_being_claimed_is_failed_with_a_reason(): void
    {
        $message = $this->message(channel: 'email');

        (new SendEmailMessage($message->id))->failed($this->boom());

        $this->assertSame(MessageStatus::Failed, LeadMessage::withoutGlobalScopes()->find($message->id)->status);
        $this->assertNothingLeaked();
    }

    public function test_a_delivered_message_is_not_marked_failed_when_only_its_status_check_died(): void
    {
        $message = $this->message(MessageStatus::Sent);

        (new PollWslaMessageStatus($message->id))->failed($this->boom());

        $this->assertSame(MessageStatus::Sent, LeadMessage::withoutGlobalScopes()->find($message->id)->status);
        $this->assertCount(1, $this->trail($this->a));
    }

    public function test_an_export_whose_worker_died_is_failed_so_the_screen_stops_waiting(): void
    {
        $export = $this->asTenant($this->a['tenant'], fn () => DataExport::create(['user_id' => $this->a['admin']->id, 'kind' => 'leads', 'format' => 'csv', 'filters' => [], 'status' => DataExport::RUNNING]));

        (new RunDataExport($export->id, $this->a['tenant']->id))->failed($this->boom());

        $fresh = DataExport::withoutGlobalScopes()->find($export->id);
        $this->assertSame(DataExport::FAILED, $fresh->status);
        $this->assertNotNull($fresh->finished_at);
        $this->assertStringNotContainsString('customer.test', (string) $fresh->error);
    }

    public function test_a_campaign_whose_run_died_stops_saying_it_is_sending(): void
    {
        $template = $this->asTenant($this->a['tenant'], fn () => MessageTemplate::query()->first());
        $campaign = $this->asTenant($this->a['tenant'], fn () => MessageCampaign::create([
            'name' => 'حملة', 'message_template_id' => $template->id, 'filters' => [], 'status' => 'sending', 'audience_count' => 3, 'created_by' => $this->a['admin']->id,
        ]));

        (new RunMessageCampaign($campaign->id, $this->a['tenant']->id))->failed($this->boom());

        $this->assertSame('failed', MessageCampaign::withoutGlobalScopes()->find($campaign->id)->status);
        $this->assertSame([], $this->trail($this->b));
    }

    public function test_a_staff_alert_that_crashed_is_marked_failed(): void
    {
        $log = $this->asTenant($this->a['tenant'], fn () => StaffAlertLog::create(['user_id' => $this->a['admin']->id, 'category' => 'lead', 'dedup_key' => 'k', 'title' => 't', 'status' => StaffAlertLog::QUEUED]));

        (new SendStaffWhatsappAlert($log->id, 'body'))->failed($this->boom());

        $fresh = StaffAlertLog::withoutGlobalScopes()->find($log->id);
        $this->assertSame(StaffAlertLog::FAILED, $fresh->status);
        $this->assertStringNotContainsString('customer.test', (string) $fresh->error);
    }

    public function test_a_stalled_email_keeps_its_status_for_the_sweep_but_gains_the_reason(): void
    {
        $delivery = $this->asTenant($this->a['tenant'], fn () => EmailDelivery::create([
            'kind' => 'test', 'to_email' => 'x@customer.test', 'subject' => 's', 'html' => 'h', 'provider' => 'smtp',
            'status' => EmailDelivery::SENDING, 'attempts' => 0, 'max_attempts' => 3,
        ]));

        (new SendQueuedEmail($delivery->id))->failed($this->boom());

        $fresh = EmailDelivery::withoutGlobalScopes()->find($delivery->id);
        $this->assertSame(EmailDelivery::SENDING, $fresh->status);
        $this->assertStringStartsWith('RuntimeException', (string) $fresh->last_error);
        $this->assertStringNotContainsString('customer.test', (string) $fresh->last_error);
    }

    // ------------------------------------------------------------ connections

    public function test_a_lost_meta_lead_is_recorded_on_the_connection_with_its_id_at_meta_and_never_its_content(): void
    {
        $integration = $this->asTenant($this->a['tenant'], fn () => Integration::create([
            'provider' => IntegrationProvider::Meta, 'name' => 'Meta', 'is_active' => true, 'status' => Integration::CONNECTED, 'config' => ['page_ids' => ['1234567890']],
        ]));

        (new ProcessMetaLeadgen('1234567890', '987654321'))->failed($this->boom());

        $this->assertNotNull(Integration::withoutGlobalScopes()->find($integration->id)->last_error);
        $row = $this->trail($this->a)[0];
        $this->assertSame('987654321', $row->changes['leadgen_id']);
        $this->assertSame([], $this->trail($this->b));
        $this->assertNothingLeaked();
    }

    public function test_a_meta_failure_that_cannot_be_traced_to_one_company_is_only_logged(): void
    {
        (new ProcessMetaLeadgen('5555555555', '1'))->failed($this->boom());

        $this->assertSame([], $this->trail($this->a));
        $this->assertSame([], $this->trail($this->b));
    }

    public function test_sheet_sync_and_mirror_and_history_and_ad_sync_each_say_so_on_their_own_row(): void
    {
        $sheets = $this->asTenant($this->a['tenant'], fn () => Integration::create(['provider' => IntegrationProvider::GoogleSheets, 'name' => 'Sheets', 'is_active' => true]));
        $source = $this->asTenant($this->a['tenant'], fn () => SheetSource::create(['integration_id' => $sheets->id, 'spreadsheet_id' => 'x', 'sheet_name' => 'Leads', 'is_active' => true]));
        $ads = $this->asTenant($this->a['tenant'], fn () => AdConnection::create(['platform' => 'meta', 'credentials' => ['access_token' => 'tok']]));

        (new SyncSheetSource($source->id))->failed($this->boom());
        (new SyncAdConnection($this->a['tenant']->id, 'meta'))->failed($this->boom());
        (new ImportSourceHistory($this->a['tenant']->id, $sheets->id))->failed($this->boom());
        (new MirrorLeadToSheet($this->lead()->id, $this->a['tenant']->id, 'sheet-id'))->failed($this->boom());

        $this->assertNotNull(SheetSource::withoutGlobalScopes()->find($source->id)->last_error);
        $this->assertNotNull(AdConnection::withoutGlobalScopes()->find($ads->id)->last_error);
        $this->assertNotNull(Integration::withoutGlobalScopes()->find($sheets->id)->last_error);
        $this->assertCount(4, $this->trail($this->a));
        $this->assertSame([], $this->trail($this->b));
        $this->assertNothingLeaked();
    }

    public function test_a_proposal_whose_approvers_were_never_told_is_in_the_trail(): void
    {
        $proposal = $this->asTenant($this->a['tenant'], function () {
            $p = new ActionProposal(['platform' => 'meta', 'action' => 'pause', 'payload' => [], 'reason' => 'r', 'proposed_by' => 'agent', 'idempotency_key' => 'k-'.uniqid(), 'approval' => ActionProposal::MANUAL]);
            $p->fill(['status' => ActionProposal::PENDING])->save();

            return $p;
        });

        (new NotifyProposalApprovers($proposal->id))->failed($this->boom());

        $this->assertCount(1, $this->trail($this->a));
        $this->assertSame([], $this->trail($this->b));
    }

    public function test_a_failure_that_only_costs_a_reading_is_logged_and_nothing_is_written_to_a_company(): void
    {
        (new ExtractConversationFacts($this->lead()->id))->failed($this->boom());

        $this->assertSame([], $this->trail($this->a));
    }

    public function test_recording_never_throws_even_when_the_row_is_gone(): void
    {
        (new RetryWhatsappMessage(999999))->failed($this->boom());
        (new SendQueuedEmail(999999))->failed(null);

        $this->addToAssertionCount(1);
    }
}
