<?php

namespace App\Support;

use Closure;
use Illuminate\Support\Facades\Cache;

/**
 * The only way a request's computed answer is cached.
 *
 * A key with no workspace in it would hand one customer's numbers to the next, so there is no way here to write one:
 * the key always carries the tenant, and the narrowing the request is under (company, project, partner) — two people of
 * one workspace who may see different things never share an entry. With no workspace bound nothing is cached at all.
 */
class TenantCache
{
    public static function key(string $name): ?string
    {
        $tenantId = app(TenantContext::class)->id();

        if ($tenantId === null) {
            return null;
        }

        $company = app(CompanyContext::class);
        $project = app(ProjectContext::class);

        $scope = md5(json_encode([
            $company->ids(), $company->allowed(),
            $project->ids(), $project->listed(), $project->partnerId(),
        ]));

        return "tenant:{$tenantId}:{$scope}:{$name}";
    }

    /** @template T @param Closure():T $compute @return T */
    public static function remember(string $name, int $seconds, Closure $compute): mixed
    {
        $key = self::key($name);

        if ($key === null || $seconds <= 0) {
            return $compute();
        }

        return Cache::remember($key, $seconds, $compute);
    }
}
