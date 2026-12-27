<?php

namespace Tests\Feature;

use App\Domain\Reports\ReportTemplates;
use App\Enums\Role;
use App\Models\Lead;
use App\Models\User;
use Illuminate\Routing\Middleware\ThrottleRequests;

/**
 * Settings, qualification, downloads and shared links, role by role, with a second workspace beside the first.
 *
 * - A sales rep reads the qualification of the customers assigned to them and of nobody else's, reads the qualification
 *   criteria, and cannot change them; external roles read neither the criteria nor a customer.
 * - Lead and report downloads reach only the roles written below, carry only their own workspace, and carry phone and e-mail
 *   only for the roles that hold the contact right.
 * - A shared link made by a role that cannot see money cannot include a money section; the link it does make carries no
 *   money, no person and nothing of the other workspace.
 */
class RoleSettingsExportsLinksTest extends AdSectionsFixture
{
    private const MONEY_KEYS = ['cpl', 'roas', 'cost_per_sale', 'cost_per_visit', 'cost_per_qualified', 'spend', 'cost', 'revenue'];

    public function test_a_rep_reads_the_qualification_of_assigned_customers_and_the_criteria_but_changes_no_rule(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $a = $this->provisionTenant('Role Qual A');
        $b = $this->provisionTenant('Role Qual B');
        $bLead = $this->asTenant($b['tenant'], fn () => Lead::create(['full_name' => 'OTHER-WORKSPACE-LEAD', 'phone_normalized' => '+966501112233', 'status' => 'new']));
        $someoneElses = $this->asTenant($a['tenant'], fn () => Lead::create(['full_name' => 'Someone Elses', 'phone_normalized' => '+966551110000', 'status' => 'new', 'assigned_to' => $a['admin']->id]));

        // role => [own customer read, someone else's customer read, criteria read, criteria change, criteria run]
        $expected = [
            'admin' => [200, 200, 200, 'ok', 'ok'],
            'manager' => [200, 200, 200, 403, 403],
            'sales' => [200, 403, 200, 403, 403],
            'client_viewer' => [404, 404, 403, 403, 403],
            'broker_viewer' => [404, 404, 403, 403, 403],
        ];

        foreach ($expected as $role => [$own, $other, $criteria, $change, $run]) {
            $user = $role === 'admin' ? $a['admin'] : User::factory()->create(['tenant_id' => $a['tenant']->id, 'role' => $role]);
            $mine = $role === 'admin' ? $someoneElses : $this->asTenant($a['tenant'], fn () => Lead::create(['full_name' => 'Mine '.$role, 'phone_normalized' => '+9665510'.random_int(10000, 99999), 'status' => 'new', 'assigned_to' => $user->id]));

            $call = function (string $method, string $url) use ($user) {
                $this->app['auth']->forgetGuards();

                return $this->actingAs($user)->json($method, $url, [])->getStatusCode();
            };

            $this->assertSame($own, $call('GET', "/api/v1/leads/{$mine->uuid}/qualification"), "{$role}: own customer");
            $this->assertSame($other, $call('GET', "/api/v1/leads/{$someoneElses->uuid}/qualification"), "{$role}: someone else's customer");
            $this->assertSame(404, $call('GET', "/api/v1/leads/{$bLead->uuid}/qualification"), "{$role}: the other workspace's customer");
            $this->assertSame($criteria, $call('GET', '/api/v1/settings/qualification-rules'), "{$role}: read the criteria");

            foreach ([[$change, 'PATCH', '/api/v1/settings/qualification-rules'], [$run, 'POST', '/api/v1/settings/qualification-rules/run']] as [$want, $method, $url]) {
                $status = $call($method, $url);
                $want === 'ok' ? $this->assertNotContains($status, [403, 404], "{$role} {$method} {$url}") : $this->assertSame($want, $status, "{$role} {$method} {$url}");
            }
        }

        // A rep cannot rewrite the qualification of a customer who is not theirs, and can rewrite their own.
        $rep = User::factory()->create(['tenant_id' => $a['tenant']->id, 'role' => Role::Sales]);
        $repsLead = $this->asTenant($a['tenant'], fn () => Lead::create(['full_name' => 'Reps own', 'phone_normalized' => '+966551119999', 'status' => 'new', 'assigned_to' => $rep->id]));
        $this->app['auth']->forgetGuards();
        $this->actingAs($rep)->patchJson("/api/v1/leads/{$repsLead->uuid}/qualification", ['preferred_location' => 'الرياض'])->assertOk();
        $this->app['auth']->forgetGuards();
        $this->actingAs($rep)->patchJson("/api/v1/leads/{$someoneElses->uuid}/qualification", ['preferred_location' => 'x'])->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->actingAs($rep)->patchJson("/api/v1/leads/{$bLead->uuid}/qualification", ['preferred_location' => 'x'])->assertNotFound();
    }

    public function test_lead_and_report_downloads_reach_the_written_roles_with_only_their_own_workspace_and_contacts_only_with_the_right(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $a = $this->provisionTenant('Role Download A');
        $b = $this->provisionTenant('Role Download B');
        $this->seedAdWork($a, 'a');
        $this->asTenant($b['tenant'], fn () => Lead::create(['full_name' => 'OTHER-WORKSPACE-LEAD', 'phone_normalized' => '+966501112233', 'email' => 'other.ws@example.test', 'status' => 'new']));

        // download => [roles let in, roles that also get phone and e-mail]
        $downloads = [
            '/api/v1/leads/export' => [['admin', 'manager', 'marketing_manager', 'sales_manager'], ['admin', 'manager', 'sales_manager']],
            '/api/v1/reports/export' => [['admin', 'manager', 'marketing_manager', 'finance'], []],
            '/api/v1/reports/campaign-quality/export' => [['admin', 'manager', 'marketing_manager', 'finance'], []],
        ];

        foreach ($downloads as $path => [$let, $withContacts]) {
            foreach (Role::tenantRoles() as $role) {
                $user = $role === 'admin' ? $a['admin'] : User::factory()->create(['tenant_id' => $a['tenant']->id, 'role' => $role]);
                $this->app['auth']->forgetGuards();
                $res = $this->actingAs($user)->get($path);

                if (! in_array($role, $let, true)) {
                    $this->assertSame(403, $res->getStatusCode(), "{$role} {$path} is refused");

                    continue;
                }

                $res->assertOk();
                $csv = (string) ($res->streamedContent() ?: $res->getContent());

                foreach (['OTHER-WORKSPACE', 'other.ws@', '501112233'] as $foreign) {
                    $this->assertStringNotContainsString($foreign, $csv, "{$role} {$path}: {$foreign}");
                }

                if ($path === '/api/v1/leads/export') {
                    $this->assertStringContainsString(self::NAME, $csv, "{$role}: the file has this workspace's customers");
                    in_array($role, $withContacts, true)
                        ? $this->assertStringContainsString(self::EMAIL, $csv, "{$role} holds the contact right")
                        : $this->assertStringNotContainsString(self::EMAIL, $csv, "{$role} has no contact right");
                } else {
                    $this->assertStringNotContainsString(self::EMAIL, $csv, "{$role} {$path}: a report file carries no person");
                    $this->assertStringNotContainsString(self::NAME, $csv, "{$role} {$path}");
                }
            }
        }
    }

    public function test_a_link_made_by_a_role_that_cannot_see_money_has_no_money_section_no_person_and_nothing_of_the_other_workspace(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $a = $this->provisionTenant('Role Link A');
        $b = $this->provisionTenant('Role Link B');
        $this->seedAdWork($a, 'a');
        $this->seedAdWork($b, 'bbb');

        $roleId = $this->actingAs($a['admin'])->postJson('/api/v1/access/roles', [
            'name' => 'مخصص '.str()->random(4), 'base_role' => 'manager', 'project_scoped' => false,
            'grants' => ['reports_share' => ['view', 'create', 'edit', 'delete'], 'analytics' => ['view', 'export'], 'dashboard' => ['view']],
        ])->assertCreated()->json('data.role.id');
        $maker = User::factory()->create(['tenant_id' => $a['tenant']->id, 'role' => Role::Manager]);
        $this->app['auth']->forgetGuards();
        $this->actingAs($a['admin'])->patchJson("/api/v1/users/{$maker->uuid}", ['access_role_id' => $roleId])->assertOk();
        $maker = $maker->fresh();

        $this->app['auth']->forgetGuards();
        $this->assertSame(['contacts', 'spend', 'revenue'], $this->actingAs($maker)->getJson('/api/v1/auth/me')->json('data.hidden_data'));

        $layout = fn (array $on) => array_map(fn (string $k) => ['key' => $k, 'on' => in_array($k, $on, true)], ReportTemplates::SECTIONS);

        // Asking for every section is refused, naming one the role cannot see.
        $this->app['auth']->forgetGuards();
        $this->actingAs($maker)->postJson('/api/v1/report-shares', ['name' => 'x', 'template' => 'executive', 'layout' => $layout(ReportTemplates::SECTIONS)])
            ->assertStatus(422)->assertJsonValidationErrors('sections');

        $this->app['auth']->forgetGuards();
        $unavailable = $this->actingAs($maker)->getJson('/api/v1/report-shares')->assertOk()->json('data.unavailable');
        foreach (['kpi_cost', 'kpi_revenue', 'campaigns'] as $money) {
            $this->assertContains($money, $unavailable);
        }

        // What it may add makes a link whose public answer holds no money, no person and no other workspace.
        $on = array_values(array_diff(ReportTemplates::SECTIONS, $unavailable));
        $this->app['auth']->forgetGuards();
        $share = $this->actingAs($maker)->postJson('/api/v1/report-shares', ['name' => 'x', 'template' => 'executive', 'layout' => $layout($on), 'allow_download' => true])->assertCreated()->json('data.share');
        $token = basename($share['url']);

        $this->app['auth']->forgetGuards();
        $page = $this->getJson('/api/v1/shared/reports/'.$token)->assertOk();
        $text = json_encode($page->json(), JSON_UNESCAPED_UNICODE);
        $csv = $this->get('/api/v1/shared/reports/'.$token.'/export?format=csv')->assertOk();
        $file = (string) ($csv->streamedContent() ?: $csv->getContent());

        $this->assertNotEmpty($page->json('data.ads'), 'the link carries real ad figures, so the scans mean something');
        $this->assertSame([], $this->nonNull($page->json(), self::MONEY_KEYS), 'no money figure in the answer');

        foreach ($unavailable as $section) {
            $this->assertArrayNotHasKey($section, $page->json('data.sections') ?? [], "{$section} is not in the link");
        }

        foreach (['page' => $text, 'file' => $file] as $name => $body) {
            foreach ([self::NAME, self::EMAIL, 'bbb', '1234.00', '123400'] as $needle) {
                $this->assertStringNotContainsString($needle, $body, "{$name}: {$needle}");
            }
        }
    }

    /** @return list<string> the paths of every key in $keys that holds a value. */
    private function nonNull(mixed $data, array $keys, string $path = ''): array
    {
        $out = [];

        foreach ((array) $data as $k => $v) {
            if (is_array($v)) {
                $out = array_merge($out, $this->nonNull($v, $keys, $path.'.'.$k));
            } elseif (in_array($k, $keys, true) && $v !== null) {
                $out[] = $path.'.'.$k;
            }
        }

        return $out;
    }
}
