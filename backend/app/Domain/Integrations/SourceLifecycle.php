<?php

namespace App\Domain\Integrations;

use App\Enums\IntegrationProvider;
use App\Models\Integration;

/**
 * The integration lifecycle (connect, probe, sync, errors, retry) for the sources that are not ad platforms, one honest word per
 * stage and per source. What a stage cannot do says why instead of showing a status.
 *
 * Words follow the status vocabulary: VERIFIED only where the repository's own record names the evidence (landing page to lead,
 * seen on production on 5 November), AWAITING_CREDENTIALS where this workspace has not connected the thing yet, otherwise
 * IMPLEMENTED_NOT_VERIFIED. Never LIVE_VERIFIED: that needs a real round trip seen in the product. The workspace's own
 * connections are read through the tenant scope, so one workspace never sees another's state.
 */
class SourceLifecycle
{
    public const STAGES = ['connect', 'probe', 'sync', 'errors', 'retry'];

    private const V = IntegrationCapabilities::VERIFIED;

    private const I = IntegrationCapabilities::IMPLEMENTED;

    private const A = IntegrationCapabilities::AWAITING;

    /**
     * source => stage => status | [null, reason]. `connect` of a per-workspace credential is replaced at read time by the workspace's state.
     *
     * @var array<string, array<string, string|array{0:null,1:string}>>
     */
    private const MATRIX = [
        // A published page and its form: proven on production on 5 November (docs/REQUIREMENTS_MATRIX.md §32-39).
        'landing_form' => ['connect' => self::V, 'probe' => [null, 'not_offered'], 'sync' => self::V, 'errors' => self::I, 'retry' => [null, 'not_built']],
        'google_sheets' => ['connect' => self::I, 'probe' => self::I, 'sync' => self::I, 'errors' => self::I, 'retry' => self::I],
        // The sender signs and retries; this side keeps every attempt and counts the refused ones.
        'generic_webhook' => ['connect' => self::I, 'probe' => [null, 'sender_pushes'], 'sync' => self::I, 'errors' => self::I, 'retry' => [null, 'sender_retries']],
        'whatsapp' => ['connect' => self::I, 'probe' => self::I, 'sync' => self::I, 'errors' => self::I, 'retry' => self::I],
        'mailbox' => ['connect' => self::I, 'probe' => self::I, 'sync' => self::I, 'errors' => self::I, 'retry' => self::I],
        'calls' => ['connect' => self::I, 'probe' => [null, 'not_built'], 'sync' => self::I, 'errors' => self::I, 'retry' => [null, 'not_built']],
        // Smart links, QR codes and referral links: created and tested here, counted when opened.
        'tracked_links' => ['connect' => self::I, 'probe' => self::I, 'sync' => self::I, 'errors' => self::I, 'retry' => [null, 'not_offered']],
        // No native connector to an outside CRM: its leads come in through the signed webhook or the API key.
        'external_crm' => ['connect' => [null, 'use_webhook_or_api'], 'probe' => [null, 'not_built'], 'sync' => [null, 'not_built'], 'errors' => [null, 'not_built'], 'retry' => [null, 'not_built']],
    ];

    /** Sources that need a connection of their own in the workspace; until it exists they read AWAITING_CREDENTIALS. */
    private const NEEDS_CONNECTION = [
        'whatsapp' => [IntegrationProvider::Whatsapp],
        'mailbox' => [IntegrationProvider::Gmail, IntegrationProvider::Outlook],
        'calls' => [IntegrationProvider::TwilioVoice],
        'google_sheets' => [IntegrationProvider::GoogleSheets],
    ];

    /** @return list<string> */
    public static function sources(): array
    {
        return array_keys(self::MATRIX);
    }

    /**
     * @return array<string, array{status: string, stages: array<string, array{status: ?string, reason?: string}>}>
     */
    public function read(): array
    {
        $connected = Integration::query()->where('is_active', true)->get()
            ->map(fn (Integration $i) => $i->provider instanceof \BackedEnum ? $i->provider->value : (string) $i->provider)
            ->unique()->all();

        $out = [];

        foreach (self::MATRIX as $source => $stages) {
            $row = [];

            foreach (self::STAGES as $stage) {
                $cell = $stages[$stage];
                $row[$stage] = is_array($cell) ? ['status' => null, 'reason' => $cell[1]] : ['status' => $cell];
            }

            $needs = self::NEEDS_CONNECTION[$source] ?? null;

            if ($needs !== null && array_intersect(array_map(fn ($p) => $p->value, $needs), $connected) === []) {
                // Nothing is connected in this workspace: every stage that works on a connection waits for it.
                foreach (self::STAGES as $stage) {
                    if ($row[$stage]['status'] !== null) {
                        $row[$stage] = ['status' => self::A];
                    }
                }
            }

            $out[$source] = ['status' => $this->overall($row), 'stages' => $row];
        }

        return $out;
    }

    /** @param  array<string, array{status: ?string}>  $stages */
    private function overall(array $stages): string
    {
        $offered = array_filter(array_column($stages, 'status'));

        if ($offered === []) {
            return IntegrationCapabilities::BLOCKED;
        }

        if (in_array(self::A, $offered, true)) {
            return self::A;
        }

        return count(array_unique($offered)) === 1 && reset($offered) === self::V ? self::V : self::I;
    }
}
