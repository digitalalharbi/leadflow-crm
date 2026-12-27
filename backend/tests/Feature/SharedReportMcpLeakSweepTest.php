<?php

namespace Tests\Feature;

use App\Domain\Access\AccessResolver;
use App\Domain\Mcp\AppAccess;
use App\Domain\Reports\ReportTemplates;
use App\Enums\Role;
use App\Models\Ad;
use App\Models\Campaign;
use App\Models\Lead;
use App\Models\MetricSnapshot;
use App\Models\PermissionRule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The other half of the leak sweep: a public shared report (page and download) and what an AI client reads through MCP.
 * Guard values for spend, phone, email and a customer's name are planted in two workspaces; none may appear, at any depth
 * or in the CSV, where the link's sections or the key owner's role do not allow it.
 */
class SharedReportMcpLeakSweepTest extends TestCase
{
    use RefreshDatabase;

    private const SPEND_MINOR = 98765432;

    private const NAME = 'ZZGuardCustomerName';

    private const PHONE = '+966551234567';

    private const EMAIL = 'guard.lead@leaks.example';

    private function plant(array $t): void
    {
        $this->asTenant($t['tenant'], function () use ($t) {
            $c = Campaign::create(['platform' => 'meta', 'external_id' => 'c-guard', 'name' => 'Guard camp', 'origin' => 'sync', 'status' => 'active', 'currency' => 'SAR']);
            $ad = Ad::create(['campaign_id' => $c->id, 'external_id' => 'a-guard', 'name' => 'Guard ad', 'status' => 'active']);
            MetricSnapshot::create(['campaign_id' => $c->id, 'ad_id' => $ad->id, 'platform' => 'meta', 'level' => 'ad', 'date' => now()->toDateString(), 'spend_minor' => self::SPEND_MINOR, 'impressions' => 90000, 'clicks' => 900, 'currency' => 'SAR']);
            foreach (range(1, 12) as $i) {
                $lead = Lead::create(['full_name' => self::NAME, 'phone' => self::PHONE, 'phone_normalized' => '+9665'.str_pad((string) (1234500 + $i), 8, '0', STR_PAD_LEFT), 'email' => self::EMAIL, 'status' => $i % 3 === 0 ? 'qualified' : 'new', 'platform' => 'meta', 'campaign_id' => 'c-guard', 'assigned_to' => $t['admin']->id]);
                DB::table('leads')->where('id', $lead->id)->update(['ad_ref_id' => $ad->id, 'campaign_ref_id' => $c->id]);
            }
        });
    }

    /** @return list<string> where in the data a guard value sits */
    private function find(mixed $value, string $at = '', bool $contacts = true): array
    {
        if (is_array($value)) {
            $hits = [];
            foreach ($value as $k => $v) {
                $hits = array_merge($hits, $this->find($v, $at.'.'.$k, $contacts));
            }

            return $hits;
        }
        if ((is_int($value) || is_float($value)) && (in_array($value, [self::SPEND_MINOR, 987654], false) || abs((float) $value - self::SPEND_MINOR / 100) < 0.01)) {
            return [$at.' = '.$value];
        }

        return is_string($value) ? $this->findText($value, $at) : [];
    }

    /** @return list<string> */
    private function findText(string $text, string $at, bool $name = true): array
    {
        $hits = [];
        foreach (array_filter(['98765432', '987654', '987,654', $name ? self::NAME : null, 'guard.lead@leaks', '551234567']) as $needle) {
            if (str_contains($text, $needle)) {
                $hits[] = $at.' contains '.$needle;
            }
        }

        return $hits;
    }

    public function test_a_shared_report_without_the_money_sections_carries_no_money_and_no_customer_in_the_page_or_the_download(): void
    {
        $a = $this->provisionTenant('Share A');
        $b = $this->provisionTenant('Share B');
        $this->plant($a);
        $this->plant($b);

        $money = ReportTemplates::MONEY;
        $layout = collect(ReportTemplates::SECTIONS)->reject(fn ($s) => in_array($s, $money, true) || in_array($s, ReportTemplates::PARTNER_ONLY, true))->map(fn ($s) => ['key' => $s, 'on' => true])->values()->all();

        $share = $this->actingAs($a['admin'])->postJson('/api/v1/report-shares', ['name' => 'Guard', 'template' => 'management', 'days' => 30, 'layout' => $layout, 'allow_download' => true])->assertCreated()->json('data.share');
        $token = basename($share['url']);

        $res = $this->getJson("/api/v1/shared/reports/{$token}")->assertOk();
        $this->assertGreaterThan(5, count($res->json('data.sections') ?? []), 'the walk must cover many sections');
        $this->assertNotContains('kpi_cost', $res->json('data.sections'));
        $leaks = array_map(fn ($h) => "page$h", $this->find($res->json('data')));

        $csv = $this->get("/api/v1/shared/reports/{$token}/export?format=csv")->assertOk()->streamedContent();
        foreach ($this->findText($csv, 'csv') as $hit) {
            $leaks[] = $hit;
        }

        $this->assertSame([], $leaks, "leaks:\n".implode("\n", $leaks));

        // Control: with the money sections on, the guard spend IS in the page, so the clean run above means something.
        $with = $this->actingAs($a['admin'])->postJson('/api/v1/report-shares', ['name' => 'Guard money', 'template' => 'management', 'days' => 30, 'layout' => array_merge($layout, [['key' => 'kpi_cost', 'on' => true], ['key' => 'campaigns', 'on' => true]])])->assertCreated()->json('data.share');
        $page = $this->getJson('/api/v1/shared/reports/'.basename($with['url']))->assertOk()->json('data');
        $this->assertNotSame([], $this->find($page), 'the guard spend never appears even with kpi_cost on');
    }

    public function test_what_an_ai_client_reads_through_mcp_is_what_the_key_owners_role_allows(): void
    {
        $a = $this->provisionTenant('Mcp A');
        $b = $this->provisionTenant('Mcp B');
        $this->plant($a);
        $this->plant($b);

        $manager = $this->makeUser($a['tenant'], Role::Manager);
        foreach (['spend.view', 'contacts.view', 'revenue.view'] as $permission) {
            $this->asTenant($a['tenant'], fn () => PermissionRule::create(['layer' => 'role', 'role_key' => 'manager', 'permission' => $permission, 'effect' => 'deny']));
        }
        AccessResolver::flush();

        $key = $this->actingAs($a['admin'])->postJson('/api/v1/api-keys', ['name' => 'AI', 'scopes' => ['app:read', 'leads:read']])->assertCreated()->json('data.plain');
        $adminKeyId = DB::table('api_keys')->where('tenant_id', $a['tenant']->id)->value('id');

        $read = function (string $path) use ($key) {
            app('auth')->forgetGuards();

            return $this->withHeader('Authorization', 'Bearer '.$key)->postJson('/api/v1/public/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'app_read', 'arguments' => ['path' => $path]]]);
        };
        $paths = array_values(array_filter(AppAccess::READS, fn ($p) => ! str_contains($p, '{')));

        // As the admin the guard values must be reachable, otherwise the walk proves nothing.
        $seen = 0;
        foreach ($paths as $path) {
            $seen += count($this->findText((string) $read($path)->json('result.content.0.text'), $path, false));
        }
        $this->assertGreaterThan(0, $seen, 'no guard value reachable for the admin');

        // The same key, now owned by the restricted manager.
        DB::table('api_keys')->where('id', $adminKeyId)->update(['created_by' => $manager->id]);

        $leaks = [];
        foreach ($paths as $path) {
            foreach ($this->findText((string) $read($path)->json('result.content.0.text'), $path, false) as $hit) {
                $leaks[] = $hit;
            }
        }

        $this->assertSame([], $leaks, "leaks:\n".implode("\n", $leaks));
    }

    public function test_the_key_scoped_lead_tools_give_the_issuer_no_contact_details_they_may_not_have(): void
    {
        $a = $this->provisionTenant('Mcp Scoped');
        $this->plant($a);
        $manager = $this->makeUser($a['tenant'], Role::Manager);
        $this->asTenant($a['tenant'], fn () => PermissionRule::create(['layer' => 'role', 'role_key' => 'manager', 'permission' => 'contacts.view', 'effect' => 'deny']));
        AccessResolver::flush();

        $key = $this->actingAs($a['admin'])->postJson('/api/v1/api-keys', ['name' => 'AI', 'scopes' => ['leads:read', 'projects:read']])->assertCreated()->json('data.plain');
        $call = function (string $tool, array $args = []) use ($key) {
            app('auth')->forgetGuards();

            return (string) $this->withHeader('Authorization', 'Bearer '.$key)->postJson('/api/v1/public/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $args]])->json('result.content.0.text');
        };
        $uuid = $this->asTenant($a['tenant'], fn () => Lead::query()->value('uuid'));
        $tools = [['list_leads', []], ['get_lead', ['id' => $uuid]], ['leads_report', []], ['count_leads_by_status', []], ['list_projects', []]];

        $admin = 0;
        foreach ($tools as [$tool, $args]) {
            $admin += count($this->findText($call($tool, $args ?? []), $tool, false));
        }
        $this->assertGreaterThan(0, $admin, 'no contact detail reachable for the admin key');

        DB::table('api_keys')->where('tenant_id', $a['tenant']->id)->update(['created_by' => $manager->id]);

        $leaks = [];
        foreach ($tools as [$tool, $args]) {
            foreach ($this->findText($call($tool, $args ?? []), $tool, false) as $hit) {
                $leaks[] = $hit;
            }
        }
        $this->assertSame([], $leaks, "leaks:\n".implode("\n", $leaks));
    }
}
