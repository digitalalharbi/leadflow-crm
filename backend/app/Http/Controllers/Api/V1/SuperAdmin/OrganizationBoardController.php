<?php

namespace App\Http\Controllers\Api\V1\SuperAdmin;

use App\Domain\Billing\Entitlements;
use App\Domain\Queues\QueueBoard;
use App\Http\Controllers\Controller;
use App\Models\Plan;
use App\Models\Tenant;
use App\Support\ApiResponse;
use App\Support\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The platform owner's board of organizations: one card each, with plan, seats against the allowance, a fourteen-day
 * pulse of inbound leads, a health state and a renewal state. Read-only; suspending and resuming go through the
 * existing tenant update, which already ends sessions and writes the platform audit row.
 *
 * Health and renewal are disjoint and exhaustive, and the counts are taken over the same list the cards come from, so
 * a chip's number is the number of cards it opens. A figure that cannot be known (no end date, no limit) is null.
 */
class OrganizationBoardController extends Controller
{
    public const HEALTH = ['healthy', 'quiet', 'attention', 'suspended'];

    public const RENEWAL = ['lapsed', 'soon', 'later', 'open'];

    public const STATUS = ['active', 'trialing', 'past_due', 'suspended', 'cancelled', 'expired', 'disabled'];

    private const PULSE_DAYS = 14;

    public function __construct(private TenantContext $context) {}

    public function index(Request $request)
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'plan' => ['nullable', 'string', 'max:40'],
            'health' => ['nullable', 'in:'.implode(',', self::HEALTH)],
            'renewal' => ['nullable', 'in:'.implode(',', self::RENEWAL)],
            // The subscription status and the "new in 30 days" window the business board counts, so its numbers open the same list.
            'status' => ['nullable', 'in:'.implode(',', self::STATUS)],
            'new' => ['nullable', 'boolean'],
            // `priority` ranks every company (not only the loaded page) by what needs the owner now, before it is paged.
            'sort' => ['nullable', 'in:name,priority'],
            // One reason a company needs the owner (plan or service). The chip counts are the lengths of these lists.
            'reason' => ['nullable', 'in:lapsed,past_due,over_limit,ending_soon,quiet,sign_in,sync_failed,webhook_failed,mail_failed,queue_failed'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        // Platform reads deliberately span companies: every aggregate below is grouped by tenant_id explicitly.
        return $this->context->withoutScope(function () use ($filters) {
            $tenants = Tenant::query()->with(['branding', 'subscriptionPlan', 'owner'])->orderBy('name')->get();
            $ids = $tenants->pluck('id')->all();

            $seats = $this->seatsByTenant($ids);
            $pulse = $this->pulseByTenant($ids);
            $projects = DB::table('projects')->whereIn('tenant_id', $ids)->whereNull('deleted_at')
                ->groupBy('tenant_id')->selectRaw('tenant_id, count(*) as n')->pluck('n', 'tenant_id');
            $month = DB::table('leads')->whereIn('tenant_id', $ids)->whereNull('deleted_at')->where('created_at', '>=', now()->startOfMonth())
                ->groupBy('tenant_id')->selectRaw('tenant_id, count(*) as n')->pluck('n', 'tenant_id');
            $storage = DB::table('project_files')->whereIn('tenant_id', $ids)
                ->groupBy('tenant_id')->selectRaw('tenant_id, sum(size_bytes) as bytes')->pluck('bytes', 'tenant_id');
            $lastLead = DB::table('leads')->whereIn('tenant_id', $ids)->whereNull('deleted_at')
                ->groupBy('tenant_id')->selectRaw('tenant_id, max(created_at) as last_at')->pluck('last_at', 'tenant_id');

            $trouble = $this->serviceTrouble($ids);
            $failedJobs = $this->failedJobsByTenant($ids);

            $cards = $tenants->map(fn (Tenant $tenant) => $this->card(
                $tenant,
                $seats[$tenant->id] ?? 0,
                $pulse[$tenant->id] ?? array_fill(0, self::PULSE_DAYS, 0),
                $lastLead[$tenant->id] ?? null,
                [
                    'projects' => (int) ($projects[$tenant->id] ?? 0),
                    'leads_per_month' => (int) ($month[$tenant->id] ?? 0),
                    'storage_mb' => round(((int) ($storage[$tenant->id] ?? 0)) / 1048576, 1),
                ],
                $trouble[$tenant->id] ?? [],
                $failedJobs[$tenant->id] ?? null,
            ));

            $search = mb_strtolower(trim((string) ($filters['search'] ?? '')));
            $searched = $search === '' ? $cards : $cards->filter(fn ($c) => str_contains(mb_strtolower($c['name'].' '.$c['slug']), $search));
            $searched = isset($filters['status']) ? $searched->where('status', $filters['status']) : $searched;
            $searched = ! empty($filters['new']) ? $searched->filter(fn ($c) => $c['created_at'] !== null && Carbon::parse($c['created_at'])->gte(now()->subDays(30))) : $searched;

            // Each chip row is counted over the cards the other rows already narrowed, so a number is what it opens.
            $byPlan = fn (Collection $set) => isset($filters['plan']) ? $set->where('plan.key', $filters['plan']) : $set;
            $byHealth = fn (Collection $set) => isset($filters['health']) ? $set->where('health', $filters['health']) : $set;
            $byRenewal = fn (Collection $set) => isset($filters['renewal']) ? $set->where('renewal.state', $filters['renewal']) : $set;

            $byReason = fn (Collection $set) => isset($filters['reason']) ? $set->filter(fn ($c) => in_array($filters['reason'], $c['reasons'], true)) : $set;

            $list = $byReason($byRenewal($byHealth($byPlan($searched))));
            $list = (($filters['sort'] ?? 'name') === 'priority'
                ? $list->sort(fn ($a, $b) => [$b['priority'], $a['name']] <=> [$a['priority'], $b['name']])
                : $list)->values();

            $perPage = (int) ($filters['per_page'] ?? 24);
            $page = (int) ($filters['page'] ?? 1);

            return ApiResponse::success([
                'cards' => $list->slice(($page - 1) * $perPage, $perPage)->values(),
                'meta' => ['total' => $list->count(), 'page' => $page, 'per_page' => $perPage, 'last_page' => max(1, (int) ceil($list->count() / $perPage))],
                'counts' => [
                    'health' => $this->tally($byRenewal($byPlan($searched)), 'health', self::HEALTH),
                    'renewal' => $this->tally($byHealth($byPlan($searched)), 'renewal.state', self::RENEWAL),
                    'plans' => $this->tally($byRenewal($byHealth($searched)), 'plan.key'),
                    'reasons' => $this->reasonTally($byRenewal($byHealth($byPlan($searched)))),
                    'all' => $searched->count(),
                ],
                'plans' => $this->catalogue($tenants),
            ]);
        });
    }

    private const WEIGHTS = [
        'lapsed' => 100, 'past_due' => 90, 'over_limit' => 80, 'sign_in' => 85, 'queue_failed' => 75, 'sync_failed' => 70,
        'webhook_failed' => 65, 'ending_soon' => 60, 'mail_failed' => 55, 'quiet' => 30,
    ];

    /** @param Collection<int, array<string, mixed>> $set @return array<string, int> */
    private function reasonTally(Collection $set): array
    {
        $out = [];
        foreach (array_keys(self::WEIGHTS) as $key) {
            $out[$key] = $set->filter(fn ($c) => in_array($key, $c['reasons'], true))->count();
        }

        return $out;
    }

    /**
     * What each company's own services report over the last seven days, for every listed company at once (the whole
     * set is read before the board is ranked and paged). A reason is present only when the newest event says it is
     * still broken: a failure followed by a success is not counted. A company with no such event gets no reason,
     * never a zero. Only counts and kinds are read; payloads, messages and credentials are not.
     *
     * @param  list<int>  $ids
     * @return array<int, list<string>>
     */
    private function serviceTrouble(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $since = now()->subDays(7);
        $out = [];
        $mark = function ($tenantId, string $reason) use (&$out) {
            $out[(int) $tenantId][] = $reason;
        };

        // Ad platform sign-in: an active connection whose last error is a sign-in class, or whose grant already ran out.
        DB::table('ad_connections')->whereIn('tenant_id', $ids)->where('is_active', true)
            ->get(['tenant_id', 'last_error', 'config'])->each(function ($c) use ($mark) {
                $config = is_string($c->config) ? (json_decode($c->config, true) ?: []) : (array) $c->config;
                $ended = ($at = $config['expires_at'] ?? null) && strtotime((string) $at) !== false && strtotime((string) $at) < time();
                if ($ended || (filled($c->last_error) && ServiceHealthController::classify((string) $c->last_error) === 'sign_in')) {
                    $mark($c->tenant_id, 'sign_in');
                }
            });

        // Lead pulls: the newest run of each connection failed.
        DB::table('integration_sync_runs as r')->whereIn('r.tenant_id', $ids)->where('r.ran_at', '>=', $since)
            ->whereRaw('r.id = (select max(x.id) from integration_sync_runs x where x.integration_id = r.integration_id and x.ran_at >= ?)', [$since])
            ->whereNotNull('r.error')->distinct()->pluck('r.tenant_id')->each(fn ($t) => $mark($t, 'sync_failed'));

        // Webhook and mail: the newest delivery is a failure, not merely one failure somewhere in the week.
        foreach ([
            ['webhook_logs', 'received_at', 'failed', 'webhook_failed', 'accepted'],
            ['email_deliveries', 'created_at', 'failed', 'mail_failed', 'sent'],
        ] as [$table, $time, $bad, $reason, $good]) {
            DB::table($table)->whereIn('tenant_id', $ids)->where($time, '>=', $since)
                ->groupBy('tenant_id')
                ->selectRaw("tenant_id, max($time) filter (where status = ?) as bad_at, max($time) filter (where status = ?) as good_at", [$bad, $good])
                ->get()->each(function ($row) use ($mark, $reason) {
                    if ($row->bad_at !== null && ($row->good_at === null || $row->bad_at > $row->good_at)) {
                        $mark($row->tenant_id, $reason);
                    }
                });
        }

        // Jobs that failed for good in the board's window and are still failed (a retry removes the row). Only the tag
        // column is read: failures before the tag existed are unattributed and count for no company.
        foreach (array_keys($this->failedJobsByTenant($ids)) as $tenantId) {
            $mark($tenantId, 'queue_failed');
        }

        return $out;
    }

    /** @param list<int> $ids @return array<int, int> failed jobs in the window per company; companies with none are absent */
    private function failedJobsByTenant(array $ids): array
    {
        if ($ids === [] || ! Schema::hasColumn('failed_jobs', 'tenant_id')) {
            return [];
        }

        return DB::table('failed_jobs')->whereIn('tenant_id', $ids)->where('failed_at', '>=', now()->subDays(QueueBoard::WINDOW_DAYS))
            ->groupBy('tenant_id')->selectRaw('tenant_id, count(*) as n')->pluck('n', 'tenant_id')->map(fn ($n) => (int) $n)->all();
    }

    /** @return array<int, int> */
    private function seatsByTenant(array $ids): array
    {
        return DB::table('users')->whereIn('tenant_id', $ids)->where('is_active', true)->whereNull('deleted_at')
            ->whereNotIn('role', config('billing.seatless_roles'))
            ->groupBy('tenant_id')->selectRaw('tenant_id, count(*) as n')->pluck('n', 'tenant_id')
            ->map(fn ($n) => (int) $n)->all();
    }

    /** Inbound leads per day for the last fourteen days, oldest first, per company. @return array<int, list<int>> */
    private function pulseByTenant(array $ids): array
    {
        $start = now()->subDays(self::PULSE_DAYS - 1)->startOfDay();

        $rows = DB::table('leads')->whereIn('tenant_id', $ids)->whereNull('deleted_at')->where('created_at', '>=', $start)
            ->groupBy('tenant_id', DB::raw('created_at::date'))
            ->selectRaw('tenant_id, created_at::date as day, count(*) as n')->get();

        $out = [];
        foreach ($rows as $row) {
            $index = (int) $start->copy()->startOfDay()->diffInDays(Carbon::parse($row->day)->startOfDay(), false);
            if ($index >= 0 && $index < self::PULSE_DAYS) {
                $out[$row->tenant_id] ??= array_fill(0, self::PULSE_DAYS, 0);
                $out[$row->tenant_id][$index] += (int) $row->n;
            }
        }

        return $out;
    }

    /** @param list<string> $serviceTrouble */
    private function card(Tenant $tenant, int $seatsUsed, array $pulse, ?string $lastLeadAt, array $used, array $serviceTrouble = [], ?int $failedJobs = null): array
    {
        $entitlements = Entitlements::for($tenant);
        $plan = $entitlements->plan();
        $seatLimit = $entitlements->seatLimit();
        $state = $tenant->lifecycleState();
        $recent = array_sum($pulse);
        $usage = collect($used)->map(fn ($value, $key) => ['used' => $value, 'limit' => $entitlements->limit($key)])->all();
        $overSeats = ($seatLimit !== null && $seatsUsed > $seatLimit)
            || collect($usage)->contains(fn ($row) => $row['limit'] !== null && $row['used'] > $row['limit']);

        $renewal = $this->renewal($tenant, $state);

        // Suspended first, then what needs the owner's hand, then what is merely quiet; the rest is fine.
        $health = match (true) {
            ! $tenant->is_active => 'suspended',
            in_array($state, ['trial_expired', 'expired', 'past_due'], true) || $overSeats => 'attention',
            $recent === 0 && $tenant->created_at !== null && $tenant->created_at->lt(now()->subDays(self::PULSE_DAYS)) => 'quiet',
            default => 'healthy',
        };

        // What needs the owner, worst first. A suspended company is a decision already taken, so it ranks last.
        $reasons = $tenant->is_active ? array_keys(array_filter([
            'lapsed' => in_array($state, ['trial_expired', 'expired'], true) || $renewal['state'] === 'lapsed' && ! in_array($tenant->subscription_status, ['cancelled', 'suspended'], true),
            'past_due' => $state === 'past_due',
            'over_limit' => $overSeats,
            'ending_soon' => $renewal['state'] === 'soon',
            'quiet' => $health === 'quiet',
        ])) : [];
        // What the company's own services say: the same events the platform owner would otherwise read in four other screens.
        $reasons = $tenant->is_active ? array_values(array_unique([...$reasons, ...$serviceTrouble])) : [];
        $weights = self::WEIGHTS;
        usort($reasons, fn ($a, $b) => $weights[$b] <=> $weights[$a]);
        $priority = $reasons === [] ? 0 : max(array_map(fn ($r) => $weights[$r], $reasons)) + count($reasons);

        return [
            'priority' => $priority,
            'reasons' => $reasons,
            'failed_jobs' => $failedJobs,
            'id' => $tenant->uuid,
            'name' => $tenant->name,
            'slug' => $tenant->slug,
            'system_name' => $tenant->branding?->system_name,
            'logo_url' => $tenant->branding?->logo_url,
            'color' => $tenant->branding?->primary_color,
            'plan' => ['key' => $tenant->plan, 'name' => $plan?->name],
            'is_active' => (bool) $tenant->is_active,
            'status' => $tenant->subscription_status,
            'state' => $state,
            'health' => $health,
            'seats' => ['used' => $seatsUsed, 'limit' => $seatLimit],
            'usage' => $usage,
            'pulse' => $pulse,
            'leads_14d' => $recent,
            'last_lead_at' => $lastLeadAt ? Carbon::parse($lastLeadAt)->toIso8601String() : null,
            'renewal' => $renewal,
            'created_at' => $tenant->created_at?->toIso8601String(),
        ];
    }

    /** Where the paid or trial period stands. `open` means no end date is set — shown as a dash, never as a number. */
    private function renewal(Tenant $tenant, string $state): array
    {
        $kind = $tenant->subscription_status === 'trialing' ? 'trial' : 'paid';
        $ends = $kind === 'trial' ? $tenant->trial_ends_at : $tenant->subscription_ends_at;

        if (in_array($state, ['trial_expired', 'expired'], true) || in_array($tenant->subscription_status, ['cancelled', 'suspended'], true)) {
            return ['kind' => $kind, 'state' => 'lapsed', 'ends_at' => $ends?->toIso8601String(), 'days_left' => null];
        }

        if ($ends === null) {
            return ['kind' => $kind, 'state' => 'open', 'ends_at' => null, 'days_left' => null];
        }

        $days = (int) ceil(now()->floatDiffInDays($ends, false));

        return [
            'kind' => $kind,
            'state' => $days <= 0 ? 'lapsed' : ($days <= 7 ? 'soon' : 'later'),
            'ends_at' => $ends->toIso8601String(),
            'days_left' => max(0, $days),
        ];
    }

    /** Every plan in the catalogue (even with no company on it yet) plus keys companies still hold that it no longer lists. */
    private function catalogue(Collection $tenants): array
    {
        $plans = Plan::query()->orderBy('sort_order')->orderBy('id')->get();
        $known = $plans->pluck('key')->all();

        $list = $plans->map(fn (Plan $p) => [
            'key' => $p->key, 'name' => $p->name, 'price_monthly' => $p->price_monthly, 'currency' => $p->currency,
            'included_seats' => (int) $p->included_seats, 'limits' => $p->limits, 'features' => $p->features, 'is_active' => (bool) $p->is_active,
        ])->all();

        foreach ($tenants->pluck('plan')->filter()->unique()->diff($known) as $orphan) {
            $list[] = ['key' => $orphan, 'name' => null, 'price_monthly' => null, 'currency' => null, 'included_seats' => null, 'limits' => null, 'features' => [], 'is_active' => false];
        }

        return $list;
    }

    /** @return array<string, int> */
    private function tally(Collection $cards, string $path, ?array $keys = null): array
    {
        $counts = $cards->countBy(fn ($c) => data_get($c, $path))->all();

        return $keys === null ? $counts : collect($keys)->mapWithKeys(fn ($k) => [$k => (int) ($counts[$k] ?? 0)])->all();
    }
}
