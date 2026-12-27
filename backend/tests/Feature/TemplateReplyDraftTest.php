<?php

namespace Tests\Feature;

use App\Enums\IntegrationProvider;
use App\Enums\MessageDirection;
use App\Enums\Role;
use App\Models\AutomationActionLog;
use App\Models\Integration;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\MessageTemplate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** A reply drafted from saved messages waits for a person; nothing reaches the customer until it is approved. */
class TemplateReplyDraftTest extends TestCase
{
    use RefreshDatabase;

    /** A new workspace starts with default saved messages; the tests decide which exist. */
    private function bare(array $t): void
    {
        $this->asTenant($t['tenant'], fn () => MessageTemplate::query()->delete());
    }

    private function template(array $t, string $channel, string $purpose, string $body, array $extra = []): MessageTemplate
    {
        return $this->asTenant($t['tenant'], fn () => MessageTemplate::create($extra + [
            'name' => 'قالب '.$purpose.$channel, 'channel' => $channel, 'purpose' => $purpose, 'body' => $body, 'subject' => $channel === 'email' ? 'موضوع' : null, 'is_active' => true,
        ]));
    }

    private function lead(array $t, array $attrs = []): Lead
    {
        $optOuts = array_intersect_key($attrs, array_flip(['whatsapp_opt_out_at', 'email_opt_out_at']));

        return $this->asTenant($t['tenant'], function () use ($attrs, $optOuts) {
            $lead = Lead::create(array_diff_key($attrs, $optOuts) + ['full_name' => 'سعود الحربي', 'email' => 'saud'.self::uniqueDigits(4).'@example.com', 'phone_normalized' => '+9665'.self::uniqueDigits(8), 'status' => 'new']);

            if ($optOuts) {
                $lead->forceFill($optOuts)->save();
            }

            return $lead;
        });
    }

    private function draft(array $t, $user, Lead $lead)
    {
        return $this->actingAs($user)->postJson("/api/v1/leads/{$lead->uuid}/template-reply");
    }

    public function test_a_draft_is_one_row_waiting_and_nothing_is_sent_until_a_person_approves_it(): void
    {
        Http::fake(['graph.facebook.com/*' => fn () => Http::response(['messages' => [['id' => 'wamid.'.uniqid()]]], 200)]);
        $a = $this->provisionTenant('Draft A');
        $this->bare($a);
        $this->asTenant($a['tenant'], fn () => Integration::create([
            'provider' => IntegrationProvider::Whatsapp, 'name' => 'WhatsApp', 'status' => Integration::CONNECTED,
            'config' => ['phone_number_id' => '155500'.random_int(1000, 9999)],
            'credentials' => ['access_token' => 'fake', 'verify_token' => 'v', 'app_secret' => 's'], 'is_active' => true,
        ]));
        $this->template($a, 'whatsapp', 'welcome', 'أهلًا {{name}}');
        $lead = $this->lead($a);
        // The customer wrote first, so free text is allowed inside the window.
        $this->asTenant($a['tenant'], fn () => LeadMessage::create(['lead_id' => $lead->id, 'direction' => 'inbound', 'channel' => 'whatsapp', 'body' => 'مرحبا', 'status' => 'received']));

        $r = $this->draft($a, $a['admin'], $lead)->assertOk()->json('data');

        $this->assertSame('drafted', $r['status']);
        $this->assertSame('whatsapp', $r['channel']);
        $this->assertTrue($r['waiting_for_approval']);
        $this->assertStringContainsString('سعود', $r['preview']);
        $this->assertSame(0, LeadMessage::withoutGlobalScopes()->where('direction', 'outbound')->count(), 'nothing sent by drafting');
        Http::assertNothingSent();

        $again = $this->draft($a, $a['admin'], $lead)->assertOk()->json('data');
        $this->assertSame($r['id'], $again['id'], 'asking twice is one draft');
        $this->assertSame(1, AutomationActionLog::withoutGlobalScopes()->where('result', 'needs_human')->count());

        $approved = $this->actingAs($a['admin'])->postJson("/api/v1/automation/history/{$r['id']}/approve")->assertOk();
        $sent = LeadMessage::withoutGlobalScopes()->where('lead_id', $lead->id)->where('direction', 'outbound')->get();
        $this->assertCount(1, $sent, 'sent once, after approval');
        $this->assertStringNotContainsString('{{', (string) $sent->first()->body);
    }

    public function test_a_placeholder_nothing_can_fill_never_reaches_the_text(): void
    {
        $a = $this->provisionTenant('Draft A');
        $this->bare($a);
        $this->template($a, 'whatsapp', 'welcome', 'أهلًا {{name}} بخصوص {{project}} و{{unit_number}}');

        $r = $this->draft($a, $a['admin'], $this->lead($a))->assertOk()->json('data');

        $this->assertSame('drafted', $r['status']);
        $this->assertStringNotContainsString('{{', $r['preview']);
        $this->assertContains('project', $r['dropped']);
    }

    public function test_a_customer_who_opted_out_gets_no_draft_on_that_channel(): void
    {
        $a = $this->provisionTenant('Draft A');
        $this->bare($a);
        $this->template($a, 'whatsapp', 'welcome', 'واتساب');
        $this->template($a, 'email', 'welcome', 'بريد');

        $both = $this->lead($a, ['whatsapp_opt_out_at' => now(), 'email_opt_out_at' => now()]);
        $none = $this->draft($a, $a['admin'], $both)->assertOk()->json('data');
        $this->assertSame('none', $none['status']);
        $this->assertSame('unreachable', $none['reason']);

        $mailOnly = $this->lead($a, ['whatsapp_opt_out_at' => now()]);
        $this->assertSame('email', $this->draft($a, $a['admin'], $mailOnly)->json('data.channel'));
        $this->assertSame(0, AutomationActionLog::withoutGlobalScopes()->whereHas('lead', fn ($q) => $q->where('id', $both->id))->count());
    }

    public function test_the_channel_is_the_one_the_customer_last_wrote_on(): void
    {
        $a = $this->provisionTenant('Draft A');
        $this->bare($a);
        $this->template($a, 'whatsapp', 'welcome', 'واتساب');
        $this->template($a, 'email', 'welcome', 'بريد');
        $lead = $this->lead($a);

        $this->assertSame('whatsapp', $this->draft($a, $a['admin'], $lead)->json('data.channel'));

        $this->asTenant($a['tenant'], fn () => LeadMessage::create(['lead_id' => $lead->id, 'direction' => MessageDirection::Inbound, 'channel' => 'email', 'provider' => 'mock', 'body' => 'مرحبا', 'status' => 'received']));
        $this->assertSame('email', $this->draft($a, $a['admin'], $lead)->json('data.channel'));
    }

    public function test_no_saved_message_means_no_draft_not_an_invented_one(): void
    {
        $a = $this->provisionTenant('Draft A');
        $this->bare($a);

        $r = $this->draft($a, $a['admin'], $this->lead($a))->assertOk()->json('data');

        $this->assertSame('none', $r['status']);
        $this->assertSame('no_template', $r['reason']);
        $this->assertNull($r['preview']);
        $this->assertSame(0, AutomationActionLog::withoutGlobalScopes()->count());
    }

    public function test_a_rep_drafts_only_for_a_customer_they_own(): void
    {
        $a = $this->provisionTenant('Draft A');
        $this->bare($a);
        $this->template($a, 'whatsapp', 'welcome', 'أهلًا {{name}}');
        $rep = $this->asTenant($a['tenant'], fn () => $this->makeUser($a['tenant'], Role::Sales));
        $other = $this->asTenant($a['tenant'], fn () => $this->makeUser($a['tenant'], Role::Sales));
        $mine = $this->lead($a, ['assigned_to' => $rep->id]);
        $theirs = $this->lead($a, ['assigned_to' => $other->id]);

        $this->draft($a, $rep, $mine)->assertOk();
        $this->assertContains($this->draft($a, $rep, $theirs)->getStatusCode(), [403, 404]);
        $this->assertSame(1, AutomationActionLog::withoutGlobalScopes()->count(), "only the rep's own customer has a draft");
    }

    public function test_another_workspaces_messages_and_customers_are_not_there(): void
    {
        $a = $this->provisionTenant('Draft A');
        $this->bare($a);
        $b = $this->provisionTenant('Draft B');
        $this->bare($b);
        $this->template($b, 'whatsapp', 'welcome', 'نص مساحة ب السري');
        $bLead = $this->lead($b);

        $r = $this->draft($a, $a['admin'], $this->lead($a))->assertOk()->json('data');
        $this->assertSame('none', $r['status'], "B's saved message is not A's");
        $this->assertSame(404, $this->draft($a, $a['admin'], $bLead)->getStatusCode());
        $this->assertSame(0, AutomationActionLog::withoutGlobalScopes()->count());
    }
}
