<?php

namespace App\Domain\Integrations;

use App\Domain\Campaigns\AdOAuth;
use App\Domain\Conversions\ExporterRegistry;
use App\Domain\Platform\PlatformAppCatalog;
use App\Domain\Platform\PlatformSettings;

/**
 * What each platform can really do in this product, written from the code and never from the platform's brochure.
 *
 * Every cell is one of the status words in CLAUDE.md or null. `null` means "not offered": either this code does not
 * do it, or the platform gives no way to (the reason code says which). Nothing here is `LIVE_VERIFIED`: no platform app
 * has been registered and tried with a real account, so the only cells that read VERIFIED carry evidence that is
 * recorded in docs/REQUIREMENTS_MATRIX.md.
 *
 * The one thing computed at request time is the credential state: a cell that needs the platform's own app keys reads
 * AWAITING_CREDENTIALS until the console has them.
 */
class IntegrationCapabilities
{
    public const VERIFIED = 'VERIFIED';

    public const IMPLEMENTED = 'IMPLEMENTED_NOT_VERIFIED';

    public const AWAITING = 'AWAITING_CREDENTIALS';

    public const BLOCKED = 'BLOCKED_EXTERNAL';

    /** @var list<string> */
    public const CAPABILITIES = ['oauth', 'lead_pull', 'webhook', 'periodic_sync', 'history_import', 'conversions', 'messaging', 'reconnect'];

    /** Cells that cannot work until the platform's own app (id and secret) is set in the console. */
    private const NEEDS_APP = ['oauth', 'reconnect'];

    /**
     * platform => capability => status | [null, reason]. A missing capability is "not offered", reason `not_built`.
     *
     * @var array<string, array<string, string|array{0:null,1:string}>>
     */
    private const MATRIX = [
        'meta' => [
            'oauth' => self::IMPLEMENTED, 'lead_pull' => self::IMPLEMENTED, 'webhook' => self::IMPLEMENTED, 'periodic_sync' => self::IMPLEMENTED,
            'history_import' => self::IMPLEMENTED, 'conversions' => self::IMPLEMENTED, 'reconnect' => self::IMPLEMENTED,
            'messaging' => [null, 'not_offered'],
        ],
        'tiktok' => [
            'oauth' => self::IMPLEMENTED, 'lead_pull' => self::IMPLEMENTED, 'webhook' => [null, 'platform_has_no_push'], 'periodic_sync' => self::IMPLEMENTED,
            'history_import' => self::IMPLEMENTED, 'conversions' => self::IMPLEMENTED, 'reconnect' => self::IMPLEMENTED,
            'messaging' => [null, 'not_offered'],
        ],
        // Leads come by a signed webhook per form; the Marketing API has no call that lists them.
        'snapchat' => [
            'oauth' => self::IMPLEMENTED, 'lead_pull' => [null, 'platform_pushes_only'], 'webhook' => self::IMPLEMENTED, 'periodic_sync' => self::IMPLEMENTED,
            'history_import' => [null, 'platform_pushes_only'], 'conversions' => [null, 'not_built'], 'reconnect' => self::IMPLEMENTED,
            'messaging' => [null, 'not_offered'],
        ],
        'google_ads' => [
            'oauth' => self::IMPLEMENTED, 'lead_pull' => [null, 'platform_pushes_only'], 'webhook' => self::IMPLEMENTED, 'periodic_sync' => self::IMPLEMENTED,
            'history_import' => [null, 'platform_pushes_only'], 'conversions' => [null, 'not_built'], 'reconnect' => self::IMPLEMENTED,
            'messaging' => [null, 'not_offered'],
        ],
        // LinkedIn offers leadNotifications webhooks (validated public URL); this product polls instead — not built, said so.
        'linkedin' => [
            'oauth' => self::IMPLEMENTED, 'lead_pull' => self::IMPLEMENTED, 'webhook' => [null, 'not_built'], 'periodic_sync' => self::IMPLEMENTED,
            'history_import' => self::IMPLEMENTED, 'conversions' => [null, 'not_built'], 'reconnect' => self::IMPLEMENTED,
            'messaging' => [null, 'not_offered'],
        ],
        // X signs with OAuth 1.0a: the app is the platform's (console), each workspace approves for its own access pair, which does not expire.
        'x' => [
            // Lead gen cards exist; their leads come by an asynchronous export job (admins only), never a list or a webhook.
            'oauth' => self::IMPLEMENTED, 'lead_pull' => self::IMPLEMENTED, 'webhook' => [null, 'platform_has_no_push'],
            'periodic_sync' => self::IMPLEMENTED, 'history_import' => [null, 'not_built'], 'conversions' => [null, 'not_built'],
            'messaging' => [null, 'not_offered'], 'reconnect' => self::IMPLEMENTED,
        ],
        'whatsapp' => [
            'oauth' => [null, 'token_per_workspace'], 'lead_pull' => [null, 'not_offered'], 'webhook' => self::IMPLEMENTED, 'periodic_sync' => [null, 'not_offered'],
            'history_import' => [null, 'not_offered'], 'conversions' => [null, 'not_offered'], 'messaging' => self::IMPLEMENTED, 'reconnect' => [null, 'token_per_workspace'],
        ],
        'email' => [
            'oauth' => [null, 'not_offered'], 'lead_pull' => [null, 'not_offered'], 'webhook' => self::IMPLEMENTED, 'periodic_sync' => [null, 'not_offered'],
            'history_import' => [null, 'not_offered'], 'conversions' => [null, 'not_offered'], 'messaging' => self::IMPLEMENTED, 'reconnect' => [null, 'not_offered'],
        ],
        // Sources that need no platform's keys: an external CRM calls our signed webhook, a developer's script calls the API with a key,
        // a QR or smart link sends a person to a page of ours. Built and tested here, never tried with a real third party.
        'external_crm' => [
            'oauth' => [null, 'not_offered'], 'lead_pull' => [null, 'not_offered'], 'webhook' => self::IMPLEMENTED, 'periodic_sync' => [null, 'not_offered'],
            'history_import' => [null, 'not_offered'], 'conversions' => [null, 'not_built'], 'messaging' => [null, 'not_offered'], 'reconnect' => [null, 'not_offered'],
        ],
        'api_key' => [
            'oauth' => [null, 'not_offered'], 'lead_pull' => [null, 'not_offered'], 'webhook' => self::IMPLEMENTED, 'periodic_sync' => [null, 'not_offered'],
            'history_import' => [null, 'not_offered'], 'conversions' => [null, 'not_built'], 'messaging' => [null, 'not_offered'], 'reconnect' => [null, 'not_offered'],
        ],
        'qr' => [
            'oauth' => [null, 'not_offered'], 'lead_pull' => [null, 'not_offered'], 'webhook' => self::IMPLEMENTED, 'periodic_sync' => [null, 'not_offered'],
            'history_import' => [null, 'not_offered'], 'conversions' => self::IMPLEMENTED, 'messaging' => [null, 'not_offered'], 'reconnect' => [null, 'not_offered'],
        ],
        // A published page and its form, proven on production on 5 November (docs/REQUIREMENTS_MATRIX.md §32-39).
        'website' => [
            'oauth' => [null, 'not_offered'], 'lead_pull' => [null, 'not_offered'], 'webhook' => self::VERIFIED, 'periodic_sync' => [null, 'not_offered'],
            'history_import' => [null, 'not_offered'], 'conversions' => self::IMPLEMENTED, 'messaging' => [null, 'not_offered'], 'reconnect' => [null, 'not_offered'],
        ],
    ];

    /** @return list<string> */
    public static function platforms(): array
    {
        return array_keys(self::MATRIX);
    }

    /**
     * @return array<string, array<string, array{status: ?string, reason?: string}>> platform => capability => cell
     */
    public function matrix(?AdOAuth $oauth = null): array
    {
        $oauth ??= app(AdOAuth::class);
        $exporters = app(ExporterRegistry::class);
        $out = [];

        foreach (self::MATRIX as $platform => $row) {
            foreach (self::CAPABILITIES as $capability) {
                $cell = $row[$capability] ?? [null, 'not_built'];

                // Conversions follow the exporters that exist, so the matrix cannot fall behind the code.
                if ($capability === 'conversions' && is_array($cell) && $cell[1] === 'not_built' && $exporters->has($platform)) {
                    $cell = self::IMPLEMENTED;
                }

                if (is_array($cell)) {
                    $out[$platform][$capability] = ['status' => null, 'reason' => $cell[1]];

                    continue;
                }

                // `google_ads` is both the platform's name here and its key in the app registry.
                $waiting = in_array($capability, self::NEEDS_APP, true) && AdOAuth::supports($platform) && ! $oauth->available($platform);
                $out[$platform][$capability] = ['status' => $waiting ? self::AWAITING : $cell];
            }
        }

        return $out;
    }

    /**
     * One honest word per platform, read from the matrix: AWAITING_CREDENTIALS while the console lacks the platform's app
     * keys (nothing here can connect to it), VERIFIED only when every capability it offers is proven, else
     * IMPLEMENTED_NOT_VERIFIED. Never LIVE_VERIFIED: that needs a real round trip seen in the product.
     *
     * @param  array<string, array<string, array{status: ?string, reason?: string}>>|null  $matrix
     * @param  array<string, list<string>>  $ownerNeeds  platform => names of the console settings still empty (names only, never a value)
     * @return array<string, array{status: string, awaiting: list<string>, owner_needs: list<string>}> platform => status, which capabilities wait on keys, and which keys the owner must enter
     */
    public function summary(?array $matrix = null, array $ownerNeeds = []): array
    {
        $out = [];

        foreach ($matrix ?? $this->matrix() as $platform => $cells) {
            $offered = array_filter($cells, fn ($c) => $c['status'] !== null);
            $awaiting = array_keys(array_filter($offered, fn ($c) => $c['status'] === self::AWAITING));
            $statuses = array_column($offered, 'status');

            $out[$platform] = [
                'status' => $awaiting !== [] ? self::AWAITING
                    : (in_array(self::BLOCKED, $statuses, true) ? self::BLOCKED
                    : ($statuses !== [] && count(array_unique($statuses)) === 1 && $statuses[0] === self::VERIFIED ? self::VERIFIED : self::IMPLEMENTED)),
                'awaiting' => $awaiting,
                'owner_needs' => $ownerNeeds[$platform] ?? [],
            ];
        }

        return $out;
    }

    /**
     * The console settings a platform's app still lacks, by name. The platform owner enters them; this only says which.
     *
     * @return array<string, list<string>>
     */
    public function ownerNeeds(): array
    {
        $configured = collect(app(PlatformSettings::class)->describe())->keyBy('key');
        $out = [];

        foreach (PlatformAppCatalog::providers() as $provider) {
            if ($provider === 'x') {
                continue;
            }

            $out[$provider] = array_values(array_filter(
                PlatformAppCatalog::required($provider),
                fn (string $key) => ! ($configured[$key]['configured'] ?? false),
            ));
        }

        return $out;
    }
}
