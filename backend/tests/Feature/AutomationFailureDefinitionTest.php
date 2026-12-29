<?php

namespace Tests\Feature;

use App\Models\AutomationActionLog;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * What "automation failure" means, written once and held by a test: a step whose result is `failed` inside the period.
 * The summary's failed card, its reasons added together and the history list opened from either are the same number.
 */
class AutomationFailureDefinitionTest extends TestCase
{
    use RefreshDatabase;

    private function step(array $t, string $result, string $description, int $daysAgo = 0): void
    {
        $this->asTenant($t['tenant'], function () use ($result, $description, $daysAgo) {
            $lead = Lead::create(['full_name' => 'ع', 'phone_normalized' => '+9665'.self::uniqueDigits(8), 'status' => 'new']);
            $at = now()->subDays($daysAgo);
            $log = AutomationActionLog::create(['lead_id' => $lead->id, 'action_type' => 'send_message', 'mode' => 'auto', 'result' => $result, 'description' => $description, 'happened_at' => $at]);
            $log->forceFill(['created_at' => $at])->saveQuietly();
        });
    }

    public function test_the_failed_number_the_sum_of_its_reasons_and_each_reasons_list_are_equal(): void
    {
        $a = $this->provisionTenant('Fail A');
        $b = $this->provisionTenant('Fail B');

        foreach ([['x not on whatsapp', 3], ['smtp auth failed', 2], ['rate limit hit', 1], ['something unexpected', 1]] as [$text, $n]) {
            for ($i = 0; $i < $n; $i++) {
                $this->step($a, 'failed', $text);
            }
        }
        $this->step($a, 'completed', 'ok');
        $this->step($a, 'needs_human', 'ask');
        $this->step($a, 'failed', 'x not on whatsapp', 20); // out of the period
        $this->step($b, 'failed', 'x not on whatsapp');       // another workspace

        Cache::flush();
        $summary = $this->actingAs($a['admin'])->getJson('/api/v1/automation/summary?days=7')->assertOk();
        $card = $summary->json('data.cards.failed.value');
        $reasons = collect($summary->json('data.failures.by_reason'));

        $this->assertSame(7, $card);
        $this->assertSame($card, $summary->json('data.failures.total'));
        $this->assertSame($card, $reasons->sum('count'));
        $this->assertSame($card, $this->actingAs($a['admin'])->getJson('/api/v1/automation/history?result=failed&window=7')->json('data.meta.total'), 'the card equals the list it opens');

        foreach ($reasons as $r) {
            $this->assertSame($r['count'], $this->actingAs($a['admin'])->getJson('/api/v1/automation/history?reason='.$r['group'].'&window=7')->json('data.meta.total'), $r['group']);
        }

        $kinds = collect($summary->json('data.failures'))->only(['setup', 'consent', 'delivery'])->sum();
        $this->assertSame($card, $kinds, 'setup + consent + delivery cover every failure');
    }

    public function test_another_workspace_sees_only_its_own_failures_in_the_number_and_the_list(): void
    {
        $a = $this->provisionTenant('Fail A');
        $b = $this->provisionTenant('Fail B');
        $this->step($a, 'failed', 'x not on whatsapp');
        $this->step($b, 'failed', 'x not on whatsapp');
        $this->step($b, 'failed', 'smtp auth failed');

        Cache::flush();
        $this->assertSame(1, $this->actingAs($a['admin'])->getJson('/api/v1/automation/summary?days=7')->json('data.cards.failed.value'));
        $this->assertSame(1, $this->actingAs($a['admin'])->getJson('/api/v1/automation/history?result=failed&window=7')->json('data.meta.total'));
        Cache::flush();
        $this->assertSame(2, $this->actingAs($b['admin'])->getJson('/api/v1/automation/summary?days=7')->json('data.cards.failed.value'));
    }
}
