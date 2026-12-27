<?php

namespace Tests\Feature;

use App\Domain\Digest\DigestComposer;
use App\Enums\Role;
use App\Models\Lead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Every summary figure that links to a named list equals that list's length for the person who reads it, and no summary
 * (daily, weekly, monthly) carries a phone number or an email address, for anybody, in either workspace.
 */
class DigestLinksAndPrivacyTest extends TestCase
{
    use RefreshDatabase;

    private const KINDS = ['daily_sales', 'weekly_marketing', 'weekly_executive', 'monthly_executive'];

    private function leads(array $t, string $tag, int $hot, int $interested, int $untouched): array
    {
        $phones = [];
        $this->asTenant($t['tenant'], function () use ($t, $tag, $hot, $interested, $untouched, &$phones) {
            foreach (['hot' => $hot, 'interested' => $interested, 'new' => $untouched] as $kind => $n) {
                for ($i = 0; $i < $n; $i++) {
                    $phone = '+9665512'.self::uniqueDigits(5);
                    $phones[] = $phone;
                    $lead = Lead::create(['full_name' => "{$tag} {$kind} {$i}", 'phone_normalized' => $phone, 'email' => strtolower($tag).$kind.$i.'@customer.test', 'status' => $kind === 'new' ? 'new' : 'contacted', 'assigned_to' => $t['admin']->id]);
                    DB::table('leads')->where('id', $lead->id)->update($kind === 'new'
                        ? ['created_at' => now()->subHours(6)]
                        : ['interest_level' => $kind === 'hot' ? 'hot' : 'interested', 'interest_level_changed_at' => now()->subMinutes(5), 'temperature' => $kind === 'hot' ? 'hot' : 'warm', 'first_contact_at' => now()->subHours(2)]);
                }
            }
        });

        return $phones;
    }

    public function test_every_linked_figure_equals_its_list_for_each_reader_and_no_contact_detail_is_in_any_summary(): void
    {
        $a = $this->provisionTenant('Digest Link A');
        $b = $this->provisionTenant('Digest Link B');
        $rep = $this->makeUser($a['tenant'], Role::Sales);
        $phonesA = $this->leads($a, 'ALPHA', 2, 3, 2);
        $phonesB = $this->leads($b, 'BETA', 1, 1, 4);

        foreach ([[$a, $a['admin']], [$a, $rep], [$b, $b['admin']]] as [$t, $reader]) {
            /** @var User $reader */
            foreach (self::KINDS as $kind) {
                $digest = $this->asTenant($t['tenant'], fn () => app(DigestComposer::class)->compose($kind, $reader));
                $json = json_encode($digest, JSON_UNESCAPED_UNICODE);

                foreach (array_merge($phonesA, $phonesB) as $phone) {
                    $this->assertStringNotContainsString($phone, $json, "{$kind} prints a phone number");
                    $this->assertStringNotContainsString(ltrim($phone, '+'), $json);
                }
                $this->assertDoesNotMatchRegularExpression('/[\w.+-]+@customer\.test/', $json, "{$kind} prints a customer email");
                $this->assertStringNotContainsString($t === $a ? 'BETA' : 'ALPHA', $json, "{$kind} shows the other workspace");

                $this->actingAs($reader);

                foreach ($digest['stats'] as $stat) {
                    $link = $stat['link'] ?? '';

                    if (! is_int($stat['value'] ?? null) || ! str_starts_with($link, '/leads?')) {
                        continue;
                    }

                    $total = (int) $this->getJson('/api/v1'.$link.'&per_page=100')->assertOk()->json('meta.total');
                    $this->assertSame($stat['value'], $total, "{$kind} / {$stat['label']} is not the list {$link} opens");
                }
            }
        }
    }
}
