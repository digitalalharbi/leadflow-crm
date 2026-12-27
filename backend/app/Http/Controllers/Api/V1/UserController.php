<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Access\Permissions;
use App\Domain\Billing\PlanLimits;
use App\Domain\Mail\AccountEmail;
use App\Enums\LeadStatus;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\AccessRole;
use App\Models\Invitation;
use App\Models\Lead;
use App\Models\Partner;
use App\Models\PasswordLink;
use App\Models\Project;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Leads\PhoneLanguage;
use App\Support\ApiResponse;
use App\Support\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

class UserController extends Controller
{
    public function __construct(private AuditLogger $audit) {}

    public function index(Request $request)
    {
        $this->authorize('viewAny', User::class);

        $users = User::query()
            ->where('tenant_id', $request->user()->tenant_id)
            ->with(['projects:projects.id,projects.uuid', 'partner:partners.id,partners.uuid,partners.name'])
            ->withCount('assignedLeads as leads_count')
            ->withMax('tokens', 'last_used_at')
            ->when($request->filled('role'), fn ($q) => $q->where('role', $request->input('role')))
            ->when($request->filled('search'), fn ($q) => $q->where(fn ($s) => $s
                ->where('name', 'ilike', '%'.$request->input('search').'%')
                ->orWhere('email', 'ilike', '%'.$request->input('search').'%')))
            ->orderBy('name')
            ->get();

        return ApiResponse::success([
            'users' => UserResource::collection($users),
            /*
             * The languages worth claiming, served rather than hardcoded in the
             * interface: a rep can only be matched on a language the system can
             * read off a number, so the screen offers exactly that list and
             * grows with it instead of drifting behind it.
             */
            'languages' => PhoneLanguage::known(),
        ]);
    }

    /** Lightweight list for assignment dropdowns — available to every role. */
    public function assignable(Request $request)
    {
        $users = User::query()
            ->where('tenant_id', $request->user()->tenant_id)
            ->where('is_active', true)
            ->whereIn('role', [Role::Admin->value, Role::Manager->value, Role::Sales->value])
            ->orderBy('name')
            ->get(['id', 'uuid', 'name', 'role']);

        return ApiResponse::success([
            'users' => $users->map(fn ($u) => [
                'id' => $u->uuid,
                'name' => $u->name,
                'role' => $u->role?->value,
            ]),
        ]);
    }

    public function store(Request $request)
    {
        $this->authorize('create', User::class);

        $tenantId = $request->user()->tenant_id;

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => [
                'required', 'email', 'max:255',
                Rule::unique('users', 'email')->where('tenant_id', $tenantId)->whereNull('deleted_at'),
            ],
            'password' => ['required', 'string', 'min:8'],
            'role' => ['required_without:access_role_id', Rule::in(Role::tenantRoles())],
            // A role the workspace built; it brings the built-in role it behaves like.
            'access_role_id' => ['sometimes', 'nullable', 'uuid'],
            'phone' => ['nullable', 'string', 'max:32'],
            'project_ids' => ['sometimes', 'array', 'max:200'],
            'all_projects' => ['sometimes', 'boolean'],
            'project_ids.*' => ['uuid'],
            'partner_id' => ['sometimes', 'nullable', 'uuid'],
        ]);

        $this->applyAccessRole($data, $tenantId);

        PlanLimits::ensureSeatFor(app(TenantContext::class)->get(), $data['role']);

        $user = User::create([
            'tenant_id' => $tenantId,
            'name' => $data['name'],
            'email' => strtolower($data['email']),
            'password' => $data['password'],
            'role' => $data['role'],
            'access_role_id' => $data['access_role_id'] ?? null,
            'phone' => $data['phone'] ?? null,
            'partner_id' => $this->partnerId($data),
            'all_projects' => $data['all_projects'] ?? true,
            'is_active' => true,
        ]);

        $this->giveProjects($request, $user, $data['project_ids'] ?? null);

        $this->audit->log('user.created', $request->user(), $user, ['role' => $data['role'], 'after' => ['role' => $data['role'], 'is_active' => true]]);

        return ApiResponse::created(['user' => new UserResource($user->load('projects:projects.id,projects.uuid'))]);
    }

    public function update(Request $request, string $uuid)
    {
        $user = User::where('tenant_id', $request->user()->tenant_id)->where('uuid', $uuid)->firstOrFail();

        /*
         * Two authorities, not one. Changing somebody's account takes an admin;
         * saying how their team's leads are shared out takes a manager, which
         * is a different and smaller thing — so a request that only touches the
         * second is judged by the second.
         */
        $routing = ['covers_cities', 'assignment_weight', 'speaks', 'handles', 'max_open_leads', 'team', 'work_days', 'work_starts_at', 'work_ends_at'];
        $touched = array_keys($request->all());

        $this->authorize(
            $touched !== [] && array_diff($touched, $routing) === [] ? 'routeWork' : 'update',
            $user,
        );

        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'email' => [
                'sometimes', 'email', 'max:255',
                Rule::unique('users', 'email')
                    ->where('tenant_id', $user->tenant_id)
                    ->whereNull('deleted_at')
                    ->ignore($user->id),
            ],
            'phone' => ['nullable', 'string', 'max:32'],
            'locale' => ['nullable', 'in:ar,en'],
            'role' => ['sometimes', Rule::in(Role::tenantRoles())],
            'access_role_id' => ['sometimes', 'nullable', 'uuid'],
            'is_active' => ['sometimes', 'boolean'],
            // With a deactivation: their open leads go back to the unassigned pool instead of waiting on someone who cannot act.
            'release_leads' => ['sometimes', 'boolean'],
            // The projects a project-scoped role (project manager, client, broker) is limited to.
            'project_ids' => ['sometimes', 'array', 'max:200'],
            'all_projects' => ['sometimes', 'boolean'],
            'project_ids.*' => ['uuid'],
            // The partner a broker login belongs to: their leads and links, and nobody else's.
            'partner_id' => ['sometimes', 'nullable', 'uuid'],

            /*
             * Away until, rather than away.
             *
             * Deliberately not gated behind an admin the way `role` and
             * `is_active` are: being on leave is a fact about the person's week,
             * not a change to their account, and a rep who has to ask an admin
             * to mark it is a rep whose leads keep arriving anyway. A manager
             * can already change their team; this is less than that.
             */
            'away_until' => ['sometimes', 'nullable', 'date', 'before:+1 year'],

            /*
             * Where this rep sells, and how much of the load they carry.
             *
             * Both are workload policy rather than facts about the person, so
             * unlike `away_until` they take an admin or a manager — the guard
             * below. Empty coverage means every city and a weight of one means
             * an equal share, which is where every workspace starts.
             */
            'covers_cities' => ['sometimes', 'nullable', 'array', 'max:50'],
            'covers_cities.*' => ['string', 'max:120'],
            'assignment_weight' => ['sometimes', 'integer', 'min:1', 'max:10'],
            // A ceiling on open leads (empty: none) and the person's own working hours (empty: the workspace's).
            'max_open_leads' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:5000'],
            'team' => ['sometimes', 'nullable', 'string', 'max:60'],
            'work_days' => ['sometimes', 'nullable', 'array', 'max:7'],
            'work_days.*' => ['integer', 'min:1', 'max:7'],
            'work_starts_at' => ['sometimes', 'nullable', 'date_format:H:i'],
            'work_ends_at' => ['sometimes', 'nullable', 'date_format:H:i', 'after:work_starts_at'],
            'handles' => ['sometimes', 'nullable', 'array', 'max:5'],
            'handles.*' => ['string', 'in:buy,rent'],

            /*
             * Which languages this rep can sell in. Empty means every language,
             * same as coverage — and for the same reason, it is the workspace's
             * call rather than the rep's own: a rep who could edit their own
             * list could quietly opt out of the half of the pipeline they do
             * not want.
             *
             * Checked for shape rather than against a list of known codes. The
             * language the system infers from a number comes from a table that
             * will grow, and a validator built from today's copy of it would
             * start rejecting a claim that is true about a person.
             */
            'speaks' => ['sometimes', 'nullable', 'array', 'max:20'],
            'speaks.*' => ['string', 'regex:/^[A-Za-z]{2,3}([-_][A-Za-z]{2,4})?$/'],
        ]);

        // Only an admin changes roles, activation or project scope, and never their own role.
        if ((array_key_exists('all_projects', $data) || isset($data['role']) || array_key_exists('access_role_id', $data) || isset($data['is_active']) || array_key_exists('project_ids', $data) || array_key_exists('partner_id', $data)) && ! $request->user()->isAdmin()) {
            throw ValidationException::withMessages(['role' => ['Only an admin can change roles.']]);
        }

        /*
         * Coverage, weight and spoken languages decide who gets which
         * customer, so they are the workspace's call rather than the rep's own
         * — a rep who could widen their own weight could quietly take the whole
         * pipeline, and one who could narrow their own languages could quietly
         * leave it.
         */
        if (array_intersect($routing, array_keys($data)) !== []
            && $request->user()->cannot('routeWork', $user)) {
            throw ValidationException::withMessages([
                'assignment_weight' => ['Only an admin or a manager can change how leads are shared out.'],
            ]);
        }

        if ($user->id === $request->user()->id && array_key_exists('is_active', $data) && ! $data['is_active']) {
            throw ValidationException::withMessages(['is_active' => ['You cannot deactivate your own account.']]);
        }

        $beforeAccess = ['role' => $user->role->value, 'access_role_id' => $user->access_role_id, 'is_active' => (bool) $user->is_active];
        $this->applyAccessRole($data, $user->tenant_id);

        if ($user->id === $request->user()->id && (isset($data['role']) && $data['role'] !== $user->role->value || array_key_exists('access_role_id', $data) && $data['access_role_id'] !== $user->access_role_id)) {
            throw ValidationException::withMessages(['role' => ['You cannot change your own role.']]);
        }

        if (isset($data['email'])) {
            $data['email'] = strtolower($data['email']);
        }

        /*
         * Companies are linked by a proven email, so a new address proves nothing until its inbox answers: otherwise anyone
         * could type a stranger's address here and be offered that stranger's other companies.
         */
        $emailChanged = isset($data['email']) && $data['email'] !== $user->email;

        // The email is the way back in through a password link, so it is not somebody else's to change once they use it,
        // and not a stolen session's to change on its own.
        if ($emailChanged && $user->id !== $request->user()->id && ($user->last_login_at !== null || $user->id === app(TenantContext::class)->get()?->owner_user_id)) {
            throw ValidationException::withMessages(['email' => ['Only this person can change their email now.']]);
        }

        if ($emailChanged && $user->id === $request->user()->id && ! Hash::check((string) $request->input('current_password'), $user->password)) {
            throw ValidationException::withMessages(['current_password' => ['The current password is incorrect.']]);
        }

        $projectIds = $data['project_ids'] ?? null;
        unset($data['project_ids']);

        if (array_key_exists('partner_id', $data)) {
            $before = $user->partner_id;
            $data['partner_id'] = $this->partnerId($data);

            if ($before !== $data['partner_id']) {
                $this->audit->log('user.partner_changed', $request->user(), $user, ['before' => $before, 'after' => $data['partner_id']]);
            }
        }

        // The owner stays an active admin: only the platform hands a company to someone else.
        if ($user->id === app(TenantContext::class)->get()?->owner_user_id
            && ((isset($data['role']) && $data['role'] !== Role::Admin->value) || array_key_exists('access_role_id', $data) && $data['access_role_id'] !== null || (array_key_exists('is_active', $data) && ! $data['is_active']))) {
            throw ValidationException::withMessages(['role' => ['The workspace owner stays an active admin. Ownership is transferred by the service provider.']]);
        }

        // Reactivating someone, or moving an outside viewer onto the team, takes a seat.
        $seatless = config('billing.seatless_roles');
        $heldSeat = $user->is_active && ! in_array($user->role?->value, $seatless, true);
        $willHold = ($data['is_active'] ?? $user->is_active) && ! in_array($data['role'] ?? $user->role?->value, $seatless, true);

        if ($willHold && ! $heldSeat) {
            PlanLimits::ensureSeatFor(app(TenantContext::class)->get(), $data['role'] ?? $user->role?->value);
        }

        $previousEmail = $user->email;
        $release = (bool) ($data['release_leads'] ?? false);
        unset($data['release_leads']);
        $user->update($data);

        if ($emailChanged) {
            // To the address it was: that is the person who needs to hear about it.
            app(AccountEmail::class)->securityNotice($user, 'email_changed', $previousEmail);
            $current = $request->user()->currentAccessToken();
            // A Google link was proof of the old address only.
            $user->forceFill(['email_verified_at' => null, 'google_id' => null])->save();
            $user->tokens()->when($current instanceof PersonalAccessToken, fn ($q) => $q->whereKeyNot($current->getKey()))->delete();
            $this->audit->log('user.email_changed', $request->user(), $user, ['ip' => $request->ip()]);
        }

        if ($projectIds !== null) {
            $this->giveProjects($request, $user, $projectIds);
        }

        // A deactivated account loses every live session immediately.
        if (array_key_exists('is_active', $data) && ! $data['is_active']) {
            $user->tokens()->delete();
            $this->revokeTheirInvitations($user);
            $released = 0;

            if ($release) {
                // Only their open leads, in this company (the tenant scope applies); won and lost ones keep their owner as history.
                $released = Lead::query()->where('assigned_to', $user->id)->whereIn('status', LeadStatus::openValues())->update(['assigned_to' => null, 'assigned_at' => null]);
            }

            $this->audit->log('user.deactivated', $request->user(), $user, ($release ? ['released_leads' => $released] : []) + ['before' => ['is_active' => true], 'after' => ['is_active' => false]]);
        }

        if (isset($data['role']) || array_key_exists('access_role_id', $data)) {
            $now = $user->fresh();
            $this->audit->log('user.role_changed', $request->user(), $user, ['role' => $data['role'] ?? $user->role->value, 'access_role_id' => $data['access_role_id'] ?? null, 'before' => ['role' => $beforeAccess['role'], 'access_role_id' => $beforeAccess['access_role_id']], 'after' => ['role' => $now->role->value, 'access_role_id' => $now->access_role_id]]);
        }

        return ApiResponse::success(['user' => new UserResource($user->fresh()->load(['projects:projects.id,projects.uuid', 'partner:partners.id,partners.uuid,partners.name']))]);
    }

    /** An admin sends someone a link to set (or reset) their own password. The admin never sees or types it. */
    public function passwordLink(Request $request, string $uuid)
    {
        abort_unless($request->user()->isAdmin(), 403);
        $user = User::where('tenant_id', $request->user()->tenant_id)->where('uuid', $uuid)->where('is_active', true)->firstOrFail();

        [, $token] = PasswordLink::issue($user->email, $user->last_login_at === null ? 'setup' : 'reset', $request->ip());
        app(AccountEmail::class)->passwordLink($user->email, $user->name, $user->last_login_at === null ? 'setup' : 'reset', $token, app(TenantContext::class)->get(), $user->locale);
        $this->audit->log('user.password_link_sent', $request->user(), $user);

        return ApiResponse::success(null, 'Link sent.');
    }

    /** Someone who has left does not leave a way in behind them. */
    private function revokeTheirInvitations(User $user): void
    {
        Invitation::where('invited_by', $user->id)->whereNull('accepted_at')->whereNull('revoked_at')->update(['revoked_at' => now()]);
    }

    public function destroy(Request $request, string $uuid)
    {
        $user = User::where('tenant_id', $request->user()->tenant_id)->where('uuid', $uuid)->firstOrFail();
        $this->authorize('delete', $user);

        if ($user->id === app(TenantContext::class)->get()?->owner_user_id) {
            throw ValidationException::withMessages(['user' => ['The workspace owner cannot be removed.']]);
        }

        DB::transaction(function () use ($user) {
            $user->tokens()->delete();
            $this->revokeTheirInvitations($user);
            $user->update(['is_active' => false]);
            $user->delete();
        });

        $this->audit->log('user.deleted', $request->user(), $user, ['before' => ['role' => $user->role->value, 'access_role_id' => $user->access_role_id, 'is_active' => true], 'after' => ['removed' => true]]);

        return ApiResponse::success(null, 'User removed.');
    }

    /** A partner's uuid → id, inside this workspace only. */
    private function partnerId(array $data): ?int
    {
        return filled($data['partner_id'] ?? null) ? Partner::where('uuid', $data['partner_id'])->value('id') : null;
    }

    /**
     * A role the workspace built brings the built-in role it behaves like; choosing a built-in
     * role clears it. Resolved here so the rest of the request only sees `role` and `access_role_id`.
     *
     * @param  array<string,mixed>  $data
     */
    private function applyAccessRole(array &$data, int $tenantId): void
    {
        if (array_key_exists('access_role_id', $data) && $data['access_role_id'] !== null) {
            $custom = AccessRole::where('tenant_id', $tenantId)->where('uuid', $data['access_role_id'])->first();

            if ($custom === null) {
                throw ValidationException::withMessages(['access_role_id' => ['Unknown role.']]);
            }

            $data['role'] = $custom->base_role;
            $data['access_role_id'] = $custom->id;

            return;
        }

        if (isset($data['role']) || array_key_exists('access_role_id', $data)) {
            $data['access_role_id'] = null;
        }
    }

    /** The projects somebody is given — only this workspace's, and every change on the record. */
    private function giveProjects(Request $request, User $user, ?array $uuids): void
    {
        if ($uuids === null) {
            return;
        }

        $before = $user->projects()->pluck('projects.uuid')->all();
        $ids = Project::withoutGlobalScopes()->where('tenant_id', $user->tenant_id)->whereIn('uuid', $uuids)->pluck('id')->all();

        $user->projects()->sync($ids);

        $after = $user->projects()->pluck('projects.uuid')->all();

        if ($before !== $after) {
            $this->audit->log('user.projects_changed', $request->user(), $user, ['before' => $before, 'after' => $after]);
        }
    }

    /** Every role, and what each may do: the matrix the interface and the API both read. */
    public function roles(Request $request)
    {
        $this->authorize('viewAny', User::class);

        $built = AccessRole::where('tenant_id', $request->user()->tenant_id)->orderBy('name')->get()->map(fn (AccessRole $r) => [
            'role' => $r->key, 'id' => $r->uuid, 'custom' => true, 'label' => $r->name, 'description' => $r->description,
            'scoped' => $r->project_scoped, 'external' => $r->external, 'base_role' => $r->base_role, 'grants' => $r->grants ?? [],
        ]);

        $roles = array_merge(Permissions::matrix(), $built->all());

        // Names, descriptions and the two flags are what every screen needs to label a person. The detailed
        // permission table is only for someone who may see users (they hand roles out); anyone else gets it empty.
        if (! Permissions::has($request->user(), 'users.view')) {
            return ApiResponse::success([
                'roles' => array_map(fn (array $r) => array_merge($r, ['grants' => (object) []]), $roles),
                'resources' => [],
                'actions' => [],
            ]);
        }

        return ApiResponse::success(['roles' => $roles, 'resources' => config('permissions.resources'), 'actions' => config('permissions.actions')]);
    }
}
