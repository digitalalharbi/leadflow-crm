<?php

namespace App\Domain\Platform;

use App\Models\PlatformSetting;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * What used to need a hand on the server: the platform's own settings, set from the console.
 *
 * Every setting is in the allow-list below — a key that is not here cannot be written, however it is asked for. A value
 * saved in the console wins over the environment; clearing it hands the setting back to the environment. Secrets are
 * encrypted at rest, applied to config, and never returned by any route: the console learns only that one is set.
 */
class PlatformSettings
{
    public const TEXT = 'text';

    public const SECRET = 'secret';

    public const BOOL = 'bool';

    public const INT = 'int';

    /**
     * key => [group, type, config paths it feeds, extra validation rules]
     *
     * @var array<string, array{0:string,1:string,2:list<string>,3?:list<string>}>
     */
    public const REGISTRY = [
        'marketing.workspace' => ['marketing', self::TEXT, ['platform.marketing_workspace'], ['regex:/^[a-z0-9][a-z0-9-]{0,62}$/']],

        'mail.from_address' => ['mail', self::TEXT, ['mail.from.address', 'leadflow_mail.from.address'], ['email']],
        'mail.from_name' => ['mail', self::TEXT, ['mail.from.name', 'leadflow_mail.from.name'], ['max:120']],
        'mail.reply_to' => ['mail', self::TEXT, ['leadflow_mail.reply_to'], ['email']],
        'mail.smtp_host' => ['mail', self::TEXT, ['mail.mailers.smtp.host'], ['regex:/^[A-Za-z0-9.-]{1,253}$/']],
        'mail.smtp_port' => ['mail', self::INT, ['mail.mailers.smtp.port'], ['min:1', 'max:65535']],
        'mail.smtp_username' => ['mail', self::TEXT, ['mail.mailers.smtp.username'], ['max:255']],
        'mail.smtp_password' => ['mail', self::SECRET, ['mail.mailers.smtp.password']],

        'mailbox.google_client_id' => ['mailbox', self::TEXT, ['integrations.mailbox_google.client_id'], ['max:200']],
        'mailbox.google_client_secret' => ['mailbox', self::SECRET, ['integrations.mailbox_google.client_secret']],
        'mailbox.google_review_status' => ['mailbox', self::TEXT, ['integrations.mailbox_google.review_status'], ['in:submitted,approved']],
        'mailbox.microsoft_client_id' => ['mailbox', self::TEXT, ['integrations.mailbox_microsoft.client_id'], ['max:200']],
        'mailbox.microsoft_client_secret' => ['mailbox', self::SECRET, ['integrations.mailbox_microsoft.client_secret']],
        'mailbox.microsoft_tenant' => ['mailbox', self::TEXT, ['integrations.mailbox_microsoft.tenant'], ['regex:/^(common|organizations|consumers|[A-Za-z0-9.-]{3,100})$/']],

        'bounce.enabled' => ['bounce', self::BOOL, ['services.bounce_mailbox.enabled']],
        'bounce.host' => ['bounce', self::TEXT, ['services.bounce_mailbox.host'], ['regex:/^[A-Za-z0-9.-]{1,253}$/']],
        'bounce.port' => ['bounce', self::INT, ['services.bounce_mailbox.port'], ['min:1', 'max:65535']],
        'bounce.username' => ['bounce', self::TEXT, ['services.bounce_mailbox.username'], ['max:255']],
        'bounce.password' => ['bounce', self::SECRET, ['services.bounce_mailbox.password']],

        'meta.app_id' => ['meta', self::TEXT, ['integrations.meta.app_id'], ['max:120', 'regex:/^\d{3,24}$/']],
        'meta.app_secret' => ['meta', self::SECRET, ['integrations.meta.app_secret']],
        'meta.verify_token' => ['meta', self::SECRET, ['integrations.meta.verify_token']],
        // Where the provider's own review stands, set by the owner: empty until submitted. Not a secret, and not a gate on connecting.
        'meta.review_status' => ['meta', self::TEXT, ['integrations.meta.review_status'], ['in:submitted,approved']],

        'tiktok.app_id' => ['tiktok', self::TEXT, ['integrations.tiktok.app_id'], ['max:120']],
        'tiktok.app_secret' => ['tiktok', self::SECRET, ['integrations.tiktok.app_secret']],
        'tiktok.review_status' => ['tiktok', self::TEXT, ['integrations.tiktok.review_status'], ['in:submitted,approved']],

        // X's app is the platform's too: a consumer pair, and each workspace approves to get its own access pair.
        'x.consumer_key' => ['x', self::TEXT, ['integrations.x.consumer_key'], ['max:200']],
        'x.consumer_secret' => ['x', self::SECRET, ['integrations.x.consumer_secret']],
        'x.review_status' => ['x', self::TEXT, ['integrations.x.review_status'], ['in:submitted,approved']],

        'snapchat.client_id' => ['snapchat', self::TEXT, ['integrations.snapchat.client_id'], ['max:200']],
        'snapchat.client_secret' => ['snapchat', self::SECRET, ['integrations.snapchat.client_secret']],
        'snapchat.review_status' => ['snapchat', self::TEXT, ['integrations.snapchat.review_status'], ['in:submitted,approved']],

        'linkedin.client_id' => ['linkedin', self::TEXT, ['integrations.linkedin.client_id'], ['max:200']],
        'linkedin.client_secret' => ['linkedin', self::SECRET, ['integrations.linkedin.client_secret']],
        'linkedin.review_status' => ['linkedin', self::TEXT, ['integrations.linkedin.review_status'], ['in:submitted,approved']],
        // On only once LinkedIn has approved the app for the Lead Sync program: asking for its scope before then makes LinkedIn refuse the whole approval.
        'linkedin.lead_sync' => ['linkedin', self::BOOL, ['integrations.linkedin.lead_sync']],

        'google_ads.client_id' => ['google', self::TEXT, ['integrations.google_ads.client_id'], ['max:200', 'regex:/^[A-Za-z0-9._-]+\.apps\.googleusercontent\.com$/']],
        'google_ads.client_secret' => ['google', self::SECRET, ['integrations.google_ads.client_secret']],
        'google_ads.developer_token' => ['google', self::SECRET, ['integrations.google_ads.developer_token']],
        'google_ads.review_status' => ['google', self::TEXT, ['integrations.google_ads.review_status'], ['in:submitted,approved']],
        'google_sheets.client_id' => ['google', self::TEXT, ['integrations.google_sheets.client_id'], ['max:200']],
        'google_sheets.client_secret' => ['google', self::SECRET, ['integrations.google_sheets.client_secret']],
        'google_sheets.picker_api_key' => ['google', self::SECRET, ['integrations.google_sheets.picker_api_key']],
        'google_sheets.project_number' => ['google', self::TEXT, ['integrations.google_sheets.picker_app_id'], ['regex:/^[0-9]{4,20}$/']],

        // WSLA is a shared reseller, not an app each workspace registers: the platform owns where it is reached, how long
        // a call may take, how fast one conversation may be written to, where its approval stands and who may enter a
        // workspace's token. A workspace keeps its own number and its own write-only token; none of that lives here.
        'wsla.base_url' => ['wsla', self::TEXT, ['services.wsla.base_url'], ['regex:/^https:\/\/[A-Za-z0-9][A-Za-z0-9.-]{0,200}(:[0-9]{2,5})?$/']],
        'wsla.timeout' => ['wsla', self::INT, ['services.wsla.timeout'], ['min:3', 'max:60']],
        'wsla.messages_per_lead_per_minute' => ['wsla', self::INT, ['services.wsla.messages_per_lead_per_minute'], ['min:1', 'max:60']],
        'wsla.review_status' => ['wsla', self::TEXT, ['services.wsla.review_status'], ['in:submitted,approved']],
        // admin: a workspace's admin may enter or replace its token. locked: nobody may until the owner opens it again; a token already saved keeps working.
        'wsla.token_policy' => ['wsla', self::TEXT, ['services.wsla.token_policy'], ['in:admin,locked']],

        'outcome_feedback.meta' => ['outcome_feedback', self::BOOL, ['integrations.outcome_feedback.meta']],
        'outcome_feedback.google_ads' => ['outcome_feedback', self::BOOL, ['integrations.outcome_feedback.google_ads']],
        'outcome_feedback.tiktok' => ['outcome_feedback', self::BOOL, ['integrations.outcome_feedback.tiktok']],
        'outcome_feedback.snapchat' => ['outcome_feedback', self::BOOL, ['integrations.outcome_feedback.snapchat']],
        'outcome_feedback.linkedin' => ['outcome_feedback', self::BOOL, ['integrations.outcome_feedback.linkedin']],
        'outcome_feedback.x' => ['outcome_feedback', self::BOOL, ['integrations.outcome_feedback.x']],

        'ai.anthropic_key' => ['ai', self::SECRET, ['services.anthropic.key']],
        // Closed by default: the platform's key serves no workspace until the owner turns this on and gives a plan a quota.
        'ai.enabled' => ['ai', self::BOOL, ['services.anthropic.enabled']],
        // Calls per workspace per month, by plan key, as JSON: {"starter":0,"growth":300}. A plan that is not listed gets none.
        'ai.plan_quotas' => ['ai', self::TEXT, ['services.anthropic.plan_quotas'], ['json', 'max:2000']],
        // The most calls all workspaces together may spend in a month. Empty means no ceiling beyond the plans' own.
        'ai.monthly_call_cap' => ['ai', self::INT, ['services.anthropic.monthly_call_cap'], ['min:0', 'max:100000000']],
    ];

    /**
     * The keys a platform's app cannot work without, per settings group. A group missing from here has no app to
     * register (mail, bounce, AI): it is complete whenever its owner says so.
     *
     * @var array<string, list<string>>
     */
    public const REQUIRED = [
        'meta' => ['meta.app_id', 'meta.app_secret'],
        'tiktok' => ['tiktok.app_id', 'tiktok.app_secret'],
        'snapchat' => ['snapchat.client_id', 'snapchat.client_secret'],
        'x' => ['x.consumer_key', 'x.consumer_secret'],
        'linkedin' => ['linkedin.client_id', 'linkedin.client_secret'],
        'google' => ['google_ads.client_id', 'google_ads.client_secret', 'google_ads.developer_token'],
    ];

    /**
     * App ids are not secrets to the platform, but the console treats them as write-only too: it learns that one is
     * set and its last four characters, never the whole id, so a screenshot of the screen leaks nothing usable.
     *
     * @var list<string>
     */
    public const MASKED = [
        'meta.app_id', 'x.consumer_key', 'tiktok.app_id', 'snapchat.client_id', 'linkedin.client_id', 'google_ads.client_id',
        'google_sheets.client_id', 'mailbox.google_client_id', 'mailbox.microsoft_client_id',
    ];

    /** What the environment gave each config path before any console value was applied. */
    private array $original = [];

    public static function known(string $key): bool
    {
        return isset(self::REGISTRY[$key]);
    }

    public static function type(string $key): string
    {
        return self::REGISTRY[$key][1];
    }

    /** The last four characters behind a bullet mark; an id shorter than that shows only the mark. */
    public static function lastFour(string $value): string
    {
        return '••••'.(mb_strlen($value) > 8 ? mb_substr($value, -4) : '');
    }

    /** @return list<string>|null The named values a setting may take, from its own `in:` rule. */
    public static function options(string $key): ?array
    {
        foreach (self::REGISTRY[$key][3] ?? [] as $rule) {
            if (str_starts_with($rule, 'in:')) {
                return explode(',', substr($rule, 3));
            }
        }

        return null;
    }

    public static function groups(): array
    {
        return array_values(array_unique(array_map(fn ($d) => $d[0], self::REGISTRY)));
    }

    /**
     * Put every saved value over its config path. Safe to call again — a long-running queue worker calls it for each
     * job, so a change made in the console reaches it without a restart. Never throws: a database that cannot be read
     * (a build step, a first migration) leaves the environment's values in place.
     */
    public function apply(): void
    {
        try {
            $saved = $this->saved();
        } catch (Throwable) {
            return;
        }

        foreach (self::REGISTRY as $key => $definition) {
            foreach ($definition[2] as $path) {
                if ($saved->has($key)) {
                    if (! array_key_exists($path, $this->original)) {
                        $this->original[$path] = config($path);
                    }
                    config([$path => $this->cast($definition[1], (string) $saved[$key])]);
                } elseif (array_key_exists($path, $this->original)) {
                    // Only a value this class put there is handed back; config nobody saved is never touched.
                    config([$path => $this->original[$path]]);
                    unset($this->original[$path]);
                }
            }
        }
    }

    /**
     * The settings as the console shows them. A secret is never in here: only whether one is set, and where it comes from.
     *
     * @return list<array{key:string,group:string,type:string,source:string,configured:bool,value:mixed}>
     */
    public function describe(): array
    {
        $this->apply();
        $saved = PlatformSetting::query()->pluck('updated_at', 'key');

        return collect(self::REGISTRY)->map(function (array $definition, string $key) use ($saved) {
            [$group, $type, $paths] = $definition;
            $path = $paths[0];
            $fromServer = array_key_exists($path, $this->original) ? $this->original[$path] : config($path);
            $source = $saved->has($key) ? 'console' : (($fromServer !== null && $fromServer !== '' && $fromServer !== false) ? 'server' : 'unset');

            return [
                'key' => $key,
                'group' => $group,
                'type' => $type,
                'source' => $source,
                'configured' => $source !== 'unset',
                'updated_at' => $saved[$key] ?? null,
                'value' => $type === self::SECRET || $source === 'unset' || in_array($key, self::MASKED, true) ? null : config($path),
                'mask' => in_array($key, self::MASKED, true) && $source !== 'unset' ? self::lastFour((string) config($path)) : null,
                // A setting that is a choice between named values says which, so the console draws chips instead of a free box.
                'options' => self::options($key),
            ];
        })->values()->all();
    }

    /**
     * Whether each platform app has what it needs, by name only: which keys are missing, never what any value is.
     *
     * @return array<string, array{required: list<string>, missing: list<string>, ready: bool}>
     */
    public function completeness(): array
    {
        $byKey = collect($this->describe())->keyBy('key');
        $out = [];

        foreach (self::REQUIRED as $group => $keys) {
            $missing = array_values(array_filter($keys, fn (string $k) => ! ($byKey[$k]['configured'] ?? false)));
            $out[$group] = ['required' => $keys, 'missing' => $missing, 'ready' => $missing === []];
        }

        return $out;
    }

    /** The cache key of the saved values (installation-wide: platform settings belong to no workspace). */
    public const CACHE_KEY = 'platform-settings:saved';

    /**
     * What the console saved, key to value.
     *
     * This ran on every request and every queue job as two queries (does the table exist, then read it). The rows are
     * kept for a minute in the cache — still encrypted, exactly as stored, so a secret never sits in Redis in clear —
     * and dropped the moment the console writes. An unreadable cache falls back to the database.
     *
     * @return Collection<string,string>
     */
    private function saved(): Collection
    {
        $rows = null;

        try {
            $rows = Cache::get(self::CACHE_KEY);
        } catch (Throwable) {
            // Fall through to the database.
        }

        if (! is_array($rows)) {
            if (! Schema::hasTable('platform_settings')) {
                return collect();
            }

            $rows = DB::table('platform_settings')->pluck('value', 'key')->all();

            try {
                Cache::put(self::CACHE_KEY, $rows, 60);
            } catch (Throwable) {
                // Not cached, still correct.
            }
        }

        return collect($rows)->map(fn ($raw) => Crypt::decryptString((string) $raw));
    }

    /** Drop the saved copy: called by every write path. */
    public static function forgetCached(): void
    {
        try {
            Cache::forget(self::CACHE_KEY);
        } catch (Throwable) {
            // Nothing cached, nothing stale.
        }
    }

    public function put(string $key, string $value, ?int $userId): void
    {
        PlatformSetting::updateOrCreate(['key' => $key], ['value' => $value, 'updated_by' => $userId]);
        self::forgetCached();
    }

    public function forget(string $key): void
    {
        PlatformSetting::where('key', $key)->delete();
        self::forgetCached();
    }

    private function cast(string $type, string $value): mixed
    {
        return match ($type) {
            self::BOOL => in_array(strtolower($value), ['1', 'true', 'yes', 'on'], true),
            self::INT => (int) $value,
            default => $value,
        };
    }
}
