<?php

namespace Database\Seeders;

use App\Models\Ad;
use App\Models\AdSet;
use App\Models\Campaign;
use App\Models\Lead;
use App\Models\Tenant;
use App\Support\TenantContext;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Opt-in test data for the campaign-advice list: `leadflow:seed-e2e --with-advice`.
 *
 * One live campaign (with one ad) that buys leads almost nobody qualifies, and one that does well, so the advice list has a
 * campaign row, a source row and an ad row, each judged on its own level's base. Every name is labelled "تجريبي". A separate
 * seeder on purpose: the base fixtures and `--with-campaigns` keep their exact counts for the specs that rely on them.
 */
class E2EAdviceSeeder extends Seeder
{
    public function run(): void
    {
        $tenant = Tenant::query()->where('slug', E2ESeeder::ALPHA_SLUG)->first();

        if (! $tenant) {
            return;
        }

        app(TenantContext::class)->withTenant($tenant, function (): void {
            foreach ([
                ['snapchat', 'e2e-advice-noisy', 'تجريبي — حملة جودتها منخفضة', 'ad-noisy', 11, 1],
                ['tiktok', 'e2e-advice-good', 'تجريبي — حملة جودتها عالية', 'ad-good', 2, 8],
            ] as [$platform, $externalId, $name, $adId, $unqualified, $qualified]) {
                $campaign = Campaign::query()->firstOrCreate(
                    ['platform' => $platform, 'external_id' => $externalId],
                    ['name' => $name, 'origin' => Campaign::ORIGIN_SYNC, 'status' => 'active'],
                );
                $set = AdSet::query()->firstOrCreate(['campaign_id' => $campaign->id, 'external_id' => "{$externalId}-set"], ['name' => 'تجريبي — مجموعة']);
                $ad = Ad::query()->firstOrCreate(['campaign_id' => $campaign->id, 'ad_set_id' => $set->id, 'external_id' => $adId], ['name' => 'تجريبي — إعلان', 'status' => 'active']);

                foreach ([['new', $unqualified], ['qualified', $qualified]] as [$status, $count]) {
                    for ($i = 0; $i < $count; $i++) {
                        $lead = Lead::create(['full_name' => 'عميل تجريبي', 'phone_normalized' => '+96655'.str_pad((string) random_int(0, 9999999), 7, '0', STR_PAD_LEFT), 'status' => $status, 'platform' => $platform]);
                        DB::table('leads')->where('id', $lead->id)->update([
                            'campaign_ref_id' => $campaign->id, 'campaign_id' => $externalId, 'ad_ref_id' => $ad->id, 'ad_id' => $adId, 'created_at' => now()->subDay(),
                        ]);
                    }
                }
            }
        });
    }
}
