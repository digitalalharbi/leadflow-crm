<?php

namespace Database\Seeders;

use App\Models\Partner;
use App\Models\Tenant;
use App\Support\TenantContext;
use Illuminate\Database\Seeder;

/**
 * Opt-in test data for the partners screen (the development tab already has its repository, pull requests and deployments in the base fixtures): `leadflow:seed-e2e --with-workspace`.
 *
 * Every row is labelled "تجريبي" (sample). Separate from the base fixtures so their counts stay exactly as they were.
 */
class E2EWorkspaceSeeder extends Seeder
{
    public function run(): void
    {
        $tenant = Tenant::query()->where('slug', E2ESeeder::ALPHA_SLUG)->first();

        if (! $tenant) {
            return;
        }

        app(TenantContext::class)->withTenant($tenant, function (): void {
            foreach ([
                ['تجريبي — وسيط', 'broker', 'percentage'],
                ['تجريبي — مؤثر', 'influencer', 'fixed'],
                ['تجريبي — شريك تابع', 'affiliate', 'percentage'],
            ] as [$name, $type, $commission]) {
                Partner::query()->firstOrCreate(
                    ['name' => $name],
                    [
                        'type' => $type, 'company' => 'شركة تجريبية', 'commission_type' => $commission,
                        'commission_percent' => $commission === 'percentage' ? 2.5 : null,
                        'commission_fixed_minor' => $commission === 'fixed' ? 50000 : null,
                        'show_revenue' => false, 'is_active' => true,
                    ],
                );
            }
        });
    }
}
