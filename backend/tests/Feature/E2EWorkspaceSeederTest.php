<?php

namespace Tests\Feature;

use App\Models\Ad;
use App\Models\Campaign;
use App\Models\Partner;
use App\Models\Tenant;
use App\Support\TenantContext;
use Database\Seeders\E2ESeeder;
use Database\Seeders\E2EWorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The opt-in sample data (`leadflow:seed-e2e --with-workspace`) lands in the alpha fixture tenant only, is labelled as
 * a sample, and running it twice adds nothing. Nothing of it is visible to the other fixture tenant.
 */
class E2EWorkspaceSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_seeds_a_labelled_repository_and_partners_for_one_tenant_only_and_twice_is_the_same(): void
    {
        $this->seed(E2ESeeder::class);
        $this->seed(E2EWorkspaceSeeder::class);
        $this->seed(E2EWorkspaceSeeder::class);
        $this->artisan('leadflow:seed-e2e', ['--with-workspace' => true])->assertSuccessful();

        $alpha = Tenant::query()->where('slug', E2ESeeder::ALPHA_SLUG)->firstOrFail();
        $beta = Tenant::query()->where('slug', E2ESeeder::BETA_SLUG)->firstOrFail();
        $context = app(TenantContext::class);

        $context->withTenant($alpha, function (): void {
            $this->assertSame(3, Partner::query()->count());
            $this->assertSame(3, Campaign::query()->count());
            $this->assertGreaterThan(0, Ad::query()->count());
            $this->assertTrue(Partner::query()->get()->every(fn ($partner) => str_starts_with($partner->name, 'تجريبي')));
        });

        $context->withTenant($beta, function (): void {
            $this->assertSame(0, Partner::query()->count());
            $this->assertSame(0, Campaign::query()->count());
        });
    }
}
