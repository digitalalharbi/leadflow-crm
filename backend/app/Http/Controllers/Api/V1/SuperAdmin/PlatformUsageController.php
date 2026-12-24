<?php

namespace App\Http\Controllers\Api\V1\SuperAdmin;

use App\Domain\Billing\UsageMeter;
use App\Domain\Platform\AiQuota;
use App\Http\Controllers\Controller;
use App\Models\AiUsage;
use App\Models\Tenant;
use App\Support\ApiResponse;
use App\Support\TenantContext;

/**
 * Consumption for the platform owner: each company's plan meters (seats, projects, leads, storage) beside its use of
 * the platform's AI key this month, and the two AI ceilings that decide whether a call is served (the plan's quota and
 * the platform's own monthly cap). Counts only: no prompt, no answer. Changing a quota goes through the settings route,
 * which audits it; this route only reads.
 */
class PlatformUsageController extends Controller
{
    public function __construct(private TenantContext $context, private AiQuota $quota) {}

    public function index()
    {
        return $this->context->withoutScope(function () {
            $month = now()->format('Y-m');
            $usage = AiUsage::withoutGlobalScopes()->where('month', $month)->get()->keyBy('tenant_id');

            $rows = Tenant::with('subscriptionPlan')->where('is_active', true)->orderBy('name')->limit(300)->get()->map(function (Tenant $tenant) use ($usage) {
                $ai = $usage[$tenant->id] ?? null;
                $limit = $this->quota->limit($tenant);

                return [
                    'id' => $tenant->uuid,
                    'name' => $tenant->name,
                    'plan' => $tenant->subscriptionPlan?->key ?? $tenant->plan,
                    'ai' => [
                        'used' => (int) ($ai->calls ?? 0),
                        'limit' => $limit > 0 ? $limit : null,
                        'input_tokens' => (int) ($ai->input_tokens ?? 0),
                        'output_tokens' => (int) ($ai->output_tokens ?? 0),
                        'reason' => $this->quota->refusal($tenant),
                    ],
                    'meters' => UsageMeter::for($tenant)->summary(),
                ];
            })->sortByDesc(fn (array $row) => $row['ai']['used'])->values();

            $quotas = json_decode((string) config('services.anthropic.plan_quotas'), true);

            return ApiResponse::success([
                'month' => $month,
                'ai' => [
                    'state' => $this->quota->serviceState(),
                    'monthly_call_cap' => ((int) config('services.anthropic.monthly_call_cap')) ?: null,
                    'platform_calls' => $this->quota->platformCalls(),
                    'plan_quotas' => is_array($quotas) ? array_map('intval', $quotas) : [],
                ],
                'workspaces' => $rows,
            ]);
        });
    }
}
