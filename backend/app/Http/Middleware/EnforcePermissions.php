<?php

namespace App\Http\Middleware;

use App\Domain\Access\AccessResolver;
use App\Domain\Access\RoutePermission;
use App\Domain\Access\WorkspaceModules;
use App\Enums\Role;
use App\Models\Project;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The API's half of "hide it AND block it".
 *
 * For the specialised roles (and any role a workspace built) every request must be granted by the
 * permission table; a route no area claims is refused, so a new endpoint starts closed to them
 * rather than open. The long-standing roles keep their policies — the table never widens them —
 * but what their workspace has explicitly taken away is refused here too.
 */
class EnforcePermissions
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null || $user->role === null) {
            return $next($request);
        }

        if ($this->refuses($request)) {
            return response()->json([
                'success' => false,
                'data' => null,
                'message' => 'Your role does not include this.',
                'errors' => null,
            ], 403);
        }

        return $next($request);
    }

    /**
     * Whether the permission table closes this request to the person it is for. One answer for the screen and for the
     * assistant: an AI client that files a proposal on a person's behalf is asked the same question as that person's own request.
     */
    public function refuses(Request $request): bool
    {
        $user = $request->user();

        if ($user === null || $user->role === null) {
            return false;
        }

        $matrix = $user->usesMatrix();
        $needs = RoutePermission::for($request);

        // Anybody may update their own profile (away until, locale): it is not a change to the team.
        if ($request->isMethod('PATCH') && $request->route('uuid') !== null && $request->route('uuid') === $user->uuid && str_starts_with($request->path(), 'api/v1/users/')) {
            return false;
        }

        if ($needs === '') {
            return false;
        }

        $access = AccessResolver::resolve($user, $this->projectId($request));

        $refused = $matrix ? ($needs === null || ! $access->has($needs)) : ($needs !== null && in_array($needs, $access->denied, true));

        if (! $refused && ! $matrix && $user->role === Role::Sales && RoutePermission::closedToRep($request)) {
            $refused = true;
        }

        // Taking an area's `view` from a person (a module switched off for them) closes the whole area, not only its reads:
        // otherwise an export or a write route of the same area, which asks for its own action, stayed open.
        if (! $refused && ! $matrix && $needs !== null && str_contains($needs, '.') && in_array(strstr($needs, '.', true).'.view', $access->denied, true)) {
            $refused = true;
        }

        if (! $refused && $access->denied !== [] && WorkspaceModules::closedForPerson($request, $access->denied)) {
            $refused = true;
        }

        // The screen's own permission also opens the reads that screen makes (see RoutePermission::alsoGrantedBy).
        if ($refused && $matrix) {
            foreach (RoutePermission::alsoGrantedBy($request) as $alternative) {
                if ($access->has($alternative)) {
                    $refused = false;
                }
            }
        }

        return $refused;
    }

    /** The project a request is about, when it names one — project overrides apply there. */
    private function projectId(Request $request): ?int
    {
        $uuid = $request->route('uuid') !== null && str_starts_with($request->path(), 'api/v1/projects/')
            ? $request->route('uuid')
            : $request->input('project_id', $request->query('project_id'));

        if (! is_string($uuid) || ! preg_match('/^[0-9a-f-]{36}$/i', $uuid)) {
            return null;
        }

        // A project this person was not given brings them none of its overrides, whatever the request names.
        $id = Project::withoutGlobalScopes()->where('tenant_id', $request->user()->tenant_id)->where('uuid', $uuid)->value('id');

        return $id !== null && $request->user()->reaches($id) ? $id : null;
    }
}
