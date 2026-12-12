<?php

namespace App\Domain\Mcp;

use App\Models\User;
use App\Support\ProjectContext;
use App\Support\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Facade;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * What an AI client may do in the app, as the person who issued its key.
 *
 * Nothing is rewritten for it: an allowed call is sent through the app's own route, so the same validation, role
 * permissions, project limits, hidden fields, plan and tenant scope apply as on the screen. What is listed here is the
 * whole of it. Left out on purpose: anything that sends to a customer or publishes a link, spends on ads, approves or
 * switches on automation, changes people, access, keys, billing or connections, exports in bulk, merges or erases.
 * A message to a customer is filed for a person to approve instead (see McpController::proposeMessage).
 */
class AppAccess
{
    public const READS = [
        'action-proposals', 'agent-reports', 'agent-reports/{uuid}', 'agents', 'agents/threads/{uuid}', 'anomaly-settings',
        'appointments', 'automation/history', 'automation/insights', 'automation/routines', 'automation/rules',
        'automation/rules/{uuid}/preview', 'automation/rules/{uuid}/simulate', 'automation/schema', 'automation/summary',
        'automation/templates', 'campaign-spend', 'campaigns', 'campaigns/operations', 'campaigns/platforms',
        'campaigns/revenue', 'campaigns/{uuid}', 'campaigns/{uuid}/tracking-health', 'client-rules', 'conversions/health',
        'creatives', 'dashboard', 'dashboard/command', 'dashboard/home', 'dashboard/journey', 'dashboard/manager',
        'dashboard/ops', 'data-quality', 'email-deliveries', 'email-messages', 'follow-ups', 'follow-ups/counts', 'inbox',
        'insights', 'insights/recommendations', 'leads', 'leads/overview', 'leads/segments', 'leads/tags', 'leads/{uuid}',
        'leads/{leadUuid}/automation-runs', 'leads/{uuid}/answers', 'leads/{uuid}/duplicates', 'leads/{uuid}/files',
        'leads/{uuid}/follow-up-plan', 'leads/{uuid}/journey', 'leads/{uuid}/messages', 'leads/{uuid}/qualification',
        'message-templates', 'notifications', 'partners', 'pipeline', 'pipeline/overview', 'projects', 'projects/{uuid}',
        'projects/{uuid}/acquisition', 'projects/{uuid}/activity', 'projects/{uuid}/lead-sources',
        'projects/{uuid}/lead-sources/compare', 'projects/{uuid}/properties', 'projects/{uuid}/questions', 'properties',
        'report-shares', 'report-shares/{uuid}/analytics', 'reports', 'reports/campaign-quality', 'reports/drivers',
        'reports/insights', 'reports/marketing-sales', 'reports/performance', 'reports/quality', 'reports/sales-performance',
        'reports/sales-team', 'reservations', 'search', 'tasks', 'tracking/attribution', 'tracking/forms',
        'tracking/forms/{uuid}', 'tracking/forms/{uuid}/analytics', 'tracking/health', 'tracking/links', 'work/next', 'work/summary',
    ];

    public const CHANGES = [
        'POST leads', 'PATCH leads/{uuid}', 'POST leads/{uuid}/status', 'POST leads/{uuid}/assign', 'POST leads/{uuid}/notes',
        'POST leads/{uuid}/temperature', 'POST leads/{uuid}/interest', 'PUT leads/{uuid}/tags', 'PATCH leads/{uuid}/qualification',
        'PUT leads/{uuid}/answers', 'POST leads/{uuid}/follow-up-plan/pause', 'POST leads/{uuid}/follow-up-plan/stop',
        'POST leads/{uuid}/reply-draft', 'POST leads/{uuid}/messages/preview',
        'POST follow-ups', 'PATCH follow-ups/{uuid}', 'POST follow-ups/{uuid}/complete', 'POST tasks', 'PATCH tasks/{uuid}',
        'POST appointments', 'PATCH appointments/{uuid}', 'POST work/outcome',
        'POST message-templates', 'POST message-templates/preview', 'POST automation/rules', 'PATCH automation/rules/{uuid}',
    ];

    public function __construct(private Router $router, private TenantContext $tenants, private ProjectContext $projects) {}

    /**
     * @param  array<string,mixed>  $data  the query of a read, the body of a change
     * @return array{status:int, body:mixed}|null null when this call is not one an AI client may make
     */
    public function call(User $user, string $method, string $path, array $data, Request $outer): ?array
    {
        $path = trim($path, '/');

        if (preg_match('#^[A-Za-z0-9_-]+(/[A-Za-z0-9_-]+)*$#', $path) !== 1) {
            return null;
        }

        $sub = Request::create('/api/v1/'.$path, $method, $method === 'GET' ? $data : [], [], [], [
            'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json', 'REMOTE_ADDR' => (string) $outer->ip(), 'HTTP_USER_AGENT' => 'mcp',
        ], $method === 'GET' ? null : json_encode((object) $data));

        try {
            $uri = substr($this->router->getRoutes()->match($sub)->uri(), strlen('api/v1/'));
        } catch (HttpException) {
            return null;
        }

        // The route that would actually answer is what is checked, never the text that was asked for.
        if (! ($method === 'GET' ? in_array($uri, self::READS, true) : in_array("{$method} {$uri}", self::CHANGES, true))) {
            return null;
        }

        $data = $this->restrained($method, $uri, $data);

        if ($data === null) {
            return null;
        }

        if ($method !== 'GET') {
            $sub = Request::create($sub->getRequestUri(), $method, [], [], [], $sub->server->all(), json_encode((object) $data));
        }

        return $this->run($user, $sub);
    }

    /**
     * A rule or a template made here must not start reaching customers by itself: new ones arrive switched off, and a
     * rule can only be switched off.
     */
    private function restrained(string $method, string $uri, array $data): ?array
    {
        return match ("{$method} {$uri}") {
            'POST automation/rules' => ['is_enabled' => false] + $data,
            'PATCH automation/rules/{uuid}' => $data === ['is_enabled' => false] ? $data : null,
            'POST message-templates' => ['is_active' => false] + $data,
            default => $data,
        };
    }

    /** @return array{status:int, body:mixed} */
    private function run(User $user, Request $sub): array
    {
        $outer = app('request');
        $tenant = $this->tenants->get();

        app()->instance('request', $sub);
        Facade::clearResolvedInstance('request');
        app('auth')->guard('sanctum')->setUser($user);
        app('auth')->shouldUse('sanctum');
        $sub->setUserResolver(fn () => $user);

        try {
            $response = $this->router->dispatch($sub);

            return ['status' => $response->getStatusCode(), 'body' => json_decode((string) $response->getContent(), true)];
        } finally {
            app()->instance('request', $outer);
            Facade::clearResolvedInstance('request');
            app('auth')->forgetGuards();
            $this->projects->clear();
            $this->tenants->set($tenant);
        }
    }
}
