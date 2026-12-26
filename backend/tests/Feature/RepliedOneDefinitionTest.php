<?php

namespace Tests\Feature;

use App\Domain\Analytics\LeadFunnel;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * "Replied" is one rule: a reply on record, or a stage a reply leads to. The full funnel and a grouped row count it the
 * same way. Isolation: another workspace's leads appear in neither figure.
 */
class RepliedOneDefinitionTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_funnel_and_a_platform_row_count_replied_the_same_way(): void
    {
        $a = $this->provisionTenant('Replied A');
        $b = $this->provisionTenant('Replied B');

        $make = function (array $t, string $status, bool $answered) {
            $this->asTenant($t['tenant'], function () use ($status, $answered) {
                $lead = Lead::create(['full_name' => 'ع', 'phone_normalized' => '+9665021'.self::uniqueDigits(5), 'status' => $status, 'platform' => 'meta']);
                DB::table('leads')->where('id', $lead->id)->update(['first_response_at' => $answered ? now() : null]);
            });
        };
        // A reply on record; moved on by hand (an email answer never stamps the clock); untouched.
        $make($a, 'new', true);
        $make($a, 'qualified', false);
        $make($a, 'new', false);
        $make($b, 'won', true);

        $funnel = $this->actingAs($a['admin'])->getJson('/api/v1/reports/boards?sections[]=funnel&days=30')->assertOk()->json('data.funnel');

        $grouped = $this->asTenant($a['tenant'], fn () => (int) Lead::query()->reorder()->selectRaw(LeadFunnel::aggregateSelect(['replied']))->value('replied'));
        $full = $this->asTenant($a['tenant'], fn () => LeadFunnel::full(Lead::query())['replied']);

        $this->assertSame(2, collect($funnel)->firstWhere('key', 'replied')['count']);
        $this->assertSame(2, $grouped, 'a grouped row counts replied as the funnel does');
        $this->assertSame($full, $grouped);
    }
}
