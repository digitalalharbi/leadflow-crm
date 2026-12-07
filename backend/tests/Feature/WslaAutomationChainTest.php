<?php

namespace Tests\Feature;

use App\Domain\Automation\ActionExecutor;
use App\Jobs\PollWslaMessageStatus;
use App\Models\Integration;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\MessageTemplate;
use App\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * An automation rule's WhatsApp action, for a workspace that sends through WSLA.
 *
 * The journey already sends WhatsApp through "the workspace's provider"; this
 * proves that for a WSLA workspace that provider is WSLA — the right endpoint,
 * the right number format, the workspace's own token, and nothing sent to Meta's
 * own API — and that the rule's message is followed until it is known to have
 * arrived.
 */
class WslaAutomationChainTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'wsla-chain-token-0123456789ABCDEF';

    private array $t;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake([PollWslaMessageStatus::class]);
        Http::fake(['api.wsla.io/*' => fn () => Http::response(['messageId' => 'wamid.'.uniqid()])]);

        $this->t = $this->provisionTenant('Wsla Chain');

        $this->project = $this->asTenant($this->t['tenant'], function () {
            Integration::create([
                'provider' => 'whatsapp',
                'name' => 'WhatsApp Business',
                'status' => Integration::CONNECTED,
                'config' => ['provider' => 'wsla'],
                'credentials' => ['wsla_token' => self::TOKEN, 'wsla_webhook_secret' => str_repeat('a', 48)],
                'is_active' => true,
            ]);

            return Project::create(['name' => 'النرجس']);
        });
    }

    private function welcome(): MessageTemplate
    {
        return $this->asTenant($this->t['tenant'], fn () => MessageTemplate::create([
            'name' => 'ترحيب',
            'channel' => 'whatsapp',
            'purpose' => 'welcome',
            'body' => 'مرحبًا {{name}}',
            'is_active' => true,
            'meta_template_name' => 'welcome_ar',
            'meta_language' => 'ar',
            'meta_parameters' => ['name'],
        ]));
    }

    private function lead(): Lead
    {
        return $this->asTenant($this->t['tenant'], fn () => Lead::create([
            'full_name' => 'سلطان المطيري',
            'phone' => '0551234567',
            'phone_normalized' => '+966551234567',
            'status' => 'new',
            'project_id' => $this->project->id,
        ]));
    }

    private function fire(Lead $lead, array $action): array
    {
        return $this->asTenant($this->t['tenant'], fn () => app(ActionExecutor::class)->execute($lead, $action));
    }

    public function test_a_rules_whatsapp_goes_through_the_workspaces_wsla_number_and_is_followed(): void
    {
        $lead = $this->lead();
        $template = $this->welcome();

        $this->fire($lead, ['type' => 'send_whatsapp', 'template_uuid' => $template->uuid]);

        $calls = Http::recorded()->map(fn (array $pair) => $pair[0])
            ->filter(fn ($r) => str_ends_with($r->url(), '/api/oficial/send/template'))->values();

        $this->assertCount(1, $calls, 'WSLA was not asked to send the rule\'s message exactly once.');
        $this->assertSame('966551234567', $calls[0]->data()['number']);
        $this->assertSame('welcome_ar', $calls[0]->data()['templateName']);
        $this->assertSame('سلطان', $calls[0]->data()['components'][0]['parameters'][0]['text']);
        $this->assertSame('Bearer '.self::TOKEN, $calls[0]->header('Authorization')[0]);

        // Nothing from a WSLA workspace may reach Meta's own API.
        $this->assertEmpty(Http::recorded()->filter(fn ($p) => str_contains($p[0]->url(), 'graph.facebook.com')));

        $this->asTenant($this->t['tenant'], function () use ($lead) {
            $message = LeadMessage::where('lead_id', $lead->id)->where('channel', 'whatsapp')->firstOrFail();

            $this->assertSame('wsla', $message->provider);
            $this->assertNotNull($message->provider_message_id);
        });

        Queue::assertPushed(PollWslaMessageStatus::class);
    }

    public function test_another_workspaces_token_is_never_used(): void
    {
        $other = $this->provisionTenant('Wsla Other');
        $this->asTenant($other['tenant'], fn () => Integration::create([
            'provider' => 'whatsapp',
            'name' => 'WhatsApp Business',
            'status' => Integration::CONNECTED,
            'config' => ['provider' => 'wsla'],
            'credentials' => ['wsla_token' => 'other-workspace-token-ZZZZZZZZZZ', 'wsla_webhook_secret' => str_repeat('b', 48)],
            'is_active' => true,
        ]));

        $this->fire($this->lead(), ['type' => 'send_whatsapp', 'template_uuid' => $this->welcome()->uuid]);

        foreach (Http::recorded() as [$request]) {
            $this->assertSame('Bearer '.self::TOKEN, $request->header('Authorization')[0]);
        }
    }
}
