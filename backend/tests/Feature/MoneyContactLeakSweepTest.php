<?php

namespace Tests\Feature;

use App\Domain\Access\AccessResolver;
use App\Domain\Notifications\ImportantAlerts;
use App\Enums\Role;
use App\Models\Ad;
use App\Models\Anomaly;
use App\Models\Campaign;
use App\Models\Lead;
use App\Models\MetricSnapshot;
use App\Models\PermissionRule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Walks the API as a person without spend.view and contacts.view and looks for the sentinel money and contact values in
 * the whole body, wherever they are nested. HideRestrictedFields works by key name, so a figure carried as
 * `{key: 'spend', value: ...}`, in a reason, a label or a link can only be stopped at its source: this test finds those.
 */
class MoneyContactLeakSweepTest extends TestCase
{
    use RefreshDatabase;

    private const SPEND_MINOR = 98765432;

    private const PHONE = '+966551234567';

    private const EMAIL = 'sentinel.lead@leaks.example';

    /** GET endpoints that can carry the sentinels. A new endpoint that does is added here. */
    private const PATHS = [
        '/campaigns', '/campaigns/advice', '/campaigns/revenue', '/campaigns/operations', '/campaigns/platforms',
        '/creatives', '/campaign-spend', '/reports/marketing-sales', '/reports/quality', '/reports/campaign-quality',
        '/reports/performance', '/reports/sales-team', '/reports/contact-coverage', '/reports/drivers',
        '/dashboard', '/dashboard/command', '/dashboard/manager', '/dashboard/home', '/dashboard/ops',
        '/insights', '/kpis', '/insights/recommendations', '/recommended-actions', '/recommended-actions/impact',
        '/action-proposals', '/digest-centre', '/notifications', '/work/next', '/work/summary', '/tasks/board',
        '/qualification/board', '/pipeline/forecast', '/automation/insights', '/automation/summary',
        '/agents/briefings/today', '/agents/briefings/lost-risk', '/agent-reports', '/readiness', '/data-quality/repairs',
        '/reports/boards?sections[]=quality&sections[]=marketing_sales&days=30', '/reports/decision/command',
    ];

    private function plant(array $t): void
    {
        $this->asTenant($t['tenant'], function () use ($t) {
            $c = Campaign::create(['platform' => 'meta', 'external_id' => 'c-leak', 'name' => 'Leak camp', 'origin' => 'sync', 'status' => 'active', 'currency' => 'SAR']);
            $ad = Ad::create(['campaign_id' => $c->id, 'external_id' => 'a-leak', 'name' => 'Leak ad', 'status' => 'active']);
            MetricSnapshot::create(['campaign_id' => $c->id, 'ad_id' => $ad->id, 'platform' => 'meta', 'level' => 'ad', 'date' => now()->toDateString(), 'spend_minor' => self::SPEND_MINOR, 'impressions' => 90000, 'clicks' => 900, 'currency' => 'SAR']);
            foreach (range(1, 12) as $i) {
                $lead = Lead::create(['full_name' => 'ع', 'phone' => self::PHONE, 'phone_normalized' => '+9665'.str_pad((string) (1234500 + $i), 8, '0', STR_PAD_LEFT), 'email' => self::EMAIL, 'status' => 'new', 'platform' => 'meta', 'campaign_id' => 'c-leak', 'assigned_to' => $t['admin']->id]);
                DB::table('leads')->where('id', $lead->id)->update(['ad_ref_id' => $ad->id, 'campaign_ref_id' => $c->id]);
            }
        });

        // The findings that carry money, and the alert sent to managers when one is raised.
        $this->asTenant($t['tenant'], function () {
            foreach (['spend_no_qualified' => 'critical', 'cpl_spike' => 'warning'] as $kind => $severity) {
                Anomaly::create(['kind' => $kind, 'subject' => 'Leak camp', 'severity' => $severity, 'detected_on' => now()->toDateString(), 'observed' => self::SPEND_MINOR / 100, 'expected' => 123.4,
                    'context' => ['frame' => ['evidence' => ['observed' => self::SPEND_MINOR / 100, 'expected' => 123.4, 'sample' => 20], 'confidence' => 'medium', 'link' => '/campaigns']]]);
            }
            ImportantAlerts::budgetAnomaly('leak:one', 'إنفاق بلا عملاء مؤهلين', 'أُنفق '.(self::SPEND_MINOR / 100).' ر.س. في آخر ٣ أيام', '/campaigns', 'أُنفق مبلغ في آخر ٣ أيام');
        });
    }

    private function restricted(array $t): User
    {
        $user = $this->makeUser($t['tenant'], Role::Manager);
        foreach (['spend.view', 'contacts.view', 'revenue.view'] as $permission) {
            $this->asTenant($t['tenant'], fn () => PermissionRule::create(['layer' => 'role', 'role_key' => 'manager', 'permission' => $permission, 'effect' => 'deny']));
        }
        AccessResolver::flush();

        return $user->fresh();
    }

    /** @return list<string> where in the body a sentinel sits */
    private function find(mixed $value, string $at = ''): array
    {
        $hits = [];
        if (is_array($value)) {
            foreach ($value as $k => $v) {
                $hits = array_merge($hits, $this->find($v, $at.'.'.$k));
            }

            return $hits;
        }
        $money = [self::SPEND_MINOR, self::SPEND_MINOR / 100, 987654, 987655];
        if ((is_int($value) || is_float($value)) && (in_array($value, $money, false) || abs((float) $value - self::SPEND_MINOR / 100) < 0.01)) {
            $hits[] = $at.' = '.$value;
        }
        if (is_string($value)) {
            foreach (['98765432', '987654', '987,654', '٩٨٧', 'sentinel.lead@leaks', '551234567', '5512345'] as $needle) {
                if (str_contains($value, $needle)) {
                    $hits[] = $at.' contains '.$needle;
                }
            }
        }

        return $hits;
    }

    public function test_nothing_the_person_may_not_see_is_anywhere_in_the_body_and_the_sentinels_do_exist_for_the_admin(): void
    {
        $a = $this->provisionTenant('Leak A');
        $b = $this->provisionTenant('Leak B');
        // The restricted manager exists before the alert is raised, as in life: the alert is sent to whoever is a manager then.
        $manager = $this->restricted($a);
        $this->plant($a);
        $this->plant($b);

        // Control: the admin sees the money somewhere, so a clean run for the manager means something.
        $seen = 0;
        foreach (self::PATHS as $path) {
            $res = $this->actingAs($a['admin'])->getJson('/api/v1'.$path);
            $n = count($this->find($res->json()));
            $seen += $n;
            fwrite(STDERR, sprintf("ADMIN %-45s status %d hits %d bytes %d\n", $path, $res->status(), $n, strlen($res->getContent())));
        }
        $this->assertGreaterThan(0, $seen, 'the sentinel never appears for the admin: the walk proves nothing');

        $leaks = [];
        foreach (self::PATHS as $path) {
            $res = $this->actingAs($manager)->getJson('/api/v1'.$path);
            if ($res->status() >= 500) {
                $leaks[] = "$path answered {$res->status()}";

                continue;
            }
            foreach ($this->find($res->json()) as $hit) {
                $leaks[] = "$path $hit";
            }
        }

        $this->assertSame([], $leaks, "leaks:\n".implode("\n", $leaks));
    }
}
