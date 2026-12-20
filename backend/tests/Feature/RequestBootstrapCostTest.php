<?php

namespace Tests\Feature;

use App\Domain\Platform\PlatformSettings;
use App\Support\CompanyContext;
use App\Support\TenantCache;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** What every request pays before its own work starts, and the per-workspace cache that spares the heavy reads. */
class RequestBootstrapCostTest extends TestCase
{
    use RefreshDatabase;

    /** @return list<string> */
    private function queriesDuring(callable $run): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $run();
        $log = array_map(fn ($q) => $q['query'], DB::getQueryLog());
        DB::disableQueryLog();

        return $log;
    }

    public function test_a_token_is_stamped_once_a_minute_not_on_every_call(): void
    {
        $t = $this->provisionTenant('Stamp Co');
        $token = $t['admin']->createToken('spa-test')->plainTextToken;

        $writes = $this->queriesDuring(function () use ($token) {
            for ($i = 0; $i < 6; $i++) {
                $this->withToken($token)->getJson('/api/v1/auth/me')->assertOk();
                $this->app['auth']->forgetGuards();
            }
        });

        $stamps = array_filter($writes, fn (string $q) => str_starts_with($q, 'update "personal_access_tokens"'));

        // The first call may write; the five after it, inside the minute, write nothing.
        $this->assertLessThanOrEqual(1, count($stamps), 'a token UPDATE per call is the lock queue this test exists to prevent');
        $this->assertNotNull(DB::table('personal_access_tokens')->value('last_used_at'), 'the stamp is still written');
    }

    public function test_platform_settings_are_not_read_again_on_every_request(): void
    {
        Cache::flush();

        app(PlatformSettings::class)->apply();

        $second = $this->queriesDuring(fn () => app(PlatformSettings::class)->apply());

        $this->assertSame([], array_values(array_filter($second, fn (string $q) => str_contains($q, 'platform_settings') || str_contains($q, 'pg_class'))));
    }

    public function test_a_console_change_reaches_the_next_read_at_once(): void
    {
        $settings = app(PlatformSettings::class);
        $settings->apply();
        $before = config('leadflow_mail.reply_to');

        $settings->put('mail.reply_to', 'fresh@example.test', null);
        $settings->apply();
        $this->assertSame('fresh@example.test', config('leadflow_mail.reply_to'));

        $settings->forget('mail.reply_to');
        $settings->apply();
        $this->assertSame($before, config('leadflow_mail.reply_to'));
    }

    public function test_one_workspace_never_reads_another_workspaces_cached_answer(): void
    {
        $a = $this->provisionTenant('Cache A');
        $b = $this->provisionTenant('Cache B');
        $context = app(TenantContext::class);

        $fromA = $context->withTenant($a['tenant'], fn () => TenantCache::remember('probe', 60, fn () => 'answer-of-A'));
        $fromB = $context->withTenant($b['tenant'], fn () => TenantCache::remember('probe', 60, fn () => 'answer-of-B'));
        $againA = $context->withTenant($a['tenant'], fn () => TenantCache::remember('probe', 60, fn () => 'recomputed'));

        $this->assertSame('answer-of-A', $fromA);
        $this->assertSame('answer-of-B', $fromB, 'workspace B was handed workspace A\'s cached value');
        $this->assertSame('answer-of-A', $againA, 'the cache is used inside a workspace');
        $this->assertNotSame(
            $context->withTenant($a['tenant'], fn () => TenantCache::key('probe')),
            $context->withTenant($b['tenant'], fn () => TenantCache::key('probe')),
        );
    }

    public function test_two_people_of_one_workspace_under_different_companies_do_not_share_an_entry(): void
    {
        $a = $this->provisionTenant('Cache Scope');
        $context = app(TenantContext::class);
        $company = app(CompanyContext::class);

        $context->withTenant($a['tenant'], function () use ($company) {
            $everyone = TenantCache::remember('probe', 60, fn () => 'everything');

            $company->restrictTo([7]);
            $narrow = TenantCache::remember('probe', 60, fn () => 'company-7-only');
            $company->clear();

            $this->assertSame('everything', $everyone);
            $this->assertSame('company-7-only', $narrow, 'a company-limited reader was served the unrestricted answer');
        });
    }

    public function test_nothing_is_cached_without_a_workspace(): void
    {
        $this->assertNull(TenantCache::key('probe'));
        $calls = 0;

        TenantCache::remember('probe', 60, function () use (&$calls) {
            return ++$calls;
        });
        TenantCache::remember('probe', 60, function () use (&$calls) {
            return ++$calls;
        });

        $this->assertSame(2, $calls);
    }

    public function test_the_integrations_health_report_has_a_flat_query_budget(): void
    {
        $t = $this->provisionTenant('Health Budget');
        $queries = $this->queriesDuring(fn () => $this->actingAs($t['admin'])->getJson('/api/v1/integrations/health')->assertOk());

        // Measured 39 before the lookups were batched; now it must not creep back up.
        $this->assertLessThanOrEqual(25, count($queries), implode("\n", $queries));
    }
}
