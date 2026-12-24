<?php

namespace App\Domain\Tracking;

use App\Models\TrackingLink;
use App\Models\WhatsappInboundMessage;
use App\Services\Whatsapp\WhatsappManager;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Fake inbound messages for a workspace with no WhatsApp connection yet, so the whole chain — taps, messages, senders, conversations,
 * attributed and unattributed — can be seen working before a provider is chosen.
 *
 * Writes ONLY to the inbound ledger, every row marked `is_test` with the provider `fake`: no lead, no message to anyone, no webhook event.
 * It refuses outright once a real connection exists, so test rows can never sit beside real ones.
 */
class WhatsappSimulator
{
    public function __construct(private WhatsappManager $whatsapp, private WhatsappLedger $ledger) {}

    /** @return array{created:int} */
    public function run(?TrackingLink $link, int $withReference, int $withoutReference, int $withReferral = 0): array
    {
        if ($this->whatsapp->isLive($this->whatsapp->integration())) {
            throw ValidationException::withMessages(['simulate' => 'WhatsApp is connected: simulated messages are not allowed.']);
        }

        $created = 0;
        $plan = [];

        for ($i = 0; $i < $withReference; $i++) {
            $plan[] = ['body' => 'أبغى تفاصيل'.($link?->wa_ref ? "\nRef: {$link->wa_ref}" : ''), 'referral' => null];
        }
        for ($i = 0; $i < $withoutReference; $i++) {
            $plan[] = ['body' => 'السلام عليكم', 'referral' => null];
        }
        for ($i = 0; $i < $withReferral; $i++) {
            $plan[] = ['body' => 'مرحبا', 'referral' => ['source_type' => 'ad', 'source_id' => 'test-ad', 'source_url' => $link?->url()]];
        }

        foreach ($plan as $row) {
            $message = ['id' => 'fake.'.Str::uuid(), 'from' => '9665'.random_int(10000000, 99999999), 'type' => 'text', 'timestamp' => (string) now()->timestamp];
            $result = $this->ledger->record('fake', $message, $row['body'], $row['referral'], true, null, null, false);
            $created += $result['recorded'] ? 1 : 0;
        }

        return ['created' => $created];
    }

    public function clear(): int
    {
        return WhatsappInboundMessage::query()->where('is_test', true)->where('provider', 'fake')->delete();
    }
}
