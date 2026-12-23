<?php

namespace App\Http\Controllers\Api\V1\SuperAdmin;

use App\Domain\Integrations\IntegrationCapabilities;
use App\Domain\Platform\PlatformAppCatalog;
use App\Domain\Platform\PlatformAppCheck;
use App\Domain\Platform\PlatformAppStatus;
use App\Domain\Platform\PlatformAudit;
use App\Domain\Platform\PlatformSettings;
use App\Http\Controllers\Controller;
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
        return ApiResponse::success(['providers' => $this->providers()]);
    }

    /** Asks the provider whether the saved app is its own; reads nothing of any workspace and keeps no reply. */
    public function test(Request $request, string $provider)
    {
        abort_unless(PlatformAppCatalog::has($provider), 404);

        $result = $this->check->runProvider($provider);
        $this->audit->log('platform.settings.tested', $request->user(), null, null, ['provider' => $provider, 'result' => $result['code']]);

        return ApiResponse::success(['result' => $result, 'providers' => $this->providers()]);
    }

    /** @return list<array<string, mixed>> */
    private function providers(): array
    {
        $byKey = collect($this->settings->describe())->keyBy('key');
        $matrix = (new IntegrationCapabilities)->matrix();

        return collect(PlatformAppCatalog::providers())->map(function (string $provider) use ($byKey, $matrix) {
            $required = PlatformAppCatalog::required($provider);
            $missing = array_values(array_filter($required, fn (string $k) => ! ($byKey[$k]['configured'] ?? false)));
            $own = $provider === 'x';

            return [
                'provider' => $provider,
                'mark' => PlatformAppCatalog::mark($provider),
                'group' => PlatformAppCatalog::group($provider),
                // X is signed by each workspace's own keys: there is no app here to register or to check.
                'per_workspace' => $own,
                'testable' => PlatformAppCatalog::testable($provider),
                'ready' => ! $own && $missing === [],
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
                'last_check' => $own ? null : $this->check->last($provider),
                'capabilities' => $matrix[$provider] ?? null,
                'workspaces' => $this->status->for($provider),
            ];
        })->all();
    }
}
