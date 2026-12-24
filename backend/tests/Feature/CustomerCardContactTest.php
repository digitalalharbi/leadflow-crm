<?php

namespace Tests\Feature;

use App\Domain\Leads\ContactAttempts;
use App\Enums\ActivityType;
use App\Models\Lead;
use App\Services\Leads\ActivityLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The customer card's contact block (lane F): a person's attempts and the system's messages are counted apart,
 * consent is read from the lead, and another workspace cannot open the card.
 */
class CustomerCardContactTest extends TestCase
{
    use RefreshDatabase;

    private function lead(array $t, array $extra = []): Lead
    {
        return $this->asTenant($t['tenant'], fn () => Lead::create($extra + [
            'full_name' => 'عميل البطاقة', 'phone_normalized' => '+9665005'.self::uniqueDigits(5),
            'status' => 'new', 'assigned_to' => $t['admin']->id,
        ])->fresh());
    }

    public function test_automatic_messages_are_counted_apart_from_a_persons_attempts(): void
    {
        $a = $this->provisionTenant('Card A');
        $this->withoutJourney($a['tenant']);
        $lead = $this->lead($a);

        $this->asTenant($a['tenant'], function () use ($lead, $a) {
            $log = app(ActivityLogger::class);
            $log->log($lead, ActivityType::WhatsappSent, null, 'auto', ['automated' => true]);
            $log->log($lead, ActivityType::WhatsappSent, null, 'auto 2', ['automated' => true]);
            $log->log($lead, ActivityType::NoAnswer, $a['admin'], 'no answer');
        });

        $summary = $this->asTenant($a['tenant'], fn () => ContactAttempts::summary($lead->fresh()));

        $this->assertSame(1, $summary['human_attempts']);
        $this->assertSame(2, $summary['automatic_messages']);
        $this->assertSame('no_answer', $summary['last_attempt']['outcome']);
        $this->assertNull($summary['first_reached_at']);
        $this->assertTrue($summary['consent']['whatsapp']);
    }

    public function test_the_detail_payload_carries_the_block_and_another_workspace_cannot_open_it(): void
    {
        $a = $this->provisionTenant('Card A2');
        $b = $this->provisionTenant('Card B2');
        $this->withoutJourney($a['tenant']);
        $lead = $this->lead($a, ['whatsapp_opt_out_at' => now()]);

        $this->actingAs($a['admin'])->getJson("/api/v1/leads/{$lead->uuid}")
            ->assertOk()
            ->assertJsonPath('data.contact.consent.whatsapp', false)
            ->assertJsonPath('data.contact.human_attempts', 0);

        $this->actingAs($b['admin'])->getJson("/api/v1/leads/{$lead->uuid}")->assertNotFound();
    }
}
