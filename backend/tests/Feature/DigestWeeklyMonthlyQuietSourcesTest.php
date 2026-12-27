<?php

namespace Tests\Feature;

use App\Domain\Digest\DigestComposer;
use App\Models\Integration;
use App\Models\Lead;
use App\Models\LeadSourceEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** The weekly and monthly executive summaries carry the same quiet-source figure and list as the daily one, per workspace. */
class DigestWeeklyMonthlyQuietSourcesTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function quietSource(array $t, string $name): void
    {
        $this->asTenant($t['tenant'], function () use ($name) {
            Integration::create(['provider' => 'generic_webhook', 'name' => $name, 'status' => Integration::CONNECTED, 'is_active' => true]);
            $lead = Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+9665512'.self::uniqueDigits(5), 'status' => 'new']);
            LeadSourceEvent::create(['lead_id' => $lead->id, 'provider' => 'generic_webhook', 'platform' => 'website', 'source' => 'form', 'provider_lead_id' => 'p'.self::uniqueDigits(6), 'received_at' => now()->subDays(9)]);
        });
    }

    public function test_weekly_and_monthly_count_link_and_list_quiet_sources_for_their_own_workspace(): void
    {
        Carbon::setTestNow('2026-12-10 05:00:00');
        $a = $this->provisionTenant('WM A');
        $b = $this->provisionTenant('WM B');
        $this->quietSource($a, 'نموذج ألفا');

        foreach (['weekly_executive', 'monthly_executive'] as $kind) {
            $forA = $this->asTenant($a['tenant'], fn () => app(DigestComposer::class)->compose($kind, $a['admin']));
            $stat = collect($forA['stats'])->firstWhere('label', 'مصادر لا تصل منها عملاء');
            $list = collect($forA['lists'])->firstWhere('title', 'مصادر تحتاج انتباهًا');
            $this->assertSame('/integrations', $stat['link'], $kind);
            $this->assertSame($stat['value'], count($list['items']), "{$kind}: the number is the list it opens");
            $this->assertContains('نموذج ألفا', $list['items']);

            $forB = $this->asTenant($b['tenant'], fn () => app(DigestComposer::class)->compose($kind, $b['admin']));
            $this->assertSame(0, collect($forB['stats'])->firstWhere('label', 'مصادر لا تصل منها عملاء')['value'], $kind);
            $this->assertStringNotContainsString('نموذج ألفا', json_encode($forB, JSON_UNESCAPED_UNICODE));
        }
    }
}
