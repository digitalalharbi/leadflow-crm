<?php

namespace Tests\Feature;

use App\Domain\Reports\ReportTemplates;
use App\Models\Ad;
use App\Models\AdSet;
use App\Models\Campaign;
use App\Models\LandingForm;
use App\Models\Lead;
use App\Models\MetricSnapshot;
use App\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A workspace with one campaign, two projects and one ad each, a form each, and leads with a distinctive name, phone and email:
 * the shared ground of the three ad-section tests. Not a test itself.
 */
abstract class AdSectionsFixture extends TestCase
{
    use RefreshDatabase;

    protected const NAME = 'سري-اسم-عميل';

    protected const EMAIL = 'secret-person@example.test';

    /** @return array{p1:Project,p2:Project,ad1:Ad,ad2:Ad,f1:LandingForm,f2:LandingForm} */
    protected function seedAdWork(array $t, string $tag): array
    {
        return $this->asTenant($t['tenant'], function () use ($tag) {
            $p1 = Project::create(['name' => "P1 {$tag}"]);
            $p2 = Project::create(['name' => "P2 {$tag}"]);
            $campaign = Campaign::create(['platform' => 'meta', 'external_id' => "shared-{$tag}", 'name' => "حملة {$tag}", 'origin' => 'sync', 'status' => 'active', 'currency' => 'SAR']);
            $set = AdSet::create(['campaign_id' => $campaign->id, 'external_id' => "s-{$tag}", 'name' => 'م']);
            $ad1 = Ad::create(['campaign_id' => $campaign->id, 'ad_set_id' => $set->id, 'external_id' => "a1-{$tag}", 'name' => "إعلان واحد {$tag}", 'status' => 'active']);
            $ad2 = Ad::create(['campaign_id' => $campaign->id, 'ad_set_id' => $set->id, 'external_id' => "a2-{$tag}", 'name' => "إعلان اثنان {$tag}", 'status' => 'active']);
            $f1 = LandingForm::create(['project_id' => $p1->id, 'name' => "نموذج واحد {$tag}", 'status' => 'draft', 'fields' => []]);
            $f2 = LandingForm::create(['project_id' => $p2->id, 'name' => "نموذج اثنان {$tag}", 'status' => 'draft', 'fields' => []]);

            foreach ([[$p1, $ad1, $f1, 5, 2], [$p2, $ad2, $f2, 7, 3]] as [$project, $ad, $form, $n, $won]) {
                foreach (range(1, $n) as $i) {
                    $lead = Lead::create(['full_name' => self::NAME, 'email' => self::EMAIL, 'phone_normalized' => '+9665520'.self::uniqueDigits(5), 'status' => $i <= $won ? 'won' : 'new', 'platform' => 'meta']);
                    DB::table('leads')->where('id', $lead->id)->update(['project_id' => $project->id, 'ad_ref_id' => $ad->id, 'landing_form_id' => $form->id, 'created_at' => now()->subDay()]);
                }

                MetricSnapshot::create(['project_id' => $project->id, 'platform' => 'meta', 'level' => 'ad', 'campaign_id' => $campaign->id, 'ad_set_id' => $set->id, 'ad_id' => $ad->id, 'date' => now()->subDay()->toDateString(), 'spend_minor' => 123_400, 'currency' => 'SAR']);
            }

            return compact('p1', 'p2', 'ad1', 'ad2', 'f1', 'f2');
        });
    }

    /** @param list<string> $on @param array<string,mixed> $extra */
    protected function linkFor(array $t, array $on, array $extra = []): array
    {
        $layout = array_map(fn (string $key) => ['key' => $key, 'on' => in_array($key, $on, true)], ReportTemplates::SECTIONS);
        $share = $this->actingAs($t['admin'])->postJson('/api/v1/report-shares', ['name' => 'إعلانات', 'template' => 'executive', 'layout' => $layout] + $extra)->assertCreated()->json('data.share');

        return ['token' => basename($share['url']), 'payload' => $this->getJson('/api/v1/shared/reports/'.basename($share['url']))->assertOk()->json('data')];
    }
}
