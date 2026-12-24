<?php

namespace App\Http\Controllers\Api\V1\SuperAdmin;

use App\Domain\Integrations\IntegrationCapabilities;
use App\Domain\Platform\AiQuota;
use App\Domain\Platform\AppRotation;
use App\Domain\Platform\PlatformAppCatalog;
use App\Domain\Platform\PlatformAppCheck;
use App\Domain\Platform\PlatformAppStatus;
use App\Domain\Platform\PlatformAudit;
use App\Domain\Platform\PlatformSettings;
use App\Http\Controllers\Controller;
use App\Models\PlatformAuditLog;
use App\Support\ApiResponse;
use Illuminate\Http\Request;

/**
 * One screen per provider app, for the platform owner: what to register on the provider's side, the addresses to give
 * it, the keys (write-only), a harmless check, and which workspaces are connected through it.
 *
 * The whole route group is the platform owner's; a workspace user is answered 404. Keys are saved through the settings
 * route; this one only reads and checks, and never returns a secret or a whole app id.
 */
class PlatformOAuthAppsController extends Controller
{
    public function __construct(
        private PlatformSettings $settings,
        private PlatformAppCheck $check,
        private PlatformAppStatus $status,
        private PlatformAudit $audit,
    ) {}

    public function index()
    {
        return ApiResponse::success(['providers' => $this->providers(), 'services' => $this->services()]);
    }

    /** Asks the provider whether the saved app is its own; reads nothing of any workspace and keeps no reply. */
    public function test(Request $request, string $provider)
    {
        abort_unless(PlatformAppCatalog::has($provider), 404);

        $result = $this->check->runProvider($provider);
        $this->audit->log('platform.settings.tested', $request->user(), null, null, ['provider' => $provider, 'result' => $result['code']]);

        return ApiResponse::success(['result' => $result, 'providers' => $this->providers(), 'services' => $this->services()]);
    }

    /**
     * The last few times an app's keys were replaced: when, by whom, which keys (names only), and whether workspaces
     * were asked to approve again. Read from the owner's own trail; no value is in it.
     *
     * @return array<string, list<array{at:string,by:?string,keys:list<string>,reapproved:int}>>
     */
    private function rotations(): array
    {
        $owner = AppRotation::keyProviders();
        $out = [];

        PlatformAuditLog::query()->with('actor:id,name')->where('action', 'platform.settings.updated')->latest('id')->limit(80)->get()
            ->each(function (PlatformAuditLog $log) use ($owner, &$out) {
                $changes = (array) $log->changes;
                $byProvider = [];
                foreach ((array) ($changes['rotated'] ?? []) as $key) {
                    if (isset($owner[$key])) {
                        $byProvider[$owner[$key]][] = $key;
                    }
                }
                foreach ($byProvider as $provider => $keys) {
                    if (count($out[$provider] ?? []) < 5) {
                        $out[$provider][] = [
                            'at' => $log->created_at->toIso8601String(),
                            'by' => $log->actor?->name,
                            'keys' => $keys,
                            'reapproved' => (int) (((array) ($changes['reapproval'] ?? []))[$provider] ?? 0),
                        ];
                    }
                }
            });

        return $out;
    }

    /**
     * The platform's own services that are not an OAuth app: the mail that sends system notifications. Same shape as a
     * provider where it makes sense, so the screen draws them alike.
     *
     * @return list<array<string, mixed>>
     */
    private function services(): array
    {
        $byKey = collect($this->settings->describe())->keyBy('key');
        $row = fn (string $key, bool $required) => [
            'key' => $key,
            'type' => $byKey[$key]['type'],
            'source' => $byKey[$key]['source'],
            'configured' => $byKey[$key]['configured'],
            'mask' => $byKey[$key]['mask'],
            'value' => $byKey[$key]['value'],
            'required' => $required,
        ];

        $mailKeys = ['mail.from_address', 'mail.from_name', 'mail.smtp_host', 'mail.smtp_port', 'mail.smtp_username', 'mail.smtp_password'];
        $mailRequired = ['mail.from_address', 'mail.smtp_host', 'mail.smtp_username', 'mail.smtp_password'];
        $mailMissing = array_values(array_filter($mailRequired, fn (string $k) => ! ($byKey[$k]['configured'] ?? false)));

        // The AI service is ready only when its key is set AND the owner has opened it: closed is "missing" here.
        $aiKeys = ['ai.anthropic_key', 'ai.enabled', 'ai.plan_quotas', 'ai.monthly_call_cap'];
        $aiMissing = array_values(array_filter(['ai.anthropic_key'], fn (string $k) => ! ($byKey[$k]['configured'] ?? false)));
        if (config('services.anthropic.enabled') !== true) {
            $aiMissing[] = 'ai.enabled';
        }

        return [
            [
                'service' => 'mail',
                'state' => $mailMissing === [] ? 'ready' : 'missing',
                'status' => $mailMissing === [] ? 'READY_TO_CONNECT' : 'AWAITING_CREDENTIALS',
                'missing' => $mailMissing,
                'keys' => array_map(fn (string $key) => $row($key, in_array($key, $mailRequired, true)), $mailKeys),
            ],
            [
                'service' => 'ai',
                'state' => $aiMissing === [] ? 'ready' : 'missing',
                // No key: awaiting credentials. A key the owner has not opened: closed, which is the default and spends nothing.
                'status' => ['missing' => 'AWAITING_CREDENTIALS', 'closed' => 'CLOSED', 'open' => 'READY_TO_CONNECT'][app(AiQuota::class)->serviceState()],
                'missing' => $aiMissing,
                'keys' => array_map(fn (string $key) => $row($key, in_array($key, ['ai.anthropic_key', 'ai.enabled'], true)), $aiKeys),
                // Counts only, this month: never a prompt, an answer or a workspace's name.
                'usage' => app(AiQuota::class)->platformUsage(),
            ],
        ];
    }

    /** @return list<array<string, mixed>> */
    private function providers(): array
    {
        $byKey = collect($this->settings->describe())->keyBy('key');
        $matrix = (new IntegrationCapabilities)->matrix();
        $rotations = $this->rotations();

        return collect(PlatformAppCatalog::providers())->map(function (string $provider) use ($byKey, $matrix, $rotations) {
            $required = PlatformAppCatalog::required($provider);
            $missing = array_values(array_filter($required, fn (string $k) => ! ($byKey[$k]['configured'] ?? false)));
            $state = PlatformAppCatalog::state($provider, $byKey->all());

            return [
                'provider' => $provider,
                'mark' => PlatformAppCatalog::mark($provider),
                'group' => PlatformAppCatalog::group($provider),
                'per_workspace' => $state === 'per_workspace',
                'testable' => PlatformAppCatalog::testable($provider),
                'ready' => $missing === [],
                // missing keys, keys waiting for the provider's own review, or ready: the one word the workspace reads too.
                'state' => $state,
                // The same state in the vocabulary of the status board.
                'status' => ['missing' => 'AWAITING_CREDENTIALS', 'awaiting_review' => 'AWAITING_PROVIDER_APPROVAL', 'ready' => 'READY_TO_CONNECT', 'per_workspace' => 'PER_WORKSPACE'][$state],
                'review' => ($reviewKey = PlatformAppCatalog::reviewKey($provider)) === null ? null : [
                    'key' => $reviewKey, 'value' => $byKey[$reviewKey]['value'] ?? null,
                ],
                'rotations' => $rotations[$provider] ?? [],
                'missing' => $missing,
                'keys' => collect(PlatformAppCatalog::keys($provider))->map(fn (string $key) => [
                    'key' => $key,
                    'type' => $byKey[$key]['type'],
                    'source' => $byKey[$key]['source'],
                    'configured' => $byKey[$key]['configured'],
                    'mask' => $byKey[$key]['mask'],
                    'value' => $byKey[$key]['value'],
                    'required' => in_array($key, $required, true),
                ])->values()->all(),
                'addresses' => PlatformAppCatalog::addresses($provider),
                'checklist' => PlatformAppCatalog::checklist($provider),
                'owner_actions' => PlatformAppCatalog::ownerActions($provider),
                'last_check' => $this->check->last($provider),
                'capabilities' => $matrix[$provider] ?? null,
                'workspaces' => $this->status->for($provider),
            ];
        })->all();
    }
}
