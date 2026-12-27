<?php

namespace Tests\Feature;

use App\Domain\Agents\ReplyDrafter;
use App\Models\Lead;
use App\Models\LeadMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** The reply draft can show the model counts and fixed words only: nothing a customer wrote or is called. */
class ReplyDraftPayloadTest extends TestCase
{
    use RefreshDatabase;

    private function world(): array
    {
        $t = $this->provisionTenant('Payload Co');
        $this->openPlatformAi($t['tenant']);
        $lead = $this->asTenant($t['tenant'], function () {
            $l = Lead::create(['full_name' => 'سالم العتيبي', 'email' => 'salem@example.com', 'phone_normalized' => '+966500000009', 'status' => 'new']);
            LeadMessage::create(['lead_id' => $l->id, 'channel' => 'whatsapp', 'direction' => 'inbound', 'status' => 'received', 'body' => 'رقمي 0501234567 وأريد فيلا بميزانية 2 مليون في حي النرجس']);
            LeadMessage::create(['lead_id' => $l->id, 'channel' => 'whatsapp', 'direction' => 'outbound', 'status' => 'sent', 'body' => 'أهلًا']);

            return $l;
        });

        return [$t, $lead];
    }

    public function test_the_current_behaviour_is_the_default_and_unchanged(): void
    {
        $this->assertSame('conversation', ReplyDrafter::payloadMode());
    }

    public function test_in_aggregate_mode_the_model_sees_counts_and_fixed_words_and_the_name_is_filled_here(): void
    {
        config(['platform.reply_draft_payload' => 'aggregate']);
        [$t, $lead] = $this->world();
        Http::fake(['*' => Http::response(['content' => [['type' => 'text', 'text' => 'أهلًا {{name}}، كيف أخدمك؟ {{agent}}']], 'stop_reason' => 'end_turn'])]);

        $r = $this->actingAs($t['admin'])->postJson("/api/v1/leads/{$lead->uuid}/reply-draft", ['channel' => 'whatsapp'])->assertOk();

        Http::assertSent(function ($request) {
            $sent = json_encode($request->data(), JSON_UNESCAPED_UNICODE);

            foreach (['سالم', 'العتيبي', 'salem', 'example.com', '0501234567', '500000009', 'فيلا', 'النرجس', 'مليون', 'ميزانية'] as $secret) {
                if (str_contains($sent, $secret)) {
                    return false;
                }
            }

            return str_contains($sent, 'customer_messages') && str_contains($sent, 'our_messages');
        });
        $this->assertStringContainsString('سالم', $r->json('data.draft'), 'the greeting is filled in inside Mohtam, after the model answered');
        $this->assertStringNotContainsString('{{', $r->json('data.draft'));
    }

    public function test_the_facts_are_whole_numbers_and_fixed_words_only(): void
    {
        [$t, $lead] = $this->world();

        $facts = $this->asTenant($t['tenant'], fn () => app(ReplyDrafter::class)->facts($lead, 'whatsapp'));

        $this->assertSame(['stage', 'channel', 'language', 'customer_messages', 'our_messages', 'hours_since_customer_message'], array_keys($facts));
        $this->assertSame(1, $facts['customer_messages']);
        $this->assertSame(1, $facts['our_messages']);
        foreach ($facts as $value) {
            $this->assertTrue($value === null || is_int($value) || preg_match('/^[a-z_]{1,24}$/', $value) === 1);
        }
    }

    public function test_another_workspaces_conversation_is_not_counted(): void
    {
        [$a, $lead] = $this->world();
        [, $other] = $this->world();

        $facts = $this->asTenant($a['tenant'], fn () => app(ReplyDrafter::class)->facts($lead, 'whatsapp'));

        $this->assertSame(1, $facts['customer_messages']);
        $this->assertNotSame($other->id, $lead->id);
    }
}
