<?php

namespace Tests\Feature;

use App\Domain\Insights\OptimisationHints;
use App\Models\Campaign;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Hints about where the serious customer comes from: restrained (never from a handful of leads), carrying the sample
 * size behind every claim, scoped to the workspace — and never an action on spend or on an ad.
 */
class OptimisationHintsTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = $this->provisionTenant('Hints Co');
    }

    private function campaign(array $t, string $name): Campaign
    {
        return $this->asTenant($t['tenant'], fn () => Campaign::create(['platform' => 'meta', 'name' => $name, 'origin' => 'manual', 'status' => 'active', 'currency' => 'SAR']));
    }

    /** @param array<string,mixed> $attributes */
    private function leads(array $t, Campaign $campaign, int $n, array $attributes = [], ?int $contactAfterMinutes = null): void
    {
        $this->asTenant($t['tenant'], function () use ($campaign, $n, $attributes, $contactAfterMinutes) {
            foreach (range(1, $n) as $i) {
                $created = now()->subDays(3)->subMinutes($i);
                $lead = Lead::create(array_merge([
                    'full_name' => 'عميل', 'phone_normalized' => '+9665'.random_int(10000000, 99999999), 'status' => 'new', 'platform' => 'meta',
                    'campaign_ref_id' => $campaign->id, 'campaign_name' => $campaign->name,
                ], $attributes));
                $lead->forceFill(['created_at' => $created, 'first_contact_at' => $contactAfterMinutes === null ? null : $created->copy()->addMinutes($contactAfterMinutes)])->saveQuietly();
            }
        });
    }

    private function hints(array $t): array
    {
        return $this->asTenant($t['tenant'], fn () => (new OptimisationHints)->build(now()->subDays(30), now()));
    }

    private function find(array $hints, string $key): ?array
    {
        return collect($hints)->firstWhere('key', $key);
    }

    public function test_a_big_campaign_that_qualifies_far_fewer_is_named_with_its_sample_sizes(): void
    {
        $volume = $this->campaign($this->t, 'حجم');
        $quality = $this->campaign($this->t, 'جودة');
        $this->leads($this->t, $volume, 40, ['status' => 'new'], 20);
        $this->leads($this->t, $volume, 2, ['status' => 'qualified'], 20);
        $this->leads($this->t, $quality, 12, ['status' => 'qualified'], 20);
        $this->leads($this->t, $quality, 8, ['status' => 'new'], 20);

        $hint = $this->find($this->hints($this->t), 'volume_vs_quality');

        $this->assertNotNull($hint);
        $this->assertSame('حجم', $hint['values']['a']);
        $this->assertSame('جودة', $hint['values']['b']);
        $this->assertSame(42, $hint['values']['leads_a']);
        $this->assertSame(20, $hint['values']['leads_b']);
        $this->assertSame('recommendation', $hint['kind']);
    }

    public function test_a_handful_of_leads_is_not_a_hint(): void
    {
        $a = $this->campaign($this->t, 'أ');
        $b = $this->campaign($this->t, 'ب');
        $this->leads($this->t, $a, 6, ['status' => 'new'], 10);
        $this->leads($this->t, $b, 6, ['status' => 'qualified'], 10);

        $this->assertNull($this->find($this->hints($this->t), 'volume_vs_quality'));
        $this->assertNull($this->find($this->hints($this->t), 'slow_first_contact'));
    }

    public function test_a_campaign_whose_leads_wait_far_longer_than_the_norm_is_named(): void
    {
        $fast = $this->campaign($this->t, 'سريعة');
        $slow = $this->campaign($this->t, 'بطيئة');
        $this->leads($this->t, $fast, 30, [], 15);
        $this->leads($this->t, $slow, 12, [], 600);

        $hint = $this->find($this->hints($this->t), 'slow_first_contact');

        $this->assertNotNull($hint);
        $this->assertSame('بطيئة', $hint['values']['name']);
        $this->assertSame(12, $hint['values']['contacted']);
        $this->assertGreaterThanOrEqual(120, $hint['values']['minutes']);
    }

    public function test_leads_nobody_has_tried_are_counted_against_the_period_not_assumed(): void
    {
        $c = $this->campaign($this->t, 'ج');
        $this->leads($this->t, $c, 12, [], null);
        $this->leads($this->t, $c, 6, [], 30);

        $hint = $this->find($this->hints($this->t), 'untouched_leads');

        $this->assertSame(12, $hint['values']['count']);
        $this->assertSame(18, $hint['values']['total']);
        $this->assertSame(67, $hint['values']['percent']);
    }

    public function test_a_workspace_with_nothing_says_nothing(): void
    {
        $this->assertSame([], $this->hints($this->t));
    }

    public function test_one_workspace_never_hints_from_anothers_leads(): void
    {
        $other = $this->provisionTenant('Other Hints Co');
        $c = $this->campaign($other, 'سرية');
        $this->leads($other, $c, 30, [], null);

        $this->assertSame([], $this->hints($this->t));
        $this->assertNotEmpty($this->hints($other));
    }

    public function test_the_hints_reach_the_recommendations_endpoint_and_change_nothing(): void
    {
        $c = $this->campaign($this->t, 'د');
        $this->leads($this->t, $c, 15, [], null);
        $spendBefore = $this->asTenant($this->t['tenant'], fn () => Campaign::query()->first()->only(['status', 'daily_budget_minor']));

        $res = $this->actingAs($this->t['admin'])->getJson('/api/v1/insights/recommendations')->assertOk();

        $this->assertContains('untouched_leads', array_column($res->json('data.items'), 'key'));
        $this->assertSame($spendBefore, $this->asTenant($this->t['tenant'], fn () => Campaign::query()->first()->only(['status', 'daily_budget_minor'])));
    }
}
