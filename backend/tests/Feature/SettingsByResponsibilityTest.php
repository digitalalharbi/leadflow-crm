<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Who reads which Settings screen (owner decision, 27 Dec): by responsibility, not "every internal role reads all".
 * The matrix below is the intended answer for each role and each of the five reads, proved against the real routes;
 * a second workspace shows that what one workspace sets is never read by the other.
 */
class SettingsByResponsibilityTest extends TestCase
{
    use RefreshDatabase;

    private const PATHS = [
        'settings' => '/api/v1/settings',
        'auto-replies' => '/api/v1/settings/inbox-auto-replies',
        'self-approval' => '/api/v1/settings/self-approval',
        'qualification' => '/api/v1/settings/qualification-rules',
        'email-dns' => '/api/v1/readiness/email-dns',
    ];

    /** role => [settings, auto-replies, self-approval, qualification, email-dns] */
    private const MATRIX = [
        'admin' => [200, 200, 200, 200, 200],
        'manager' => [200, 200, 200, 200, 200],
        'sales_manager' => [403, 200, 403, 200, 200],
        'marketing_manager' => [403, 200, 403, 403, 200],
        'project_manager' => [403, 403, 403, 200, 403],
        'finance' => [403, 403, 403, 403, 403],
        'sales' => [403, 403, 403, 200, 403],
        'client_viewer' => [403, 403, 403, 403, 403],
        'broker_viewer' => [403, 403, 403, 403, 403],
    ];

    public function test_each_role_reads_exactly_the_settings_its_work_needs(): void
    {
        $t = $this->provisionTenant('Settings A');
        $this->provisionTenant('Settings B');
        $actual = [];

        foreach (self::MATRIX as $role => $expected) {
            $user = User::factory()->create(['tenant_id' => $t['tenant']->id, 'role' => $role]);
            $row = [];

            foreach (self::PATHS as $path) {
                $this->app['auth']->forgetGuards();
                $row[] = $this->actingAs($user)->getJson($path)->getStatusCode();
            }

            $actual[$role] = $row;
        }

        $this->assertSame(self::MATRIX, $actual);
    }

    public function test_nobody_below_a_manager_changes_a_setting_not_even_the_criteria_they_read(): void
    {
        $t = $this->provisionTenant('Settings C');

        foreach (['sales', 'sales_manager', 'marketing_manager', 'project_manager', 'finance'] as $role) {
            $user = User::factory()->create(['tenant_id' => $t['tenant']->id, 'role' => $role]);

            foreach ([
                ['PATCH', '/api/v1/settings/qualification-rules', ['min_matches' => 1]],
                ['POST', '/api/v1/settings/qualification-rules/run', ['dry_run' => true]],
                ['PATCH', '/api/v1/settings/inbox-auto-replies', []],
                ['PATCH', '/api/v1/settings/self-approval', []],
                ['PATCH', '/api/v1/settings/branding', ['system_name' => 'x']],
            ] as [$method, $uri, $body]) {
                $this->app['auth']->forgetGuards();
                $this->assertContains($this->actingAs($user)->json($method, $uri, $body)->getStatusCode(), [403, 404], "$role $method $uri");
            }
        }
    }

    public function test_what_one_workspace_sets_is_not_what_the_other_reads(): void
    {
        $a = $this->provisionTenant('Settings D');
        $b = $this->provisionTenant('Settings E');
        $repA = User::factory()->create(['tenant_id' => $a['tenant']->id, 'role' => Role::Sales]);
        $repB = User::factory()->create(['tenant_id' => $b['tenant']->id, 'role' => Role::Sales]);

        $before = $this->actingAs($repB)->getJson(self::PATHS['qualification'])->assertOk()->json('data.min_matches');
        $this->app['auth']->forgetGuards();
        $set = $before === 5 ? 3 : 5;
        $this->actingAs($a['admin'])->patchJson(self::PATHS['qualification'], ['min_matches' => $set])->assertOk();

        $this->app['auth']->forgetGuards();
        $this->assertSame($set, $this->actingAs($repA)->getJson(self::PATHS['qualification'])->assertOk()->json('data.min_matches'));
        $this->app['auth']->forgetGuards();
        $this->assertSame($before, $this->actingAs($repB)->getJson(self::PATHS['qualification'])->assertOk()->json('data.min_matches'));
    }
}
