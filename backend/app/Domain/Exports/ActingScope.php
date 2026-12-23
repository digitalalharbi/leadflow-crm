<?php

namespace App\Domain\Exports;

use App\Http\Middleware\ResolveCompanyContext;
use App\Http\Middleware\ResolveProjectScope;
use App\Models\User;
use App\Support\CompanyContext;
use App\Support\ProjectContext;
use Illuminate\Http\Request;

/**
 * Runs work in a queue job with the same company and project limits the person had when they asked — by running the
 * very middleware that set them in the request, so a background export can never see more than the screen did.
 */
class ActingScope
{
    public function __construct(private ResolveCompanyContext $companies, private ResolveProjectScope $projects, private CompanyContext $companyContext, private ProjectContext $projectContext) {}

    public function run(User $user, ?string $companyUuid, callable $work, ?string $projectUuid = null): mixed
    {
        $request = Request::create('/api/v1/exports', 'POST');

        if (filled($companyUuid)) {
            $request->headers->set(ResolveCompanyContext::HEADER, $companyUuid);
        }

        // The one project they were looking at, when they chose one: it only ever narrows, exactly as in a request.
        if (filled($projectUuid)) {
            $request->headers->set('X-Project-Id', $projectUuid);
        }

        $result = null;
        $ran = false;

        // Code that asks "who is looking?" through the global request (the lead search hides contact details from a
        // role that may not read them) must see this person, not nobody.
        $previous = app()->bound('request') ? app('request') : null;
        app()->instance('request', $request);
        // After the binding, not before: rebinding 'request' makes the framework replace the request's user resolver with
        // the auth guard's, and in a worker (no session, no token) the guard knows nobody — the middleware below would then
        // see no user and apply no company or project limit at all.
        $request->setUserResolver(fn () => $user);

        // After the binding: binding a request replaces its user resolver with the guard's, which knows nobody here.
        $request->setUserResolver(fn () => $user);

        try {
            // Full closures, not arrow functions: an arrow function captures by value and the inner by-reference
            // would bind to its copy.
            $this->companies->handle($request, function () use ($request, $work, &$result, &$ran) {
                return $this->projects->handle($request, function () use ($work, &$result, &$ran) {
                    $result = $work();
                    $ran = true;

                    return response('');
                });
            });
        } finally {
            if ($previous) {
                app()->instance('request', $previous);
            }
            $this->companyContext->clear();
            $this->projectContext->clear();
        }

        // The company middleware answers 403 for a company the person no longer reaches: nothing is exported then.
        abort_unless($ran, 403, 'That company is not available to you.');

        return $result;
    }
}
