<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Every route that changes who may do what, hands data out, opens or closes an outside door (a link, a key, a webhook), or
 * invites and switches off a person, writes a row in the workspace's own audit trail under the actor's name. Two halves:
 *
 * 1. The router is read. Each such route either mentions the audit trail in the code it runs, is covered by the export
 *    middleware, is proven below by running it, or is listed as changing nothing (a preview, a test call, a sync, a sign-in
 *    start) with the reason. A route added tomorrow in these areas falls in none of them and fails here.
 * 2. The routes proven below are run as the workspace's administrator with a second workspace acting beside it. Each leaves an
 *    entry with the actor, the workspace and (where there is one) the thing it was done to; no entry holds a secret, a
 *    person's address, a number or a name; the other workspace has none of A's entries and A's screen shows none of B's.
 */
class SensitiveRoutesAreAuditedTest extends TestCase
{
    use RefreshDatabase;

    private const AREAS = ['access', 'users', 'invitations', 'api-keys', 'report-shares', 'report-schedules', 'report-layouts', 'exports', 'settings', 'integrations',
        'webhook-endpoints', 'webhook-subscriptions', 'assistant-approval', 'imports', 'ad-connections', 'tracking', 'sales', 'projects', 'companies', 'partners', 'automation', 'client-rules', 'message-campaigns'];

    /** Routes in those areas that change nothing: the reason is the value. Everything else must be audited. */
    private const CHANGES_NOTHING = [
        'POST report-shares/draft' => 'a draft is a preview; nothing is saved',
        'POST message-campaigns/audience' => 'a count of who would be reached',
        'POST message-campaigns' => 'a draft; approving it is audited',
        'POST projects/{uuid}/lead-sources/mappings/preview' => 'a preview',
        'POST projects/{uuid}/questions' => 'a question on a project form; the form is audited when it changes',
        'POST projects/{uuid}/questions/real-estate' => 'seeds questions on a project form',
        'POST tracking/forms/assets' => 'an image upload for a form; the form is audited when it changes',
        'POST tracking/forms/slug' => 'a check that an address is free',
        'POST tracking/forms/{uuid}/dry-run' => 'a dry run',
        'POST tracking/links/preview-test' => 'checks an address a person typed before it is saved: one GET with no redirects followed, nothing is stored',
        'POST tracking/links/{uuid}/test' => 'a test call',
        'POST webhook-subscriptions/{uuid}/test' => 'a test call',
        'POST automation/dry-run' => 'a dry run',
        'POST automation/match-preview' => 'a preview',
        'POST automation/sequence/runs/{uuid}/retry' => 'retries one scheduled step; the rule is audited',
        'POST automation/history/{uuid}/{decision}' => 'a decision on one automated action, written to that action\'s own log',
        'DELETE scheduled-actions/{uuid}' => 'cancels one queued step',
        'POST imports' => 'an upload of a file; starting the import is audited',
        'POST imports/{uuid}/preview' => 'a preview',
        'POST integrations/calls/test' => 'a test call',
        'POST integrations/email/test' => 'a test call',
        'POST integrations/whatsapp/test' => 'a test call',
        'POST integrations/github/test' => 'a test call',
        'POST integrations/github/sync' => 'a pull of data',
        'POST integrations/google/authorize' => 'starts a sign-in; the connection is audited when it is saved',
        'POST integrations/google/picker' => 'opens a file picker',
        'POST integrations/meta/authorize' => 'starts a sign-in',
        'POST integrations/sheets/preview' => 'a preview',
        'POST integrations/sheets/{uuid}/sync' => 'a pull of data',
        'POST integrations/sync' => 'a pull of data',
        'POST integrations/mailbox/{provider}/authorize' => 'starts a sign-in',
        'POST integrations/mailbox/{provider}/sync' => 'a pull of data',
        'POST integrations/mailbox/{provider}/test' => 'a test call',
        'POST integrations/mailbox/connections/{uuid}/sync' => 'a pull of data',
        'POST integrations/mailbox/connections/{uuid}/test' => 'a test call',
        'POST ad-connections/{platform}/authorize' => 'starts a sign-in',
        'POST ad-connections/{platform}/sync' => 'a pull of data',
        'POST ad-connections/{platform}/test' => 'a test call',
        'PATCH projects/{uuid}/files/{file}' => 'renames a file on a project',
    ];

    /** Audited in a method the route's own method calls, so the scan cannot see it; each is run below. */
    private const AUDITED_IN_A_HELPER = [
        'POST report-shares/{uuid}/pause', 'POST report-shares/{uuid}/resume', 'POST report-shares/{uuid}/archive',
        'POST tracking/forms/{uuid}/publish', 'DELETE integrations/mailbox/{provider}', 'DELETE integrations/mailbox/connections/{uuid}', 'PATCH integrations/sheets/{uuid}',
    ];

    /** Handled by the export middleware, which records every successful `GET .../export`. */
    private function coveredByTheExportMiddleware(Route $route): bool
    {
        return in_array('audit.exports', $route->gatherMiddleware(), true);
    }

    private function mentionsTheAuditTrail(Route $route): bool
    {
        $uses = $route->getAction('uses');

        if (! is_string($uses)) {
            return false;
        }

        [$class, $method] = array_pad(explode('@', $uses), 2, '__invoke');
        $m = new ReflectionMethod($class, $method);
        $source = implode("\n", array_slice(file($m->getFileName()), $m->getStartLine() - 1, $m->getEndLine() - $m->getStartLine() + 1));

        return preg_match('/audit|->log\(/i', $source) === 1;
    }

    public function test_every_sensitive_route_is_audited_proven_or_listed_as_changing_nothing(): void
    {
        $unclassified = [];
        $counts = ['mentions the trail' => 0, 'export middleware' => 0, 'proven here' => 0, 'changes nothing' => 0];

        foreach (app('router')->getRoutes()->getRoutes() as $route) {
            /** @var Route $route */
            $uri = $route->uri();

            if (! str_starts_with($uri, 'api/v1/') || ! in_array('auth:sanctum', $route->gatherMiddleware(), true) || str_starts_with($uri, 'api/v1/super-admin') || str_starts_with($uri, 'api/v1/platform/')) {
                continue;
            }

            $path = substr($uri, 7);

            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $key = "{$method} {$path}";
                $isExport = $method === 'GET' && str_ends_with($path, '/export');

                if (($method === 'GET' && ! $isExport) || (! in_array(explode('/', $path)[0], self::AREAS, true) && ! $isExport)) {
                    continue;
                }

                match (true) {
                    array_key_exists($key, self::CHANGES_NOTHING) => $counts['changes nothing']++,
                    in_array($key, self::AUDITED_IN_A_HELPER, true) => $counts['proven here']++,
                    $this->coveredByTheExportMiddleware($route) && $isExport => $counts['export middleware']++,
                    $this->mentionsTheAuditTrail($route) => $counts['mentions the trail']++,
                    default => $unclassified[] = $key,
                };
            }
        }

        fwrite(STDERR, "\nsensitive routes: ".json_encode($counts)."\n");
        $this->assertSame([], $unclassified, 'routes that change access, hand out data or open a door with no audit entry: '.implode(', ', $unclassified));
        $this->assertGreaterThan(150, array_sum($counts));
    }

    /** @return array{0:array<string,mixed>,1:array<string,mixed>} */
    private function entries(int $tenantId, int $afterId): array
    {
        return DB::table('audit_logs')->where('tenant_id', $tenantId)->where('id', '>', $afterId)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    }

    public function test_the_routes_run_here_each_leave_an_entry_for_the_actor_without_secrets_or_personal_data_and_the_other_workspace_sees_none(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        Storage::fake('local');
        $a = $this->provisionTenant('Audited A');
        $b = $this->provisionTenant('Audited B');
        $admin = $a['admin'];

        $secret = 'Sup3r-Secret-Value-77';
        $personalEmail = 'invitee.person@example.test';
        $personalName = 'Hidden Person Name';
        $url = 'https://hooks.example.test/in/path?token=URL-SECRET-TOKEN';

        $act = function (User $who, string $method, string $uri, array $body = []) {
            $this->app['auth']->forgetGuards();

            return $this->actingAs($who)->json($method, $uri, $body);
        };

        // The other workspace acts too, so a mix-up would show.
        $act($b['admin'], 'POST', '/api/v1/api-keys', ['name' => 'OTHER-WORKSPACE-KEY', 'scopes' => ['leads:read']])->assertCreated();
        $bBefore = DB::table('audit_logs')->where('tenant_id', $b['tenant']->id)->count();

        $steps = [];   // action => [description, closure returning the response]
        $mark = fn () => (int) DB::table('audit_logs')->where('tenant_id', $a['tenant']->id)->max('id');
        $run = function (string $label, array $expected, callable $do) use (&$steps, $mark, $a, $admin) {
            $from = $mark();
            $res = $do();
            $this->assertLessThan(300, $res->getStatusCode(), "{$label}: {$res->getContent()}");
            $rows = collect($this->entries($a['tenant']->id, $from));
            $steps[$label] = $rows->pluck('action')->all();

            foreach ($expected as $action) {
                $row = $rows->firstWhere('action', $action);
                $this->assertNotNull($row, "{$label}: wrote {$action} (wrote ".implode(', ', $rows->pluck('action')->all()).')');
                $this->assertSame($admin->id, (int) $row['user_id'], "{$label}: the actor");
                $this->assertSame($a['tenant']->id, (int) $row['tenant_id'], "{$label}: the workspace");
            }
        };

        // People and the doors that let them in.
        $run('invite', ['invitation.sent'], fn () => $act($admin, 'POST', '/api/v1/invitations', ['email' => $personalEmail, 'role' => 'sales']));
        $inviteId = DB::table('invitations')->where('tenant_id', $a['tenant']->id)->value('uuid');
        $run('resend', ['invitation.resent'], fn () => $act($admin, 'POST', "/api/v1/invitations/{$inviteId}/resend"));
        $run('revoke invite', ['invitation.revoked'], fn () => $act($admin, 'DELETE', "/api/v1/invitations/{$inviteId}"));
        $person = $act($admin, 'POST', '/api/v1/users', ['name' => $personalName, 'email' => 'created.person@example.test', 'role' => 'sales', 'password' => $secret, 'password_confirmation' => $secret])->assertCreated()->json('data.user.id');
        $run('password link', ['user.password_link_sent'], fn () => $act($admin, 'POST', "/api/v1/users/{$person}/password-link"));
        $run('switch off', ['user.deactivated'], fn () => $act($admin, 'PATCH', "/api/v1/users/{$person}", ['is_active' => false]));

        // Roles, keys, links.
        $run('role', ['access.role_created'], fn () => $act($admin, 'POST', '/api/v1/access/roles', ['name' => 'مراجع', 'base_role' => 'manager', 'grants' => ['dashboard' => ['view']]]));
        $run('rules', ['access.rules_changed'], fn () => $act($admin, 'PUT', '/api/v1/access/rules', ['layer' => 'user', 'user_id' => $person, 'rules' => [['permission' => 'leads.export', 'effect' => 'deny']]]));
        $key = $act($admin, 'POST', '/api/v1/api-keys', ['name' => 'audited-key', 'scopes' => ['leads:read']])->assertCreated();
        $plain = (string) $key->json('data.plain');
        $run('rotate key', ['api_key.rotated'], fn () => $act($admin, 'POST', '/api/v1/api-keys/'.$key->json('data.key.id').'/rotate'));
        $share = $act($admin, 'POST', '/api/v1/report-shares', ['name' => 'audited-link', 'preset' => 'marketing', 'password' => $secret])->assertCreated()->json('data.share');
        $token = basename($share['url']);
        $run('pause', ['report_share.paused'], fn () => $act($admin, 'POST', "/api/v1/report-shares/{$share['id']}/pause"));
        $run('resume', ['report_share.resumed'], fn () => $act($admin, 'POST', "/api/v1/report-shares/{$share['id']}/resume"));
        $run('archive', ['report_share.archived'], fn () => $act($admin, 'POST', "/api/v1/report-shares/{$share['id']}/archive"));
        $run('schedule', ['report_share.schedule_created'], fn () => $act($admin, 'POST', "/api/v1/report-shares/{$share['id']}/schedules", ['frequency' => 'daily', 'recipients' => ['recipient.person@example.test'], 'send_hour' => 8]));
        $run('layout', ['report_layout.created'], fn () => $act($admin, 'POST', '/api/v1/report-layouts', ['name' => 'audited-layout', 'layout' => [['key' => 'kpi_volume', 'on' => true]]]));
        $run('webhook', ['webhook.created'], fn () => $act($admin, 'POST', '/api/v1/webhook-subscriptions', ['name' => 'audited-hook', 'url' => $url, 'events' => ['lead.created']]));

        // Data going out.
        foreach (['/api/v1/leads/export', '/api/v1/reports/export', '/api/v1/reports/campaign-quality/export', '/api/v1/automation/history/export'] as $export) {
            $run("export {$export}", ['data.exported'], fn () => $act($admin, 'GET', $export));
        }
        $made = null;
        $run('background export', ['data.exported'], function () use ($act, $admin, &$made) {
            return $made = $act($admin, 'POST', '/api/v1/exports', ['kind' => 'leads', 'format' => 'csv']);
        });
        $run('export link', ['data.export_link_issued'], fn () => $act($admin, 'POST', '/api/v1/exports/'.$made->json('data.export.id').'/link'));

        // Settings.
        $run('settings', ['tenant.settings_updated'], fn () => $act($admin, 'PATCH', '/api/v1/settings', ['timezone' => 'Asia/Riyadh']));
        $reason = null;
        $run('lost reason', ['lost_reason.created'], function () use ($act, $admin, &$reason) {
            return $reason = $act($admin, 'POST', '/api/v1/settings/lost-reasons', ['label' => 'سبب مراجعة']);
        });
        $run('lost reason change', ['lost_reason.updated'], fn () => $act($admin, 'PATCH', '/api/v1/settings/lost-reasons/'.$reason->json('data.lost_reason.id'), ['is_active' => false]));
        $field = null;
        $run('custom field', ['custom_field.created'], function () use ($act, $admin, &$field) {
            return $field = $act($admin, 'POST', '/api/v1/settings/custom-fields', ['key' => 'audited_field', 'label' => 'حقل', 'type' => 'text']);
        });
        $run('custom field change', ['custom_field.updated'], fn () => $act($admin, 'PATCH', '/api/v1/settings/custom-fields/'.$field->json('data.custom_field.id'), ['is_required' => true]));

        // Importing.
        $upload = $act($admin, 'POST', '/api/v1/imports', ['file' => UploadedFile::fake()->createWithContent('leads.csv', "name,phone\nImport Person,0551234567\n")])->assertCreated();
        $run('import', ['import.started'], fn () => $act($admin, 'POST', '/api/v1/imports/'.$upload->json('data.import.id').'/process', ['mapping' => ['name' => 'full_name', 'phone' => 'phone']]));

        // The whole trail of A: no secret, no personal data.
        $all = DB::table('audit_logs')->where('tenant_id', $a['tenant']->id)->get()->map(fn ($r) => $r->changes.'|'.$r->user_agent)->implode("\n");

        foreach (['secret' => $secret, 'plain key' => $plain, 'link token' => $token, 'address' => $personalEmail, 'created address' => 'created.person@example.test', 'recipient' => 'recipient.person@example.test',
            'person' => $personalName, 'url token' => 'URL-SECRET-TOKEN', 'phone' => '0551234567', 'imported name' => 'Import Person'] as $what => $needle) {
            $this->assertStringNotContainsString($needle, $all, "the trail holds the {$what}");
        }
        $this->assertStringNotContainsString('$2y$', $all);
        $this->assertStringContainsString('i***@example.test', $all, 'an invited address is kept only as a mask');
        $this->assertStringContainsString('https://hooks.example.test/in/path', $all, 'a webhook address is kept without its query');

        // The other workspace: none of A's entries, and A's own screen shows none of B's.
        $this->assertSame($bBefore, DB::table('audit_logs')->where('tenant_id', $b['tenant']->id)->count(), 'A\'s actions wrote nothing into B\'s trail');
        $this->assertSame(0, DB::table('audit_logs')->where('tenant_id', $b['tenant']->id)->where('changes', 'like', '%audited%')->count());
        $screenA = $act($admin, 'GET', '/api/v1/audit?days=30&limit=300')->assertOk()->getContent();
        $this->assertStringContainsString('data.exported', $screenA);
        $this->assertStringNotContainsString('OTHER-WORKSPACE', $screenA);
        $screenB = $act($b['admin'], 'GET', '/api/v1/audit?days=30&limit=300')->assertOk()->getContent();
        $this->assertStringNotContainsString('audited', $screenB);
        $this->assertStringNotContainsString('data.exported', $screenB);

        fwrite(STDERR, "\nran here: ".count($steps).' routes, '.array_sum(array_map('count', $steps))." entries\n");
    }
}
