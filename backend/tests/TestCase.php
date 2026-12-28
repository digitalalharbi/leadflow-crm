<?php

namespace Tests;

use App\Domain\Access\AccessResolver;
use App\Domain\Automation\JourneyInstaller;
use App\Domain\Automation\Thresholds;
use App\Domain\Mail\MailerRegistry;
use App\Enums\IntegrationProvider;
use App\Enums\Role;
use App\Models\AutomationRule;
use App\Models\Integration;
use App\Models\Plan;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Tenancy\TenantProvisioningService;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\Support\FakeMailer;

abstract class TestCase extends BaseTestCase
{
    private static int $digits = 0;

    /**
     * Digits for a test's phone number, never the same twice in a run. A random draw from a
     * few thousand numbers collided on the tenant/phone unique index often enough to fail a
     * full run now and then — and a failed run stops a release.
     */
    protected static function uniqueDigits(int $length): string
    {
        $floor = 10 ** ($length - 1);

        return (string) ($floor + (self::$digits++ % (9 * $floor)));
    }

    protected function setUp(): void
    {
        parent::setUp();

        // No test reaches a real provider: a request nobody faked is an exception, not a network call (see
        // App\Support\OutboundGuard for the doors that do not go through the HTTP client).
        Http::preventStrayRequests();

        // Static caches must not outlive the app they were read in.
        Thresholds::flush();
        AccessResolver::flush();

        // Each test starts with no tenant bound; middleware or the helper sets it.
        app(TenantContext::class)->clear();

        // A clock sweep: `TEST_NOW=2026-12-27T23:55:00+03:00 php artisan test` runs the suite at an awkward moment (the last
        // minutes of the workspace day) to find tests that only pass at some hours. Tests that freeze their own clock override it.
        if (($frozen = env('TEST_NOW')) !== null && $frozen !== '') {
            Carbon::setTestNow($frozen);
        }
    }

    /**
     * Creates a fully provisioned tenant the same way the product does, so tests
     * exercise the real onboarding path rather than hand-built fixtures.
     *
     * @return array{tenant: Tenant, admin: User, webhook_key: string, webhook_secret: string}
     */
    protected function provisionTenant(string $company = 'Acme Realty', array $overrides = []): array
    {
        $slug = str()->slug($company).'-'.str()->lower(str()->random(5));

        $provisioned = app(TenantProvisioningService::class)->provision(array_merge([
            'company_name' => $company,
            'system_name' => $company.' CRM',
            'subdomain' => $slug,
            'admin_name' => 'Admin '.$company,
            'admin_email' => 'admin@'.$slug.'.test',
            'admin_password' => 'password123',
        ], $overrides));

        // A new company starts with its journey off and reviews it first. These tests are about one that has turned it on.
        $this->asTenant($provisioned['tenant'], fn () => AutomationRule::query()->whereNotNull('template_key')->update(['is_enabled' => true]));

        return $provisioned;
    }

    protected function makeUser(Tenant $tenant, Role $role = Role::Sales, array $attributes = []): User
    {
        return User::create(array_merge([
            'tenant_id' => $tenant->id,
            'name' => $role->label().' '.str()->random(4),
            'email' => str()->lower(str()->random(10)).'@example.test',
            'password' => 'password123',
            'role' => $role,
            'is_active' => true,
        ], $attributes));
    }

    /**
     * This process as a production deployment: told it is production, at an
     * HTTPS address on a public name. The integration ladder will not say
     * "live" for anything less, so a test that asserts live runs here.
     */
    protected function asProductionDeployment(): void
    {
        $this->app['env'] = 'production';
        config(['app.url' => 'https://app.muhtam-production.example.sa']);
    }

    /**
     * A workspace without the lead journey every workspace now starts with.
     *
     * For tests about the rule engine's own mechanics — ordering, delays,
     * tenancy, the trace — which read "the rules in this workspace" and are
     * about the rules they write themselves, not the ones installed for them.
     */
    protected function withoutJourney(Tenant $tenant): void
    {
        $this->asTenant($tenant, fn () => AutomationRule::whereIn('template_key', JourneyInstaller::RULES)->forceDelete());
    }

    /**
     * The product's one mail door, replaced by a provider the test can read: every email that any
     * path sends — a report, a digest, an alert, a lead's message — lands in `$fake->sent`.
     */
    protected function fakeMailer(bool $delivers = false): FakeMailer
    {
        $fake = new FakeMailer('fake', $delivers);
        $registry = Mockery::mock(MailerRegistry::class);
        $registry->shouldReceive('current')->andReturn($fake);
        $registry->shouldReceive('get')->andReturn($fake);
        $registry->shouldReceive('all')->andReturn([$fake]);
        $registry->shouldReceive('delivers')->andReturn(true);
        $this->app->instance(MailerRegistry::class, $registry);

        return $fake;
    }

    /**
     * The platform console answers only a session from the platform's own login (the `platform` ability). A test
     * acting as the owner acts with that session; tests about the door itself sign in for real.
     */
    public function actingAs(Authenticatable $user, $guard = null)
    {
        if ($user instanceof User && $user->isSuperAdmin()) {
            Sanctum::actingAs($user, ['platform']);

            return $this;
        }

        return parent::actingAs($user, $guard);
    }

    /** The platform owner: no tenant, platform-level authority. */
    protected function makePlatformOwner(string $email = 'owner@platform.test'): User
    {
        return User::create([
            'tenant_id' => null,
            'name' => 'Platform Owner',
            'email' => $email,
            'password' => 'password123',
            'role' => Role::SuperAdmin,
        ]);
    }

    /** Moves a company onto a catalogue plan by key, as the console would. */
    protected function putOnPlan(Tenant $tenant, string $key, array $attributes = []): Tenant
    {
        $plan = Plan::where('key', $key)->firstOrFail();
        $tenant->forceFill(array_merge(['plan_id' => $plan->id, 'plan' => $plan->key], $attributes))->save();

        return $tenant->fresh();
    }

    /** Runs a closure with the tenant context bound, for direct model work in tests. */
    /**
     * A workspace that had its own mail server typed in before mail went by approval: the one case that may still hold a
     * server password. A new workspace cannot create this through the API any more, so tests that need one seed it.
     *
     * @param  array<string,mixed>  $config
     */
    protected function legacySmtp(Tenant $tenant, array $config = [], string $password = 'p-p-p-p-p'): void
    {
        $this->asTenant($tenant, fn () => Integration::create([
            'provider' => IntegrationProvider::Email, 'name' => 'Email', 'status' => Integration::CONFIGURATION_REQUIRED,
            'config' => $config + ['host' => '127.0.0.1', 'port' => 1, 'username' => 'u', 'encryption' => 'tls', 'from_address' => 'sales@example.test'],
            'credentials' => ['password' => $password], 'is_active' => true,
        ]));
    }

    /** The platform's AI key, opened and with a quota for this workspace's plan: what the owner does in the console. */
    protected function openPlatformAi(Tenant $tenant, int $quota = 100): void
    {
        $plan = $tenant->subscriptionPlan?->key ?? $tenant->plan;
        config([
            'services.anthropic.key' => 'test-key-not-real',
            'services.anthropic.enabled' => true,
            'services.anthropic.plan_quotas' => json_encode([$plan => $quota]),
        ]);
    }

    protected function asTenant(Tenant $tenant, callable $callback): mixed
    {
        return app(TenantContext::class)->withTenant($tenant, $callback);
    }

    /**
     * The workspace's calendar day (Asia/Riyadh, the default of every test workspace) `$daysAgo` days back, as Y-m-d.
     * The product counts days in the workspace zone, so a test that names a day must name it the same way: `now()->toDateString()`
     * is UTC, and between 21:00 and 24:00 UTC it is still yesterday in Riyadh.
     */
    protected function workspaceDate(int $daysAgo = 0): string
    {
        return now()->setTimezone('Asia/Riyadh')->subDays($daysAgo)->toDateString();
    }

    /** The workspace's today as a midnight, the counterpart of `CarbonImmutable::today()` for the workspace's own day. */
    protected function workspaceToday(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->workspaceDate());
    }
}
