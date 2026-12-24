<?php

namespace App\Policies;

use App\Models\LandingDomain;
use App\Models\User;

/** A domain is a claim to speak as a company's address: a manager's call, like the page it would carry. */
class LandingDomainPolicy
{
    public function viewAny(User $user): bool
    {
        return ! $user->isSuperAdmin();
    }

    public function view(User $user, LandingDomain $domain): bool
    {
        return $user->belongsToTenant($domain->tenant_id);
    }

    public function create(User $user): bool
    {
        return $user->isAdmin() || $user->isManager();
    }

    public function update(User $user, LandingDomain $domain): bool
    {
        return $user->belongsToTenant($domain->tenant_id) && ($user->isAdmin() || $user->isManager());
    }

    public function delete(User $user, LandingDomain $domain): bool
    {
        return $this->update($user, $domain);
    }
}
