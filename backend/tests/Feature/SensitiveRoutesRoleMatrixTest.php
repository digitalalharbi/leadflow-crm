<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * One table: every route that touches settings, security, people, roles, API keys, exports or report links, against
 * every role of a workspace. The routes come from the router itself, so a route added tomorrow in one of these areas
 * fails here until somebody writes down who may use it.
 *
 * "Refused" is the server answering 403 (the gate or the policy); anything else means the role got past it (a record
 * that does not exist or a form left empty answers 404 or 422, which still proves the role was let in). Each role works
 * against freshly created records, so a refusal is never hidden by a record another role deleted. A second workspace
 * with its own records sits next to the first, and no answer may carry anything of it.
 *
 * The same list is written out, readable, in docs/redesign/M2_GOVERNANCE_AUDIT.md.
 */
class SensitiveRoutesRoleMatrixTest extends TestCase
{
    use RefreshDatabase;

    private const AREAS = ['settings', 'users', 'invitations', 'access', 'api-keys', 'report-shares', 'report-layouts', 'report-schedules', 'audit', 'exports'];

    /** Roles in the order of the table below. */
    private const ORDER = ['admin', 'manager', 'sales', 'marketing_manager', 'sales_manager', 'project_manager', 'finance', 'client_viewer', 'broker_viewer'];

    /**
     * 'METHOD path' => the roles that are NOT refused, as the first letters used in `letters()`:
     * A admin, M manager, S sales, K marketing_manager, L sales_manager, P project_manager, F finance, C client_viewer, B broker_viewer.
     *
     * @return array<string,string>
     */
    private static function expected(): array
    {
        return [
            'DELETE access/roles/{uuid}' => 'A',
            'DELETE api-keys/{uuid}' => 'A',
            'DELETE invitations/{uuid}' => 'A',
            'DELETE report-layouts/{uuid}' => 'AMK',
            'DELETE report-schedules/{uuid}' => 'AMK',
            'DELETE report-shares/{uuid}' => 'AMK',
            'DELETE settings/suppressions/{uuid}' => 'AM',
            'DELETE users/{uuid}' => 'A',
            'GET access' => 'A',
            'GET access/users/{uuid}' => 'A',
            'GET ad-discovery/export' => 'AMKF',
            'GET api-keys' => 'AK',
            'GET audit' => 'AM',
            'GET automation/history/export' => 'AMS',
            'GET creatives/export' => 'AMKF',
            'GET exports' => 'AMSKLPFCB',
            'GET invitations' => 'AL',
            'GET leads/export' => 'AMKL',
            'GET report-layouts' => 'AMK',
            'GET report-shares' => 'AMK',
            'GET report-shares/{uuid}/analytics' => 'AMK',
            'GET report-shares/{uuid}/export' => 'AM',
            'GET report-shares/{uuid}/preview' => 'AMK',
            'GET report-shares/{uuid}/schedules' => 'AMK',
            'GET report-shares/{uuid}/whatsapp' => 'AMK',
            'GET reports/campaign-quality/export' => 'AMKF',
            'GET reports/export' => 'AMKF',
            'GET settings' => 'AMSKLPF',
            'GET settings/inbox-auto-replies' => 'AMSKLPF',
            'GET settings/qualification-rules' => 'AMSKLPF',
            'GET settings/self-approval' => 'AMSKLPF',
            'GET settings/suppressions' => 'AML',
            'GET users' => 'AML',
            'GET users/assignable' => 'AMSKLPFCB',
            'PATCH access/roles/{key}' => 'A',
            'PATCH api-keys/{uuid}' => 'A',
            'PATCH report-layouts/{uuid}' => 'AMK',
            'PATCH report-schedules/{uuid}' => 'AMK',
            'PATCH report-shares/{uuid}' => 'AMK',
            'PATCH settings' => 'A',
            'PATCH settings/branding' => 'A',
            'PATCH settings/custom-fields/{uuid}' => 'A',
            'PATCH settings/inbox-auto-replies' => 'A',
            'PATCH settings/lost-reasons/{uuid}' => 'A',
            'PATCH settings/qualification-rules' => 'A',
            'PATCH settings/security' => 'A',
            'PATCH settings/self-approval' => 'A',
            'PATCH users/{uuid}' => 'A',
            'POST access/roles' => 'A',
            'POST api-keys' => 'A',
            'POST api-keys/{uuid}/rotate' => 'A',
            'POST exports' => 'AMSKLPFCB',
            'POST exports/{uuid}/link' => 'AMSKLPFCB',
            'POST invitations' => 'A',
            'POST invitations/{uuid}/resend' => 'A',
            'POST report-layouts' => 'AMK',
            'POST report-layouts/{uuid}/duplicate' => 'AM',
            'POST report-schedules/{uuid}/approve' => 'AM',
            'POST report-shares' => 'AMK',
            'POST report-shares/draft' => 'AMK',
            'POST report-shares/{uuid}/archive' => 'AMK',
            'POST report-shares/{uuid}/duplicate' => 'AM',
            'POST report-shares/{uuid}/email' => 'AMK',
            'POST report-shares/{uuid}/pause' => 'AM',
            'POST report-shares/{uuid}/regenerate' => 'AMK',
            'POST report-shares/{uuid}/resume' => 'AM',
            'POST report-shares/{uuid}/revoke' => 'AMK',
            'POST report-shares/{uuid}/schedules' => 'AMK',
            'POST report-shares/{uuid}/snapshot' => 'AMK',
            'POST report-shares/{uuid}/whatsapp' => 'AMK',
            'POST settings/custom-fields' => 'A',
            'POST settings/lost-reasons' => 'A',
            'POST settings/qualification-rules/run' => 'A',
            'POST settings/suppressions' => 'AM',
            'POST users' => 'A',
            'POST users/{uuid}/password-link' => 'A',
            'PUT access/rules' => 'A',
        ];
    }

    public function test_every_sensitive_route_is_refused_to_exactly_the_roles_written_down(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $a = $this->provisionTenant('Matrix A');
        $b = $this->provisionTenant('Matrix B');
        $this->seedOtherWorkspace($b['admin']);

        $routes = $this->routes();
        $actual = [];
        $leaks = [];

        foreach (self::ORDER as $roleName) {
            $ids = $this->records($a['admin'], $a['tenant']->id);
            $user = $roleName === 'admin' ? $a['admin'] : User::factory()->create(['tenant_id' => $a['tenant']->id, 'role' => $roleName]);

            foreach ($routes as [$method, $path]) {
                $url = '/api/v1/'.$this->fill($path, $ids);
                $this->app['auth']->forgetGuards();
                $res = $this->actingAs($user)->json($method, $url, []);
                $status = $res->getStatusCode();

                $key = "{$method} {$path}";
                $actual[$key] = ($actual[$key] ?? '').($status === 403 ? '' : self::letter($roleName));

                if (str_contains($res->getContent(), 'OTHER-WORKSPACE')) {
                    $leaks[] = "{$roleName} {$key}";
                }
            }
        }

        $this->assertSame([], $leaks, 'nothing of the other workspace in any answer');

        // Restore the written order of the letters for a readable diff.
        $actual = array_map(fn (string $l) => $this->sorted($l), $actual);
        ksort($actual);

        if (getenv('MATRIX_DUMP')) {
            file_put_contents(getenv('MATRIX_DUMP'), implode("\n", array_map(fn ($k, $v) => "{$k}\t{$v}", array_keys($actual), $actual)));
        }

        $expected = self::expected();
        ksort($expected);

        $this->assertSame(array_keys($expected), array_keys($actual), 'a route was added or removed in these areas: write down who may use it');
        $this->assertSame($expected, $actual, 'the roles that pass a route changed: this table is the decision, change it on purpose');
    }

    /** @return list<array{string,string}> */
    private function routes(): array
    {
        $rank = ['GET' => 0, 'POST' => 1, 'PUT' => 2, 'PATCH' => 2, 'DELETE' => 3];
        $out = [];

        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();

            if (! str_starts_with($uri, 'api/v1/')) {
                continue;
            }

            $path = substr($uri, 7);

            // The public report page is opened by its link, with no sign-in at all.
            if (str_starts_with($path, 'shared/') || (! in_array(explode('/', $path)[0], self::AREAS, true) && ! str_contains($path, 'export'))) {
                continue;
            }

            foreach ($route->methods() as $method) {
                if ($method !== 'HEAD') {
                    $out[] = [$method, $path];
                }
            }
        }

        usort($out, fn ($x, $y) => [$rank[$x[0]] ?? 4, $x[1]] <=> [$rank[$y[0]] ?? 4, $y[1]]);

        return $out;
    }

    /** @return array<string,string> */
    private function records(User $admin, int $tenantId): array
    {
        $make = function (string $method, string $url, array $body, string $path) use ($admin): ?string {
            $this->app['auth']->forgetGuards();

            return $this->actingAs($admin)->json($method, $url, $body)->json($path);
        };

        $ids = [
            'users' => User::factory()->create(['tenant_id' => $tenantId, 'role' => Role::Sales])->uuid,
            'api-keys' => $make('POST', '/api/v1/api-keys', ['name' => 'matrix', 'scopes' => ['leads:read']], 'data.key.id'),
            'report-shares' => $make('POST', '/api/v1/report-shares', ['name' => 'matrix', 'preset' => 'marketing'], 'data.share.id'),
            'report-layouts' => $make('POST', '/api/v1/report-layouts', ['name' => 'matrix', 'layout' => [['key' => 'kpi_volume', 'on' => true]]], 'data.layout.id'),
            'invitations' => $make('POST', '/api/v1/invitations', ['email' => 'matrix.'.str()->random(5).'@example.test', 'role' => 'sales'], 'data.invitation.id'),
            'suppressions' => $make('POST', '/api/v1/settings/suppressions', ['channel' => 'email', 'value' => str()->random(6).'@example.test'], 'data.id'),
        ];
        $ids['report-schedules'] = $make('POST', "/api/v1/report-shares/{$ids['report-shares']}/schedules", ['frequency' => 'daily', 'recipients' => ['matrix@example.test'], 'send_hour' => 8], 'data.schedule.id')
            ?? '11111111-1111-4111-8111-111111111111';

        foreach ($ids as $k => $v) {
            $this->assertNotNull($v, "the matrix could not create a {$k} to test against");
        }

        return $ids;
    }

    private function seedOtherWorkspace(User $admin): void
    {
        $this->app['auth']->forgetGuards();
        $this->actingAs($admin)->postJson('/api/v1/report-shares', ['name' => 'OTHER-WORKSPACE-REPORT', 'preset' => 'marketing'])->assertCreated();
        $this->app['auth']->forgetGuards();
        $this->actingAs($admin)->postJson('/api/v1/api-keys', ['name' => 'OTHER-WORKSPACE-KEY', 'scopes' => ['leads:read']])->assertCreated();
    }

    /** @param array<string,string> $ids */
    private function fill(string $path, array $ids): string
    {
        $first = explode('/', $path)[0];
        $key = match (true) {
            $first === 'settings' && str_contains($path, 'suppressions') => 'suppressions',
            str_starts_with($path, 'access/users') => 'users',
            default => $first,
        };

        return preg_replace('/\{[^}]+\}/', $ids[$key] ?? '11111111-1111-4111-8111-111111111111', $path);
    }

    private static function letter(string $role): string
    {
        return ['admin' => 'A', 'manager' => 'M', 'sales' => 'S', 'marketing_manager' => 'K', 'sales_manager' => 'L', 'project_manager' => 'P', 'finance' => 'F', 'client_viewer' => 'C', 'broker_viewer' => 'B'][$role];
    }

    private function sorted(string $letters): string
    {
        $order = array_map(fn ($r) => self::letter($r), self::ORDER);
        $have = str_split($letters);

        return implode('', array_values(array_filter($order, fn ($l) => in_array($l, $have, true))));
    }
}
