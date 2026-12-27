<?php

namespace Tests\Feature;

use App\Domain\Tracking\Forms\FormTemplates;
use App\Models\LandingForm;
use App\Models\Lead;
use App\Models\Project;
use App\Models\TrackingLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Where customers came in, by door: QR, link, platform form, marked, direct, unknown — and how well the click ids and UTM arrive.
 *
 * Tenant isolation: test_another_workspace_counts_none_of_it.
 */
class EntryLevelsTest extends TestCase
{
    use RefreshDatabase;

    private function lead(array $t, string $n, array $attrs = []): Lead
    {
        return $this->asTenant($t['tenant'], function () use ($n, $attrs) {
            $lead = Lead::create(['full_name' => "عميل {$n}", 'phone' => '+9665513'.str_pad($n, 5, '0', STR_PAD_LEFT), 'phone_normalized' => '+9665513'.str_pad($n, 5, '0', STR_PAD_LEFT), 'status' => 'new']);
            $lead->forceFill($attrs)->save();

            return $lead;
        });
    }

    public function test_each_customer_is_counted_once_at_the_door_they_used_and_direct_is_not_unknown(): void
    {
        $t = $this->provisionTenant('Entry A');
        $project = $this->asTenant($t['tenant'], fn () => Project::create(['name' => 'P']));
        $qr = $this->asTenant($t['tenant'], fn () => TrackingLink::create(['token' => 'qr'.random_int(100000, 999999), 'name' => 'QR', 'channel' => 'qr', 'kind' => 'qr', 'mode' => 'landing', 'project_id' => $project->id]));
        $link = $this->asTenant($t['tenant'], fn () => TrackingLink::create(['token' => 'ln'.random_int(100000, 999999), 'name' => 'L', 'channel' => 'meta', 'mode' => 'landing', 'project_id' => $project->id]));

        $this->lead($t, '1', ['first_touch_link_id' => $qr->id, 'platform' => 'meta']);
        $this->lead($t, '2', ['first_touch_link_id' => $link->id, 'platform' => 'meta', 'utm_source' => 'meta', 'utm_campaign' => 'c', 'click_ids' => ['fbclid' => 'abc']]);
        $this->lead($t, '3', ['first_touch_link_id' => $link->id, 'platform' => 'meta']);
        $this->lead($t, '4', ['platform' => 'snapchat', 'form_id' => 'F1', 'campaign_id' => 'C1']);
        $this->lead($t, '5', ['platform' => 'google', 'utm_source' => 'google', 'click_id' => 'g1']);
        $this->lead($t, '6', ['platform' => 'direct']);
        $this->lead($t, '7', ['platform' => 'tiktok']);

        $r = $this->actingAs($t['admin'])->getJson('/api/v1/tracking/entry?days=30')->assertOk()->json('data');
        $by = collect($r['levels'])->pluck('leads', 'key')->all();

        $this->assertSame(7, $r['total']);
        $this->assertSame(['qr' => 1, 'link' => 2, 'form' => 0, 'platform' => 1, 'marked' => 1, 'direct' => 1, 'unknown' => 1], $by);
        $this->assertSame($r['total'], array_sum($by), 'the levels add up to the customers');

        $meta = collect($r['click_ids'])->firstWhere('platform', 'meta');
        $this->assertSame(3, $meta['leads']);
        $this->assertSame(1, $meta['with_id']);
        $this->assertEquals(33.3, $meta['rate']);
        $this->assertSame([], $r['pages'], 'no page, no row — never an empty page row of zeros');
    }

    public function test_each_page_is_a_door_with_its_own_utm_and_click_id_coverage(): void
    {
        $t = $this->provisionTenant('Entry Pages');
        $project = $this->asTenant($t['tenant'], fn () => Project::create(['name' => 'P']));
        $formId = $this->actingAs($t['admin'])->postJson('/api/v1/tracking/forms', ['name' => 'صفحة الحجز', 'project_id' => $project->uuid] + FormTemplates::get('investment_qualification'))->assertCreated()->json('data.form.id');
        $form = $this->asTenant($t['tenant'], fn () => LandingForm::where('uuid', $formId)->first());

        $this->lead($t, '1', ['landing_form_id' => $form->id, 'platform' => 'meta', 'utm_source' => 'meta', 'utm_campaign' => 'c', 'click_ids' => ['fbclid' => 'a']]);
        $this->lead($t, '2', ['landing_form_id' => $form->id, 'platform' => 'meta']);

        $r = $this->actingAs($t['admin'])->getJson('/api/v1/tracking/entry')->assertOk()->json('data');

        $this->assertCount(1, $r['pages']);
        $this->assertSame('صفحة الحجز', $r['pages'][0]['name']);
        $this->assertSame(2, $r['pages'][0]['leads']);
        $this->assertEquals(50, $r['pages'][0]['utm_rate']);
        $this->assertEquals(50, $r['pages'][0]['click_id_rate']);
    }

    public function test_every_level_opens_a_list_as_long_as_its_count_and_another_workspace_is_in_none(): void
    {
        $a = $this->provisionTenant('Entry List A');
        $b = $this->provisionTenant('Entry List B');
        $this->lead($a, '1', ['platform' => 'direct']);
        $this->lead($a, '2', ['platform' => 'website']);
        $this->lead($a, '3', ['platform' => 'tiktok']);
        $this->lead($a, '4', ['platform' => 'google', 'utm_source' => 'google']);
        $this->lead($b, '5', ['platform' => 'direct']);
        $this->lead($b, '6', ['platform' => 'direct']);

        $r = $this->actingAs($a['admin'])->getJson('/api/v1/tracking/entry')->assertOk()->json('data');
        $this->assertSame(4, $r['total']);

        foreach ($r['levels'] as $level) {
            $list = $this->actingAs($a['admin'])->getJson('/api/v1'.$level['href'].'&per_page=100')->assertOk()->json('meta.total');
            $this->assertSame($level['leads'], $list, "{$level['key']}: the number is the length of its list");
        }

        $this->assertSame(['marked' => 1, 'direct' => 2, 'unknown' => 1], collect($r['levels'])->where('leads', '>', 0)->pluck('leads', 'key')->all());
    }

    public function test_another_workspace_counts_none_of_it(): void
    {
        $a = $this->provisionTenant('Entry A2');
        $b = $this->provisionTenant('Entry B2');
        $this->lead($a, '1', ['platform' => 'direct']);

        $r = $this->actingAs($b['admin'])->getJson('/api/v1/tracking/entry')->assertOk()->json('data');

        $this->assertSame(0, $r['total']);
        $this->assertNull($r['utm']['rate']);
        $this->assertSame([], $r['click_ids']);
    }
}
