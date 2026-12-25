<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\LostReason;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The sales funnel view: stages and the reasons leads were lost, from one cohort. What a report may hide stays
 * hidden on the server, cost leaves only with the cost section, and another workspace's losses never appear.
 */
class ReportSalesFunnelTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->provisionTenant('Funnel A');
        $this->b = $this->provisionTenant('Funnel B');
    }

    private function lose(array $t, string $reason): void
    {
        $this->asTenant($t['tenant'], function () use ($reason) {
            $why = LostReason::create(['key' => $reason, 'label' => $reason]);
            $lead = Lead::create(['full_name' => 'ع', 'phone_normalized' => '+9665531'.self::uniqueDigits(5), 'status' => 'lost']);
            DB::table('leads')->where('id', $lead->id)->update(['lost_reason_id' => $why->id, 'lost_at' => now()->subDay(), 'created_at' => now()->subDay()]);
        });
    }

    private function open(array $t, array $item): array
    {
        $share = $this->actingAs($t['admin'])->postJson('/api/v1/report-shares', ['name' => 'قمع', 'template' => 'executive', 'layout' => [$item]])->assertCreated()->json('data.share');

        return $this->getJson('/api/v1/shared/reports/'.basename($share['url']))->assertOk()->json('data');
    }

    public function test_stages_and_loss_reasons_come_together_and_reasons_leave_when_not_chosen(): void
    {
        $this->lose($this->a, 'price');

        $all = $this->open($this->a, ['key' => 'sales_funnel', 'on' => true]);
        $this->assertNotEmpty($all['sales_funnel']['stages']);
        $this->assertSame('price', $all['sales_funnel']['losses']['rows'][0]['key']);

        $only = $this->open($this->a, ['key' => 'sales_funnel', 'on' => true, 'options' => ['metrics' => ['rate']]]);
        $this->assertNull($only['sales_funnel']['losses']);
        $this->assertArrayNotHasKey('cost', $only['sales_funnel']['stages'][0]);
    }

    public function test_loss_reason_figures_can_be_narrowed_on_the_server(): void
    {
        $this->lose($this->a, 'price');

        $data = $this->open($this->a, ['key' => 'loss_reasons', 'on' => true, 'options' => ['metrics' => ['count']]]);
        $row = $data['loss_reasons']['rows'][0];
        $this->assertArrayHasKey('count', $row);
        $this->assertArrayNotHasKey('share', $row);
    }

    public function test_company_b_losses_never_appear_in_company_a_funnel(): void
    {
        $this->lose($this->a, 'price');
        $this->lose($this->b, 'secret_reason_b');

        $text = json_encode($this->open($this->a, ['key' => 'sales_funnel', 'on' => true]));
        $this->assertStringNotContainsString('secret_reason_b', $text);
        $this->assertStringContainsString('price', $text);
    }
}
