<?php

namespace App\Http\Controllers\Api\V1\SuperAdmin;

use App\Domain\Campaigns\AdOAuth;
use App\Domain\Integrations\IntegrationCapabilities;
use App\Domain\Integrations\MetaOAuth;
use App\Domain\Mail\Mailbox\MailboxOAuth;
use App\Domain\Platform\AppRotation;
use App\Domain\Platform\PlatformAppCheck;
use App\Domain\Platform\PlatformAudit;
use App\Domain\Platform\PlatformSettings;
use App\Domain\Platform\WslaPlatformStatus;
use App\Domain\Sheets\GoogleOAuth;
use App\Http\Controllers\Controller;
use App\Models\PlatformSetting;
use App\Support\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The platform's own settings, from the console instead of the server's .env. Writing needs the platform owner (the
 * whole route group is theirs); a value is never sent back, and the trail records which keys changed — never what to.
 */
class PlatformSettingsController extends Controller
{
    public function __construct(private PlatformSettings $settings, private PlatformAudit $audit, private PlatformAppCheck $check) {}

    public function index()
    {
        return ApiResponse::success([
            'groups' => PlatformSettings::groups(),
            'settings' => $this->settings->describe(),
            'callbacks' => $this->callbacks(),
            'apps' => $this->apps(),
            'wsla' => app(WslaPlatformStatus::class)->describe(),
        ]);
    }

    /**
     * Ask the platform whether the saved app id and secret are its own. Reads nothing of any company and answers a code
     * word only; the platform's reply is never kept.
     */
    public function test(Request $request, string $group)
    {
        abort_unless(isset(PlatformSettings::REQUIRED[$group]), 404);

        $result = $this->check->run($group);
        $this->audit->log('platform.settings.tested', $request->user(), null, null, ['group' => $group, 'result' => $result['code']]);

        return ApiResponse::success(['result' => $result, 'apps' => $this->apps()]);
    }

    /**
     * `values` maps a setting to its new value. For any setting, `null` clears the console value and hands it back to the
     * server's environment. A secret left out of `values` stays as it is, so a form is saved without retyping every
     * password. (An empty string reaches here as `null`, because the framework converts it, so it clears too.)
     */
    public function update(Request $request)
    {
        $request->validate(['values' => ['required', 'array', 'min:1', 'max:60']]);
        /** @var array<string, mixed> $values */
        $values = $request->input('values');

        $unknown = array_values(array_filter(array_keys($values), fn ($k) => ! PlatformSettings::known((string) $k)));
        if ($unknown) {
            throw ValidationException::withMessages(['values' => ['Unknown setting: '.implode(', ', $unknown)]]);
        }

        $errors = [];
        $set = [];
        $cleared = [];
        $clean = [];

        foreach ($values as $key => $value) {
            $key = (string) $key;
            $type = PlatformSettings::type($key);

            if ($value === null) {
                $cleared[] = $key;

                continue;
            }

            if ($type === PlatformSettings::BOOL) {
                if (! is_bool($value) && ! in_array($value, [0, 1, '0', '1', 'true', 'false'], true)) {
                    $errors["values.$key"] = ['Must be true or false.'];

                    continue;
                }
                $clean[$key] = filter_var($value, FILTER_VALIDATE_BOOLEAN) ? '1' : '0';

                continue;
            }

            if (! is_scalar($value) || is_bool($value)) {
                $errors["values.$key"] = ['Invalid value.'];

                continue;
            }

            $text = trim((string) $value);

            if ($type === PlatformSettings::SECRET && $text === '') {
                continue;
            }

            $rules = array_merge(
                $type === PlatformSettings::INT ? ['required', 'integer'] : ['required', 'string', 'max:2000'],
                PlatformSettings::REGISTRY[$key][3] ?? [],
            );
            $check = validator(['v' => $text], ['v' => $rules]);
            if ($check->fails()) {
                $errors["values.$key"] = $check->errors()->get('v');

                continue;
            }

            $clean[$key] = $text;
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        // A key that already had a console value is being replaced: that is a rotation, and the trail says so.
        $rotated = array_values(array_intersect(array_keys($clean), PlatformSetting::query()->whereIn('key', array_keys($clean))->pluck('key')->all()));

        // An app id handed to a different value ends every grant made under the old one; a secret alone does not.
        // Compared before anything is written, against what is in force now (console or server), never shown.
        $this->settings->apply();
        $idChanged = [];
        foreach (array_keys(AppRotation::idKeys()) as $idKey) {
            if (isset($clean[$idKey])) {
                $current = (string) config(PlatformSettings::REGISTRY[$idKey][2][0]);
                if ($current !== '' && $current !== $clean[$idKey]) {
                    $idChanged[] = $idKey;
                }
            }
        }

        foreach ($clean as $key => $text) {
            $this->settings->put($key, $text, $request->user()->id);
            $set[] = $key;
        }
        foreach ($cleared as $key) {
            $this->settings->forget($key);
        }

        $reapproval = $idChanged === [] ? [] : app(AppRotation::class)->reapprove($idChanged);

        if ($set || $cleared) {
            $this->audit->log('platform.settings.updated', $request->user(), null, null, ['set' => $set, 'cleared' => $cleared, 'rotated' => $rotated, 'reapproval' => $reapproval]);
        }

        // WSLA is shared by every workspace, so a change to it gets a named entry of its own: which keys, never a value.
        $wslaTouched = array_values(array_filter(array_merge($set, $cleared), fn (string $k) => str_starts_with($k, 'wsla.')));
        if ($wslaTouched !== []) {
            $this->audit->log('platform.wsla.updated', $request->user(), null, null, [
                'set' => array_values(array_intersect($set, $wslaTouched)),
                'cleared' => array_values(array_intersect($cleared, $wslaTouched)),
            ]);
        }

        return ApiResponse::success([
            'groups' => PlatformSettings::groups(),
            'settings' => $this->settings->describe(),
            'callbacks' => $this->callbacks(),
            'apps' => $this->apps(),
            'wsla' => app(WslaPlatformStatus::class)->describe(),
        ]);
    }

    /**
     * Per platform app: which keys it needs, which are still missing, the last check, and what the product can do with it.
     *
     * @return array<string, array<string, mixed>>
     */
    private function apps(): array
    {
        $capabilities = (new IntegrationCapabilities)->matrix();
        $platformsOf = ['meta' => ['meta'], 'tiktok' => ['tiktok'], 'snapchat' => ['snapchat'], 'linkedin' => ['linkedin'], 'x' => ['x'], 'google' => ['google_ads']];

        return collect($this->settings->completeness())->map(fn (array $state, string $group) => $state + [
            'last_check' => $this->check->last($group),
            'capabilities' => collect($platformsOf[$group])->mapWithKeys(fn (string $p) => [$p => $capabilities[$p]])->all(),
        ])->all();
    }

    /**
     * What the platform's developer console asks for: the addresses it may send a person back to, per settings group.
     *
     * @return array<string,list<string>>
     */
    private function callbacks(): array
    {
        $ads = app(AdOAuth::class);

        return [
            'meta' => [app(MetaOAuth::class)->redirectUri(), $ads->redirectUri('meta')],
            'tiktok' => [$ads->redirectUri('tiktok')],
            'snapchat' => [$ads->redirectUri('snapchat')],
            'linkedin' => [$ads->redirectUri('linkedin')],
            'x' => [$ads->redirectUri('x')],
            'google' => [app(GoogleOAuth::class)->redirectUri(), $ads->redirectUri('google_ads')],
            'mailbox' => [app(MailboxOAuth::class)->redirectUri('gmail'), app(MailboxOAuth::class)->redirectUri('outlook')],
        ];
    }
}
