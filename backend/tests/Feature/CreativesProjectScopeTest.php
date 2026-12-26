<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Ad;
use App\Models\AdSet;
use App\Models\Campaign;
use App\Models\CreativeDraft;
use App\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * An ad has no project of its own: it belongs to its campaign's. A person limited to some projects reads and writes
 * the ads of those projects only, and an ad of another project, or of another workspace, answers not-found even
 * with its exact uuid (404, never 403: it does not admit the ad exists).
 */
class CreativesProjectScopeTest extends TestCase
{
    use RefreshDatabase;

    private function adIn(array $t, Project $project, string $name): Ad
    {
        return $this->asTenant($t['tenant'], function () use ($project, $name) {
            $c = Campaign::create(['platform' => 'meta', 'external_id' => 'c-'.$name, 'name' => 'حملة '.$name, 'origin' => Campaign::ORIGIN_SYNC, 'status' => 'active', 'project_id' => $project->id]);
            $set = AdSet::create(['campaign_id' => $c->id, 'external_id' => 's-'.$name, 'name' => 'مجموعة '.$name, 'status' => 'active']);

            return Ad::create(['campaign_id' => $c->id, 'ad_set_id' => $set->id, 'external_id' => 'a-'.$name, 'name' => 'إعلان '.$name, 'status' => 'active']);
        });
    }

    public function test_a_project_limited_person_does_not_see_ads_of_other_projects(): void
    {
        $t = $this->provisionTenant('Scoped Ads Co');
        [$mine, $theirs] = $this->asTenant($t['tenant'], fn () => [Project::create(['name' => 'مشروعي']), Project::create(['name' => 'مشروع غيري'])]);
        $myAd = $this->adIn($t, $mine, 'mine');
        $otherAd = $this->adIn($t, $theirs, 'theirs');
        $draft = $this->asTenant($t['tenant'], fn () => CreativeDraft::create(['ad_id' => $otherAd->id, 'kind' => 'copy', 'items' => ['x'], 'source' => 'user', 'status' => 'draft']));

        $pm = $this->makeUser($t['tenant'], Role::ProjectManager);
        $this->asTenant($t['tenant'], fn () => $pm->projects()->attach($mine->id));

        // The list holds mine and not theirs.
        $listed = json_encode($this->actingAs($pm)->getJson('/api/v1/creatives?days=30')->json('data.creatives'), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('إعلان mine', $listed);
        $this->assertStringNotContainsString('إعلان theirs', $listed);

        // Reads, writes and the draft of the other project are not found.
        $this->actingAs($pm)->getJson("/api/v1/creatives/{$otherAd->uuid}/drafts")->assertNotFound();
        // Writes: this role may be refused outright (403) before the ad is even looked up; either way nothing is written.
        $this->assertContains($this->actingAs($pm)->postJson("/api/v1/creatives/{$otherAd->uuid}/drafts", ['kind' => 'copy', 'items' => ['نص']])->status(), [403, 404]);
        $this->assertContains($this->actingAs($pm)->patchJson("/api/v1/creative-drafts/{$draft->uuid}", ['status' => 'used'])->status(), [403, 404]);
        $this->assertSame(1, CreativeDraft::withoutGlobalScopes()->where('ad_id', $otherAd->id)->count());
        $this->assertSame('draft', CreativeDraft::withoutGlobalScopes()->find($draft->id)->status);

        // Their own ad still works.
        $this->actingAs($pm)->getJson("/api/v1/creatives/{$myAd->uuid}/drafts")->assertOk();
    }

    public function test_an_ad_with_a_valid_uuid_from_another_workspace_is_not_found(): void
    {
        $a = $this->provisionTenant('Ads A');
        $b = $this->provisionTenant('Ads B');
        $project = $this->asTenant($b['tenant'], fn () => Project::create(['name' => 'ب']));
        $foreign = $this->adIn($b, $project, 'foreign');

        $this->actingAs($a['admin'])->getJson("/api/v1/creatives/{$foreign->uuid}/drafts")->assertNotFound();
        $this->actingAs($a['admin'])->postJson("/api/v1/creatives/{$foreign->uuid}/drafts", ['kind' => 'copy', 'items' => ['نص']])->assertNotFound();
        $this->assertStringNotContainsString('إعلان foreign', json_encode($this->actingAs($a['admin'])->getJson('/api/v1/creatives?days=30')->json(), JSON_UNESCAPED_UNICODE));
    }

    public function test_a_workspace_owner_still_sees_every_ad(): void
    {
        $t = $this->provisionTenant('Owner Ads Co');
        [$p1, $p2] = $this->asTenant($t['tenant'], fn () => [Project::create(['name' => 'أ']), Project::create(['name' => 'ب'])]);
        $this->adIn($t, $p1, 'one');
        $this->adIn($t, $p2, 'two');

        $listed = json_encode($this->actingAs($t['admin'])->getJson('/api/v1/creatives?days=30')->assertOk()->json('data.creatives'), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('إعلان one', $listed);
        $this->assertStringContainsString('إعلان two', $listed);
    }
}
