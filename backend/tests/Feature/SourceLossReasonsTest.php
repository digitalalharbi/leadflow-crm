<?php

namespace Tests\Feature;

use App\Domain\Analytics\SourceAttribution;
use App\Models\Lead;
use App\Models\LostReason;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Why the leads of each source were lost, from the reason the rep chose, in the same query that counts the source.
 * Isolation: another workspace's lost lead and its reason never reach the first workspace's rows.
 */
class SourceLossReasonsTest extends TestCase
{
    use RefreshDatabase;

    private function lead(array $tenant, array $attributes): Lead
    {
        return $this->asTenant($tenant['tenant'], fn () => Lead::create(array_merge([
            'full_name' => 'عميل',
            'phone_normalized' => '+9665004'.self::uniqueDigits(5),
            'status' => 'new',
        ], $attributes)));
    }

    public function test_each_source_names_why_its_leads_were_lost_and_another_workspace_is_not_in_it(): void
    {
        $t = $this->provisionTenant('Loss Co');
        $price = $this->asTenant($t['tenant'], fn () => LostReason::create(['key' => 'price', 'label' => 'السعر']));
        $far = $this->asTenant($t['tenant'], fn () => LostReason::create(['key' => 'far', 'label' => 'بعيد']));

        $this->lead($t, ['platform' => 'snapchat', 'status' => 'lost', 'lost_at' => now(), 'lost_reason_id' => $price->id]);
        $this->lead($t, ['platform' => 'snapchat', 'status' => 'lost', 'lost_at' => now(), 'lost_reason_id' => $price->id]);
        $this->lead($t, ['platform' => 'snapchat', 'status' => 'lost', 'lost_at' => now(), 'lost_reason_id' => $far->id]);
        $this->lead($t, ['platform' => 'tiktok', 'status' => 'lost', 'lost_at' => now()]);
        $this->lead($t, ['platform' => 'tiktok', 'status' => 'new']);

        $other = $this->provisionTenant('Else Co');
        $theirs = $this->asTenant($other['tenant'], fn () => LostReason::create(['key' => 'secret', 'label' => 'سر']));
        $this->lead($other, ['platform' => 'snapchat', 'status' => 'lost', 'lost_at' => now(), 'lost_reason_id' => $theirs->id]);

        $rows = collect($this->asTenant($t['tenant'], fn () => SourceAttribution::between($t['admin'], CarbonImmutable::now()->subDay(), CarbonImmutable::now()->addDay()))['rows'])->keyBy('source');

        $this->assertSame(3, $rows['snapchat']['lost']);
        $this->assertSame([['price', 2], ['far', 1]], collect($rows['snapchat']['lost_reasons'])->map(fn ($r) => [$r['key'], $r['count']])->all());
        $this->assertSame(1, $rows['tiktok']['lost']);
        $this->assertSame('unspecified', $rows['tiktok']['lost_reasons'][0]['key']);
        $this->assertNotContains('secret', collect($rows)->flatMap(fn ($r) => collect($r['lost_reasons'])->pluck('key'))->all());
    }

    public function test_snap_and_snapchat_lost_reasons_are_one_source_with_one_count(): void
    {
        $t = $this->provisionTenant('Snap Loss Co');
        $price = $this->asTenant($t['tenant'], fn () => LostReason::create(['key' => 'price', 'label' => 'السعر']));

        $this->lead($t, ['platform' => 'snap', 'status' => 'lost', 'lost_at' => now(), 'lost_reason_id' => $price->id]);
        $this->lead($t, ['platform' => 'snapchat', 'status' => 'lost', 'lost_at' => now(), 'lost_reason_id' => $price->id]);
        $this->lead($t, ['platform' => 'snapchat', 'status' => 'new']);

        $rows = $this->asTenant($t['tenant'], fn () => SourceAttribution::between($t['admin'], CarbonImmutable::now()->subDay(), CarbonImmutable::now()->addDay()))['rows'];

        $this->assertCount(1, $rows);
        $this->assertSame(3, $rows[0]['leads']);
        $this->assertSame('snapchat', $rows[0]['family']);
        $this->assertEqualsCanonicalizing(['snap', 'snapchat'], $rows[0]['values']);
        $this->assertSame(2, $rows[0]['lost']);
        $this->assertSame([['price', 2]], collect($rows[0]['lost_reasons'])->map(fn ($r) => [$r['key'], $r['count']])->all());
    }
}
