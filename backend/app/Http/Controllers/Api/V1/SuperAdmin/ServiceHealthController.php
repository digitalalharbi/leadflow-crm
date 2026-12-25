<?php

namespace App\Http\Controllers\Api\V1\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\AdConnection;
use App\Support\ApiResponse;
use App\Support\TenantContext;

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
        $rows = $this->context->withoutScope(fn () => AdConnection::withoutGlobalScopes()->get(['platform', 'mode', 'is_active', 'last_test_ok_at', 'last_sync_ok_at', 'last_error']));

        $platforms = $rows->groupBy('platform')->map(function ($group, string $platform) {
            $active = $group->where('is_active', true);
            $failing = $active->filter(fn ($c) => filled($c->last_error));
            $classes = $failing->map(fn ($c) => self::classify((string) $c->last_error))->countBy()->all();
            $total = $active->count();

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
            ];
        })->sortByDesc('failing')->values();

        return ApiResponse::success(['platforms' => $platforms]);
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
}
