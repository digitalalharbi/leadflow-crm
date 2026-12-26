<?php

namespace Tests\Feature;

use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * An audit across the internal screens: every object in their payloads that carries a numeric count and a `/leads?` link
 * must equal the length of the list that link opens, on a workspace with varied non-zero data, with another workspace's leads
 * in neither. Any new card that ships with a link but a different rule fails here without anyone listing it.
 */
class EveryCardOpensItsListTest extends TestCase
{
    use RefreshDatabase;

    private function lead(array $t, string $platform, string $status, array $raw = []): void
    {
        $this->asTenant($t['tenant'], function () use ($t, $platform, $status, $raw) {
            $lead = Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+9665570'.self::uniqueDigits(5), 'status' => $status, 'platform' => $platform, 'assigned_to' => $t['admin']->id]);
            DB::table('leads')->where('id', $lead->id)->update($raw + ['created_at' => now()->subDays(2)]);
        });
    }

    /** @return list<array{path:string,count:int,href:string}> */
    private function cards(mixed $node, string $path = ''): array
    {
        $found = [];

        if (is_array($node)) {
            $count = $node['count'] ?? $node['value'] ?? null;

            if (isset($node['href']) && is_string($node['href']) && str_starts_with($node['href'], '/leads?') && is_int($count)) {
                $found[] = ['path' => $path, 'count' => $count, 'href' => $node['href']];
            }

            foreach ($node as $key => $child) {
                $found = array_merge($found, $this->cards($child, $path.'/'.$key));
            }
        }

        return $found;
    }

    public function test_every_linked_count_on_the_internal_screens_is_the_length_of_its_list(): void
    {
        $a = $this->provisionTenant('Audit A');
        $b = $this->provisionTenant('Audit B');

        foreach ([['meta', 'new', ['next_follow_up_at' => now()->subDay()]], ['meta', 'contacted', ['first_contact_at' => now()->subDay()]], ['meta', 'qualified', ['qualification_status' => 'qualified']], ['tiktok', 'new', ['is_priority' => true]], ['tiktok', 'won', ['deal_value_minor' => 150000]], ['snapchat', 'lost', []], ['google', 'appointment', []]] as [$platform, $status, $raw]) {
            $this->lead($a, $platform, $status, $raw);
        }
        foreach ([['meta', 'new', ['next_follow_up_at' => now()->subDay()]], ['meta', 'won', ['deal_value_minor' => 900000]], ['tiktok', 'qualified', ['qualification_status' => 'qualified']], ['tiktok', 'new', []]] as [$platform, $status, $raw]) {
            $this->lead($b, $platform, $status, $raw);
        }

        $this->actingAs($a['admin']);
        $payloads = [
            'home' => $this->getJson('/api/v1/dashboard/home')->assertOk()->json('data'),
            'boards' => $this->getJson('/api/v1/reports/boards?days=30&sections[]=sales_funnel&sections[]=funnel&sections[]=quality&sections[]=marketing_sales&sections[]=sources')->assertOk()->json('data'),
        ];
        foreach (['command', 'marketing', 'sales', 'team'] as $surface) {
            $payloads["decision-{$surface}"] = $this->getJson("/api/v1/reports/decision/{$surface}?days=30")->assertOk()->json('data');
        }

        $audited = 0;
        foreach ($payloads as $screen => $payload) {
            foreach ($this->cards($payload) as $card) {
                $list = (int) $this->getJson('/api/v1'.$card['href'].(str_contains($card['href'], 'per_page') ? '' : '&per_page=100'))->assertOk()->json('meta.total');
                $this->assertSame($card['count'], $list, "{$screen}{$card['path']} says {$card['count']}, its list holds {$list} ({$card['href']})");
                $audited++;
            }
        }

        $this->assertGreaterThan(0, $audited, 'the audit found no linked count at all: the walker, not the product, is broken');
    }

    public function test_a_funnel_step_opens_the_list_of_people_who_reached_it_not_a_list_that_shares_its_name(): void
    {
        $a = $this->provisionTenant('Audit C');
        $this->lead($a, 'meta', 'won', ['deal_value_minor' => 100000]);
        $this->lead($a, 'meta', 'new');

        $share = $this->actingAs($a['admin'])->postJson('/api/v1/report-shares', ['name' => 'خطوات', 'template' => 'executive', 'layout' => [['key' => 'funnel', 'on' => true]]])->assertCreated()->json('data.share');
        $this->assertNotNull($share);
        $stages = collect($this->actingAs($a['admin'])->getJson('/api/v1/reports/boards?days=30&sections[]=funnel')->assertOk()->json('data.funnel'));

        $qualified = $stages->firstWhere('key', 'qualified');
        $this->assertStringStartsWith('/leads?funnel=qualified', $qualified['href'] ?? '', 'the step counts everyone who reached it, so it opens the funnel list, not the open-state view');
        $this->assertArrayNotHasKey('href', $stages->firstWhere('key', 'replied') ?? [], 'no step list exists for replied, so no link is better than a wrong one');
    }

    public function test_a_step_link_carries_the_reports_period_so_a_narrowed_report_opens_the_same_number(): void
    {
        $a = $this->provisionTenant('Audit D');
        $this->lead($a, 'meta', 'won', ['created_at' => now()->subDay()]);
        $this->lead($a, 'meta', 'won', ['created_at' => now()->subDays(20)]);
        $this->lead($a, 'tiktok', 'won', ['created_at' => now()->subDay()]);

        $stages = collect($this->actingAs($a['admin'])->getJson('/api/v1/reports/boards?days=3&sections[]=funnel')->assertOk()->json('data.funnel'));
        $won = $stages->firstWhere('key', 'won');

        $this->assertSame(2, $won['count'], 'only the two inside the period');
        $this->assertStringContainsString('date_from=', $won['href']);
        $this->assertSame(2, (int) $this->getJson('/api/v1'.$won['href'].'&per_page=100')->assertOk()->json('meta.total'));
    }
}
