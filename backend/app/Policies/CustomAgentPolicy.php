<?php

namespace App\Policies;

use App\Models\CustomAgent;
use App\Models\Lead;
use App\Models\User;

/** Writing an agent decides what runs unattended, so only an administrator does it; anyone who sees agents may read them. */
class CustomAgentPolicy
{
    public function viewAny(User $user): bool
    {
        return ! $user->isProjectScoped() && $user->can('export', Lead::class);
    }

    public function manage(User $user, ?CustomAgent $agent = null): bool
    {
        return $user->isAdmin() && ($agent === null || $user->belongsToTenant($agent->tenant_id));
    }
}
