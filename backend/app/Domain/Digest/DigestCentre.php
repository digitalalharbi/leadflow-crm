<?php

namespace App\Domain\Digest;

use App\Domain\Analytics\KpiRegistry;
use App\Domain\Exports\ActingScope;
use App\Enums\Role;
use App\Models\TenantSetting;
use App\Models\User;
use DateTimeZone;

/**
 * The workspace's say over its own summaries, read by the sender and written by the centre screen.
 *
 * What a person chose for themselves (`NotificationPrefs`) still decides who wants a summary; this decides what the
 * workspace allows at all: which summaries are on, at which hour and in which time zone, for which roles, and how much
 * detail they carry. A workspace that never saved anything gets exactly the defaults, which are what it always sent.
 */
final class DigestCentre
{
    /** The summaries the composer writes, by the name it gives them. */
    public const KINDS = ['daily_sales', 'weekly_marketing', 'weekly_executive', 'monthly_executive'];

    /** brief: the figures and their change; full: the figures and the lists under them. */
    public const DETAIL = ['brief', 'full'];

    public const DEFAULT_HOUR = 8;

    public const MAX_KPIS = 8;

    /** @return list<string> the figures a summary may add: counts of leads and funnel steps, each with the list it opens */
    public static function kpiKeys(): array
    {
        return array_values(array_map(fn (array $k) => $k['key'], array_filter(KpiRegistry::all(), fn (array $k) => in_array($k['kind'], ['lead', 'step'], true))));
    }

    /** @return array{kinds:array<string,bool>,send_hour:int,timezone:?string,roles:list<string>,detail:string,kpis:list<string>,project:?string} */
    public static function defaults(): array
    {
        return [
            'kinds' => array_fill_keys(self::KINDS, true),
            'send_hour' => self::DEFAULT_HOUR,
            'timezone' => null,
            'roles' => [],
            'detail' => 'full',
            'kpis' => [],
            'project' => null,
        ];
    }

    /** @return list<string> every role a workspace person can hold (the platform owner is never a recipient) */
    public static function roleKeys(): array
    {
        return array_values(array_filter(array_map(fn (Role $r) => $r->value, Role::cases()), fn (string $r) => $r !== Role::SuperAdmin->value));
    }

    /** @return array{kinds:array<string,bool>,send_hour:int,timezone:?string,roles:list<string>,detail:string,kpis:list<string>,project:?string} */
    public static function for(?TenantSetting $settings): array
    {
        return self::normalise((array) ($settings?->digest_centre ?? []));
    }

    /**
     * Whatever was stored, read as a valid setting: an unknown key is ignored, a bad value falls back to its default,
     * so a half-written row can never stop a summary or widen who gets one.
     *
     * @param  array<string,mixed>  $in
     * @return array{kinds:array<string,bool>,send_hour:int,timezone:?string,roles:list<string>,detail:string,kpis:list<string>,project:?string}
     */
    public static function normalise(array $in): array
    {
        $out = self::defaults();

        foreach (self::KINDS as $kind) {
            if (isset($in['kinds'][$kind])) {
                $out['kinds'][$kind] = (bool) $in['kinds'][$kind];
            }
        }

        if (isset($in['send_hour']) && is_numeric($in['send_hour']) && (int) $in['send_hour'] >= 0 && (int) $in['send_hour'] <= 23) {
            $out['send_hour'] = (int) $in['send_hour'];
        }

        if (isset($in['timezone']) && is_string($in['timezone']) && in_array($in['timezone'], DateTimeZone::listIdentifiers(), true)) {
            $out['timezone'] = $in['timezone'];
        }

        if (isset($in['roles']) && is_array($in['roles'])) {
            $out['roles'] = array_values(array_unique(array_intersect(array_map('strval', $in['roles']), self::roleKeys())));
        }

        if (isset($in['kpis']) && is_array($in['kpis'])) {
            $out['kpis'] = array_slice(array_values(array_unique(array_intersect(array_map('strval', $in['kpis']), self::kpiKeys()))), 0, self::MAX_KPIS);
        }

        if (isset($in['project']) && is_string($in['project']) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $in['project']) === 1) {
            $out['project'] = strtolower($in['project']);
        }

        if (isset($in['detail']) && in_array($in['detail'], self::DETAIL, true)) {
            $out['detail'] = $in['detail'];
        }

        return $out;
    }

    /** @param  array{roles:list<string>}  $centre  no roles chosen means every role that chose a summary */
    public static function allowsRole(array $centre, User $user): bool
    {
        return $centre['roles'] === [] || in_array($user->role?->value, $centre['roles'], true);
    }

    /**
     * Brief keeps the figures and drops the lists under them.
     *
     * @param  array<string,mixed>  $digest
     * @param  array{detail:string}  $centre
     * @return array<string,mixed>
     */
    public static function shaped(array $digest, array $centre): array
    {
        if ($centre['detail'] === 'brief') {
            $digest['lists'] = [];
        }

        return $digest;
    }

    /**
     * One person's summary as the workspace has set it: composed inside the project the workspace chose (it only ever
     * narrows what that person may see), with the chosen figures from the registry added, and the detail applied. A
     * figure that cannot be counted for this person is a dash, never a zero.
     *
     * @param  callable(): array<string,mixed>  $compose
     * @param  array{detail:string,kpis:list<string>,project:?string}  $centre
     * @return array<string,mixed>
     */
    public static function build(array $centre, User $user, callable $compose): array
    {
        $digest = app(ActingScope::class)->run($user, null, function () use ($compose, $centre, $user) {
            $digest = $compose();

            if ($centre['kpis'] !== []) {
                $counts = collect(KpiRegistry::for($user))->keyBy('key');

                foreach ($centre['kpis'] as $key) {
                    $kpi = $counts->get($key);
                    $digest['stats'][] = ['label' => $kpi['label'] ?? $key, 'value' => $kpi['count'] ?? null, 'change' => null, 'tone' => null, 'href' => $kpi['href'] ?? null];
                }
            }

            return $digest;
        }, $centre['project']);

        return self::shaped($digest, $centre);
    }
}
