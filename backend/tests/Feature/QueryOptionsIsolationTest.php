<?php

namespace Tests\Feature;

use App\Domain\Analytics\LeadBreakdown;
use App\Enums\Role;
use App\Models\User;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;

/**
 * The routes that need query options to answer anything: the matrix of every route (`CompanyIsolationMatrixTest`) calls
 * them bare and gets a 422, so the numbers behind them were never asked for. Here Company A's people ask for every level,
 * every dimension, every window and every filter, with Company B's ids and names in the filters. Nothing of B may come
 * back — no row, no count, no name, no id — and A's own numbers must still be there, so the check means something.
 */
class QueryOptionsIsolationTest extends AdSectionsFixture
{
    /** @var list<string> */
    private array $markers = [];

    /** @var array<string,string> */
    private array $bIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    private function world(): array
    {
        $a = $this->provisionTenant('Query Alpha');
        $b = $this->provisionTenant('Query Beta');
        $this->seedAdWork($a, 'alpha');
        $this->seedAdWork($b, 'betaonly');

        $this->markers = ['betaonly', 'Query Beta', $b['admin']->email, $b['tenant']->uuid];

        foreach (['projects', 'campaigns', 'ads', 'landing_forms', 'ad_sets'] as $table) {
            $ids = DB::table($table)->where('tenant_id', $b['tenant']->id)->get(['id', 'uuid']);

            foreach ($ids as $row) {
                $this->markers[] = (string) $row->uuid;
                $this->bIds[$table] ??= (string) $row->uuid;
            }
        }

        return [$a, $b];
    }

    /** @return list<User> */
    private function actors(array $a): array
    {
        return [
            $a['admin'],
            User::factory()->create(['tenant_id' => $a['tenant']->id, 'role' => Role::Manager]),
            User::factory()->create(['tenant_id' => $a['tenant']->id, 'role' => Role::MarketingManager]),
            User::factory()->create(['tenant_id' => $a['tenant']->id, 'role' => Role::SalesManager]),
            User::factory()->create(['tenant_id' => $a['tenant']->id, 'role' => Role::Finance]),
            User::factory()->create(['tenant_id' => $a['tenant']->id, 'role' => Role::Sales]),
        ];
    }

    private function asGet(User $user, string $url)
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user)->getJson($url);
    }

    private function assertNothingOfB(string $body, string $what): void
    {
        foreach ($this->markers as $marker) {
            $this->assertStringNotContainsString($marker, $body, "{$what} carried Company B ({$marker})");
        }
    }

    /** @return array<string,string> */
    private function foreignFilters(): array
    {
        return [
            'project_id' => $this->bIds['projects'], 'campaign_id' => $this->bIds['campaigns'], 'ad_id' => $this->bIds['ads'],
            'campaign_ref' => $this->bIds['campaigns'], 'ad_ref' => $this->bIds['ads'], 'form_id' => $this->bIds['landing_forms'],
            'ad_set_id' => $this->bIds['ad_sets'],
        ];
    }

    public function test_ad_kpis_at_every_level_and_window_show_only_company_a(): void
    {
        [$a] = $this->world();
        $from = now()->subDays(10)->toDateString();
        $to = now()->toDateString();
        $sawOwn = false;

        foreach ($this->actors($a) as $user) {
            foreach (['campaign', 'ad_set', 'ad'] as $level) {
                foreach ([[], ['platform' => 'meta'], ['platform' => 'betaonly'], $this->foreignFilters()] as $extra) {
                    $res = $this->asGet($user, '/api/v1/ad-kpis?'.http_build_query(['level' => $level, 'from' => $from, 'to' => $to] + $extra));
                    $this->assertContains($res->getStatusCode(), [200, 403], "{$user->role->value} {$level}");
                    $this->assertNothingOfB($res->getContent(), "ad-kpis {$level} as {$user->role->value}");
                    $sawOwn = $sawOwn || ($res->getStatusCode() === 200 && str_contains($res->getContent(), 'alpha'));
                }
            }
        }

        $this->assertTrue($sawOwn, 'Company A\'s own ad rows come back for at least one role, so an empty answer is not the reason nothing leaked');
    }

    public function test_every_breakdown_dimension_and_cross_with_company_bs_ids_counts_nothing_of_b(): void
    {
        [$a] = $this->world();
        $dimensions = array_merge(array_keys(LeadBreakdown::COLUMNS), ['budget']);
        $foreign = $this->foreignFilters();
        $ownTotal = null;

        foreach ($this->actors($a) as $user) {
            $own = $this->asGet($user, '/api/v1/analytics/breakdown?dimension=platform');
            $this->assertContains($own->getStatusCode(), [200, 403]);

            if ($own->getStatusCode() !== 200) {
                continue;
            }

            $ownTotal = max((int) $ownTotal, (int) $own->json('data.total'));

            foreach ($dimensions as $dimension) {
                $res = $this->asGet($user, '/api/v1/analytics/breakdown?'.http_build_query(['dimension' => $dimension]));
                $this->assertNothingOfB($res->getContent(), "breakdown {$dimension} as {$user->role->value}");

                // Each cell's own link, followed: its list holds nothing of B either.
                foreach ((array) $res->json('data.rows') as $row) {
                    if (! empty($row['href'])) {
                        $this->assertNothingOfB($this->asGet($user, preg_replace('#^/?(api/v1/)?#', '/api/v1/', parse_url($row['href'], PHP_URL_PATH) ?: '/leads').'?'.parse_url($row['href'], PHP_URL_QUERY))->getContent(), "the list behind a {$dimension} cell");
                    }
                }

                foreach ($foreign as $key => $id) {
                    // Only the filters the breakdown carries narrow it; the others are ignored, and then it is Company A's own count.
                    $narrows = in_array($key, ['project_id', 'campaign_id', 'ad_id', 'campaign_ref', 'ad_ref'], true);
                    $withB = $this->asGet($user, '/api/v1/analytics/breakdown?'.http_build_query(['dimension' => $dimension, $key => $id]));
                    $this->assertNothingOfB($withB->getContent(), "breakdown {$dimension} filtered by {$key} as {$user->role->value}");
                    $narrows && $this->assertLessThanOrEqual(0, (int) $withB->json('data.total'), "{$dimension} by {$key}: a filter naming Company B's row counts nothing in Company A");
                }

                $cross = $this->asGet($user, '/api/v1/analytics/breakdown?'.http_build_query(['dimension' => $dimension, 'by' => 'status'] + $foreign));
                $this->assertNothingOfB($cross->getContent(), "cross {$dimension}×status as {$user->role->value}");
            }
        }

        $this->assertGreaterThan(0, $ownTotal, 'Company A\'s own leads are counted, so a zero for B means something');
    }

    public function test_the_journey_window_and_the_form_journey_show_only_company_a(): void
    {
        [$a] = $this->world();
        $sawOwn = false;

        foreach ($this->actors($a) as $user) {
            foreach ([1, 7, 30, 90, 365, -5] as $days) {
                $res = $this->asGet($user, '/api/v1/dashboard/journey?days='.$days);
                $this->assertNothingOfB($res->getContent(), "journey {$days} days as {$user->role->value}");
                $sawOwn = $sawOwn || ($res->getStatusCode() === 200 && (int) ($res->json('data.steps.0.count') ?? 0) > 0);
            }

            foreach (['/api/v1/tracking/forms/journey', '/api/v1/tracking/forms/'.$this->bIds['landing_forms'].'/journey', '/api/v1/tracking/forms/'.$this->bIds['landing_forms'].'/answers'] as $url) {
                $res = $this->asGet($user, $url);
                $this->assertNothingOfB($res->getContent(), "{$url} as {$user->role->value}");
            }

            foreach (['/api/v1/tracking/forms/journey?'.http_build_query($this->foreignFilters()), '/api/v1/leads?'.http_build_query($this->foreignFilters() + ['search' => 'betaonly'])] as $url) {
                $this->assertNothingOfB($this->asGet($user, $url)->getContent(), "{$url} as {$user->role->value}");
            }
        }

        $this->assertTrue($sawOwn, 'the journey counts Company A\'s own arrivals');
    }
}
