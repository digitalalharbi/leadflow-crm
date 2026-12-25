<?php

namespace App\Http\Controllers\Api\V1\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\AdConnection;
use App\Support\ApiResponse;
use App\Support\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * How each ad platform is doing across every workspace, for the platform owner: how many connections are live and how
 * many are only a rehearsal (sandbox), when the last good sync and test were, how many failed and what kind of failure
 * it was. The kind is a class (sign-in, rate, network, other) read from the stored message; the message itself, which
 * may carry a workspace's account names, never leaves the server. Counts only: no workspace is named.
 */
class ServiceHealthController extends Controller
{
    public function __construct(private TenantContext $context) {}

    public function index()
    {
        $rows = $this->context->withoutScope(fn () => AdConnection::withoutGlobalScopes()->get(['platform', 'mode', 'is_active', 'last_test_ok_at', 'last_sync_ok_at', 'last_error', 'config', 'credentials']));

        $platforms = $rows->groupBy('platform')->map(function ($group, string $platform) {
            $active = $group->where('is_active', true);
            $failing = $active->filter(fn ($c) => filled($c->last_error));
            $classes = $failing->map(fn ($c) => self::classify((string) $c->last_error))->countBy()->all();
            $total = $active->count();
            // Only the date a grant runs out is read: `config.expires_at`, which AdOAuth::store writes at every approval and
            // renewal (older rows kept it in the credentials). Nothing else of the credentials is looked at or returned.
            $expiries = $active->map(fn ($c) => data_get($c->config, 'expires_at') ?? data_get($c->credentials, 'expires_at'))->filter()->map(fn ($v) => strtotime((string) $v) ?: null)->filter();

            return [
                'platform' => $platform,
                'connections' => $total,
                'live' => $active->where('mode', 'live')->count(),
                'sandbox' => $active->where('mode', 'sandbox')->count(),
                'failing' => $failing->count(),
                'error_rate' => $total > 0 ? round($failing->count() / $total, 3) : null,
                'error_classes' => $classes,
                'last_sync_ok_at' => $active->pluck('last_sync_ok_at')->filter()->max()?->toIso8601String(),
                'last_test_ok_at' => $active->pluck('last_test_ok_at')->filter()->max()?->toIso8601String(),
                // The soonest known expiry across connections, or null when none of them records one (shown as a dash, not as never).
                'token_expires_at' => $expiries->isEmpty() ? null : date('c', (int) $expiries->min()),
                'tokens_expiring' => $expiries->isEmpty() ? null : $expiries->filter(fn ($t) => $t < time() + 7 * 86400)->count(),
            ];
        })->sortByDesc('failing')->values();

        return ApiResponse::success(['platforms' => $platforms, 'signatures' => $this->signatures(), 'sending' => $this->sending()]);
    }

    public static function classify(string $message): string
    {
        $m = mb_strtolower($message);

        return match (true) {
            (bool) preg_match('/token|oauth|auth|unauthori|expired|permission|credential|401|403|190/', $m) => 'sign_in',
            (bool) preg_match('/rate|limit|too many|429|quota|throttl/', $m) => 'rate',
            (bool) preg_match('/timeout|timed out|connection|network|dns|resolve|5\d\d|unavailable/', $m) => 'network',
            default => 'other',
        };
    }

    /**
     * Webhook deliveries refused for a bad signature or an unknown sender over the last seven days, across every workspace.
     * Null when no webhook delivery of any kind arrived in that time, so "nothing came" is not read as "nothing was refused".
     */
    private function signatures(): array
    {
        if (! Schema::hasTable('whatsapp_events')) {
            return ['rejected_7d' => null];
        }
        $since = now()->subDays(7);
        $seen = DB::table('whatsapp_events')->where('created_at', '>=', $since)->exists()
            || DB::table('whatsapp_events')->where('last_seen_at', '>=', $since)->exists();

        return ['rejected_7d' => $seen
            ? (int) DB::table('whatsapp_events')->where('event_type', 'rejected')->where(fn ($q) => $q->where('last_seen_at', '>=', $since)->orWhere('created_at', '>=', $since))->sum('occurrences')
            : null];
    }

    /**
     * The platform's own outgoing mail over seven days: how much went, how much failed, and whether the sign-in to the
     * mail server is what keeps failing. Null state when nothing was sent in the window.
     */
    private function sending(): array
    {
        $since = now()->subDays(7);
        $rows = DB::table('email_deliveries')->where('created_at', '>=', $since);
        $sent = (clone $rows)->where('status', 'sent')->count();
        $failed = (clone $rows)->where('status', 'failed')->count();
        if ($sent + $failed === 0) {
            return ['state' => null, 'sent_7d' => null, 'failed_7d' => null];
        }
        $lastAuthFail = (clone $rows)->where('status', 'failed')->where('last_error', 'like', '%authenticate%')->max('created_at');
        $sentAfter = $lastAuthFail ? DB::table('email_deliveries')->where('status', 'sent')->where('created_at', '>', $lastAuthFail)->exists() : true;

        return [
            'state' => ($lastAuthFail && ! $sentAfter) ? 'failing' : ($failed > 0 ? 'degraded' : 'ok'),
            'sent_7d' => $sent,
            'failed_7d' => $failed,
        ];
    }
}
