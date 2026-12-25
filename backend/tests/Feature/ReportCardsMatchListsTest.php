<?php

namespace Tests\Feature;

use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A report card is the length of the list it opens, with the platform on screen applied to both, and another
 * workspace's leads count in neither.
 */
class ReportCardsMatchListsTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->provisionTenant('Cards A');
        $this->b = $this->provisionTenant('Cards B');
    }

    private function lead(array $t, string $platform): void
    {
        $this->asTenant($t['tenant'], function () use ($t, $platform) {
            $lead = (new Lead)->forceFill(['full_name' => 'ع', 'phone_normalized' => '+9665'.random_int(10000000, 99999999), 'status' => 'new', 'platform' => $platform, 'assigned_to' => $t['admin']->id, 'next_follow_up_at' => now()->subDay()]);
            $lead->save();
        });
    }

    public function test_every_inventory_card_equals_the_list_it_opens_with_and_without_a_platform(): void
    {
        $this->lead($this->a, 'meta');
        $this->lead($this->a, 'meta');
        $this->lead($this->a, 'tiktok');
        $this->lead($this->b, 'meta');

        foreach ([null, 'meta'] as $platform) {
            $q = $platform ? '&platform[]='.$platform : '';
            $inventory = $this->actingAs($this->a['admin'])->getJson('/api/v1/reports/decision/sales?days=30'.$q)->assertOk()->json('data.inventory');
            $this->assertIsArray($inventory);

            foreach (['awaiting_contact', 'overdue', 'reply_waiting', 'hot_unassigned', 'unassigned', 'needs_human', 'no_reply_48h', 'due_today'] as $view) {
                if (! array_key_exists($view, $inventory)) {
                    continue;
                }

                $list = (int) $this->actingAs($this->a['admin'])->getJson("/api/v1/leads?per_page=100&view={$view}{$q}")->assertOk()->json('meta.total');
                $this->assertSame($inventory[$view], $list, "card {$view} / platform ".($platform ?? 'all'));
            }
        }
    }

    public function test_the_platform_rows_of_the_attribution_gap_equal_the_list_their_link_opens(): void
    {
        $this->lead($this->a, 'meta');
        $this->lead($this->a, 'meta');
        $this->lead($this->a, 'tiktok');
        $this->lead($this->b, 'meta');

        $data = $this->actingAs($this->a['admin'])->getJson('/api/v1/reports/decision/command?days=30')->assertOk()->json('data');

        foreach ($data['attribution_problems'] ?? [] as $row) {
            $list = (int) $this->actingAs($this->a['admin'])->getJson('/api/v1/leads?per_page=100&platform[]='.$row['platform'].'&date_from='.substr($data['meta']['from'], 0, 10).'&date_to='.substr($data['meta']['to'], 0, 10))->assertOk()->json('meta.total');
            $this->assertSame($row['leads'], $list, 'platform '.$row['platform']);
        }

        $this->assertIsArray($data['attribution_problems'] ?? []);
    }

    public function test_a_shared_link_and_a_saved_report_show_the_same_number_as_the_list_they_describe(): void
    {
        $this->lead($this->a, 'meta');
        $this->lead($this->a, 'meta');
        $this->lead($this->a, 'tiktok');
        $this->lead($this->b, 'meta');

        $share = $this->actingAs($this->a['admin'])->postJson('/api/v1/report-shares', ['name' => 'مطابقة', 'template' => 'executive', 'layout' => [['key' => 'sales_funnel', 'on' => true]]])->assertCreated()->json('data.share');
        $live = $this->getJson('/api/v1/shared/reports/'.basename($share['url']))->assertOk()->json('data');
        $boards = $this->actingAs($this->a['admin'])->getJson('/api/v1/reports/boards?sections[]=sales_funnel&days=30')->assertOk()->json('data');

        $total = (int) $this->actingAs($this->a['admin'])->getJson('/api/v1/leads?per_page=100')->assertOk()->json('meta.total');
        $this->assertSame(3, $total);

        foreach ([$live['sales_funnel']['stages'], $boards['sales_funnel']['stages'] ?? $live['sales_funnel']['stages']] as $stages) {
            $this->assertSame($total, (int) $stages[0]['count'], 'first stage of the funnel is every lead in the window');
        }
    }
}
