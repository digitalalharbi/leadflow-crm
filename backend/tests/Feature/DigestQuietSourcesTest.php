<?php

namespace Tests\Feature;

use App\Domain\Digest\DigestComposer;
use App\Models\Integration;
use App\Models\Lead;
use App\Models\LeadSourceEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** The daily summary tells whoever may open integrations which sources went quiet, and only this workspace's. */
class DigestQuietSourcesTest extends TestCase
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

    private function digest(array $t): array
    {
        return $this->asTenant($t['tenant'], fn () => app(DigestComposer::class)->compose('daily_sales', $t['admin']));
    }

    public function test_a_quiet_source_is_counted_linked_and_listed_for_its_own_workspace_only(): void
    {
        Carbon::setTestNow('2026-12-10 05:00:00');
        $a = $this->provisionTenant('Quiet A');
        $b = $this->provisionTenant('Quiet B');
        $this->quietSource($a, 'نموذج ألفا');

        $stat = collect($this->digest($a)['stats'])->firstWhere('label', 'مصادر لا تصل منها عملاء');
        $this->assertGreaterThanOrEqual(1, $stat['value']);
        $this->assertSame('/integrations', $stat['link']);
        $this->assertContains('نموذج ألفا', collect($this->digest($a)['lists'])->firstWhere('title', 'مصادر تحتاج انتباهًا')['items']);

        $forB = $this->digest($b);
        $this->assertSame(0, collect($forB['stats'])->firstWhere('label', 'مصادر لا تصل منها عملاء')['value']);
        $this->assertStringNotContainsString('نموذج ألفا', json_encode($forB, JSON_UNESCAPED_UNICODE));
    }
}
