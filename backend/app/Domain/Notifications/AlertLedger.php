<?php

namespace App\Domain\Notifications;

use App\Support\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * What `AlertGate` cannot say: an alert about a problem that is still there.
 *
 * `AlertGate::once` tells a thing once, ever. A problem that lasts needs three more answers: how long to stay quiet
 * after telling (cooldown), when to say it louder because nobody acted (escalation), and when to close it because the
 * problem went away, so that its return is news again (recovery). Built on the same `alert_marks` rows and the same
 * unique key, so two workers raising the same alert in the same second still tell once.
 *
 * `raise` answers what the caller should do: `notify` (first time, or a reminder after the cooldown), `escalate`
 * (still open past the escalation time, said once per episode) or `quiet` (inside the cooldown). `recover` closes the
 * episode; the history stays under an episode stamp and is never deleted.
 */
final class AlertLedger
{
    public const NOTIFY = 'notify';

    public const ESCALATE = 'escalate';

    public const QUIET = 'quiet';

    /**
     * @return 'notify'|'escalate'|'quiet'
     */
    public static function raise(string $key, int $cooldownMinutes = 360, int $escalateAfterMinutes = 1440): string
    {
        $tenantId = app(TenantContext::class)->id();

        if ($tenantId === null) {
            return self::QUIET;
        }

        $base = 'al:'.mb_substr($key, 0, 150);
        $now = now();

        // The first to open the episode tells; a second worker in the same instant loses the unique key and stays quiet.
        if (DB::table('alert_marks')->insertOrIgnore(['tenant_id' => $tenantId, 'key' => $base.':open', 'created_at' => $now]) === 1) {
            DB::table('alert_marks')->insertOrIgnore(['tenant_id' => $tenantId, 'key' => $base.':sent:0', 'created_at' => $now]);

            return self::NOTIFY;
        }

        $rows = DB::table('alert_marks')->where('tenant_id', $tenantId)->where('key', 'like', self::like($base).':%')->get(['key', 'created_at']);
        $opened = $rows->firstWhere('key', $base.':open');
        $lastTold = $rows->filter(fn ($r) => str_starts_with($r->key, $base.':sent:'))->max('created_at');

        if ($lastTold !== null && $now->diffInMinutes($lastTold, true) < $cooldownMinutes) {
            return self::QUIET;
        }

        $sent = $rows->filter(fn ($r) => str_starts_with($r->key, $base.':sent:'))->count();

        if (! $rows->contains('key', $base.':escalated') && $opened !== null && $now->diffInMinutes($opened->created_at, true) >= $escalateAfterMinutes) {
            if (DB::table('alert_marks')->insertOrIgnore(['tenant_id' => $tenantId, 'key' => $base.':escalated', 'created_at' => $now]) === 1) {
                DB::table('alert_marks')->insertOrIgnore(['tenant_id' => $tenantId, 'key' => $base.':sent:'.$sent, 'created_at' => $now]);

                return self::ESCALATE;
            }

            return self::QUIET;
        }

        return DB::table('alert_marks')->insertOrIgnore(['tenant_id' => $tenantId, 'key' => $base.':sent:'.$sent, 'created_at' => $now]) === 1 ? self::NOTIFY : self::QUIET;
    }

    /** True when an open episode was closed: the problem went away, and its return will be told again. */
    public static function recover(string $key): bool
    {
        $tenantId = app(TenantContext::class)->id();

        if ($tenantId === null) {
            return false;
        }

        $base = 'al:'.mb_substr($key, 0, 150);

        if (! DB::table('alert_marks')->where('tenant_id', $tenantId)->where('key', $base.':open')->exists()) {
            return false;
        }

        // History stays: every row of the episode moves under a stamp, which frees the live keys for the next one.
        $stamp = now()->format('YmdHis').random_int(10, 99);

        DB::table('alert_marks')->where('tenant_id', $tenantId)->where('key', 'like', self::like($base).':%')->orderBy('id')->get(['id', 'key'])
            ->each(fn ($row) => DB::table('alert_marks')->where('id', $row->id)->update(['key' => 'alc:'.$stamp.':'.mb_substr(substr($row->key, strlen($base) + 1), 0, 20).':'.mb_substr($base, 3, 140)]));

        return true;
    }

    /** Whether the problem is open right now, for a screen that shows it. */
    public static function isOpen(string $key): bool
    {
        $tenantId = app(TenantContext::class)->id();

        return $tenantId !== null && DB::table('alert_marks')->where('tenant_id', $tenantId)->where('key', 'al:'.mb_substr($key, 0, 150).':open')->exists();
    }

    /**
     * The keys of every open episode that starts with `$prefix`, so a sweep can close the ones whose problem is gone
     * without asking the table once per lead.
     *
     * @return list<string> keys as they were given to `raise`
     */
    public static function openKeys(string $prefix, int $limit = 1000): array
    {
        $tenantId = app(TenantContext::class)->id();

        if ($tenantId === null) {
            return [];
        }

        return DB::table('alert_marks')->where('tenant_id', $tenantId)->where('key', 'like', self::like('al:'.$prefix).'%:open')
            ->orderBy('id')->limit($limit)->pluck('key')
            ->map(fn ($key) => substr((string) $key, 3, -5))->values()->all();
    }

    private static function like(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }
}
