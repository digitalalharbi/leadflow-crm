<?php

namespace Database\Seeders;

use App\Models\Ad;
use App\Models\AdSet;
use App\Models\Campaign;
use App\Models\Creative;
use App\Models\MetricSnapshot;
use App\Models\Project;
use App\Models\Tenant;
use App\Support\TenantContext;
use Illuminate\Database\Seeder;

/**
 * Opt-in test data for the campaign, creative and revenue screens: `leadflow:seed-e2e --with-campaigns`.
 *
 * Every row is labelled "تجريبي" (sample) so nobody mistakes it for a real account. It is a separate seeder on
 * purpose: the base fixtures keep their exact counts, and a suite that expects an empty campaigns page is not
 * disturbed. Platform figures only; no store figures are invented here.
 */
class E2ECampaignsSeeder extends Seeder
{
    public function run(): void
    {
        $tenant = Tenant::query()->where('slug', E2ESeeder::ALPHA_SLUG)->first();

        if (! $tenant) {
            return;
        }

        app(TenantContext::class)->withTenant($tenant, function (): void {
            $project = Project::query()->first();

            $plans = [
                ['meta', 'تجريبي — حملة ميتا', 'active', 40000, [[320000, 90000, 1800], [210000, 60000, 1300]]],
                ['snapchat', 'تجريبي — حملة سناب', 'active', 25000, [[150000, 70000, 900]]],
                ['tiktok', 'تجريبي — حملة تيك توك', 'paused', 15000, [[60000, 30000, 400]]],
            ];

            foreach ($plans as $i => [$platform, $name, $status, $budget, $ads]) {
                $campaign = Campaign::query()->firstOrCreate(
                    ['platform' => $platform, 'external_id' => "e2e-sample-$i"],
                    ['name' => $name, 'origin' => 'manual', 'status' => $status, 'daily_budget_minor' => $budget, 'currency' => 'SAR', 'project_id' => $project?->id],
                );
                $set = AdSet::query()->firstOrCreate(['campaign_id' => $campaign->id, 'external_id' => "e2e-sample-set-$i"], ['name' => 'تجريبي — مجموعة', 'status' => $status]);

                foreach ($ads as $j => [$spend, $impressions, $clicks]) {
                    $creative = Creative::query()->firstOrCreate(
                        ['platform' => $platform, 'external_id' => "e2e-sample-creative-$i-$j"],
                        ['name' => "تجريبي — إبداع $i-$j", 'format' => $j === 0 ? 'video' : 'image', 'headline' => 'عنوان تجريبي', 'call_to_action' => 'LEARN_MORE'],
                    );
                    $ad = Ad::query()->firstOrCreate(
                        ['campaign_id' => $campaign->id, 'external_id' => "e2e-sample-ad-$i-$j"],
                        ['ad_set_id' => $set->id, 'creative_id' => $creative->id, 'name' => "تجريبي — إعلان $i-$j", 'status' => $status],
                    );

                    foreach ([1, 2, 3, 4, 5, 6, 7] as $daysAgo) {
                        MetricSnapshot::query()->firstOrCreate(
                            ['platform' => $platform, 'level' => 'ad', 'campaign_id' => $campaign->id, 'ad_set_id' => $set->id, 'ad_id' => $ad->id, 'date' => now()->subDays($daysAgo)->toDateString()],
                            ['project_id' => $project?->id, 'spend_minor' => intdiv($spend, 7), 'impressions' => intdiv($impressions, 7), 'clicks' => intdiv($clicks, 7) ?: 1, 'currency' => 'SAR'],
                        );
                    }
                }
            }
        });
    }
}
