<?php

namespace App\Http\Controllers\Api\V1\SuperAdmin;

use App\Domain\Campaigns\AdOAuth;
use App\Domain\Integrations\MetaOAuth;
use App\Domain\Platform\PlatformAudit;
use App\Domain\Platform\PlatformSettings;
use App\Domain\Sheets\GoogleOAuth;
use App\Http\Controllers\Controller;
use App\Support\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The platform's own settings, from the console instead of the server's .env. Writing needs the platform owner (the
 * whole route group is theirs); a value is never sent back, and the trail records which keys changed — never what to.
 */
class PlatformSettingsController extends Controller
{
    public function __construct(private PlatformSettings $settings, private PlatformAudit $audit) {}

    public function index()
    {
        return ApiResponse::success([
            'groups' => PlatformSettings::groups(),
            'settings' => $this->settings->describe(),
            'callbacks' => $this->callbacks(),
        ]);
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

        foreach ($clean as $key => $text) {
            $this->settings->put($key, $text, $request->user()->id);
            $set[] = $key;
        }
        foreach ($cleared as $key) {
            $this->settings->forget($key);
        }

        if ($set || $cleared) {
            $this->audit->log('platform.settings.updated', $request->user(), null, null, ['set' => $set, 'cleared' => $cleared]);
        }

        return ApiResponse::success([
            'groups' => PlatformSettings::groups(),
            'settings' => $this->settings->describe(),
            'callbacks' => $this->callbacks(),
        ]);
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
            'google' => [app(GoogleOAuth::class)->redirectUri(), $ads->redirectUri('google_ads')],
        ];
    }
}
