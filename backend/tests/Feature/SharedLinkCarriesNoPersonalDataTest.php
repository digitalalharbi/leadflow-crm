<?php

namespace Tests\Feature;

use App\Domain\Reports\ReportTemplates;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The public link's response never carries a customer's name, phone or email, wherever it could hide: the lead's own fields,
 * its free text, or a campaign name somebody typed a phone number or an email into (a name typed as plain words cannot be told from a word, so only phones and emails are scrubbed from text). Another workspace's data is in none of it.
 */
class SharedLinkCarriesNoPersonalDataTest extends TestCase
{
    use RefreshDatabase;

    private const NAME = 'عبدالرحمن-الفريد';

    private const PHONE = '0551234567';

    private const EMAIL = 'secret.person@example.org';

    public function test_no_name_phone_or_email_reaches_a_public_reader_and_the_other_workspace_is_absent(): void
    {
        $a = $this->provisionTenant('Pii A');
        $b = $this->provisionTenant('Pii B');

        foreach ([[$a, 'وردة'], [$b, 'بلسم']] as [$t, $tag]) {
            $this->asTenant($t['tenant'], function () use ($tag) {
                foreach (range(1, 6) as $i) {
                    $lead = Lead::create([
                        'full_name' => self::NAME.$tag, 'phone_normalized' => '+96655123'.$i.'000', 'email' => $tag.self::EMAIL, 'status' => 'new', 'platform' => 'meta',
                        'campaign_name' => 'حملة '.self::PHONE.' '.self::EMAIL, 'qualification_note' => 'كلّمني على '.self::PHONE.' '.self::NAME,
                    ]);
                    DB::table('leads')->where('id', $lead->id)->update(['created_at' => now()->subDay()]);
                }
            });
        }

        $layout = collect(ReportTemplates::SECTIONS)->map(fn ($k) => ['key' => $k, 'on' => true])->all();
        $share = $this->actingAs($a['admin'])->postJson('/api/v1/report-shares', ['name' => 'عام', 'template' => 'executive', 'layout' => $layout, 'days' => 7, 'compare' => true])->assertCreated()->json('data.share');
        $body = $this->getJson('/api/v1/shared/reports/'.basename($share['url']))->assertOk()->getContent();
        $text = $body.json_encode(json_decode($body), JSON_UNESCAPED_UNICODE);

        foreach ([self::NAME, self::PHONE, '551234567', self::EMAIL, 'secret.person'] as $needle) {
            $this->assertStringNotContainsString($needle, $text, "'{$needle}' reached a public reader");
        }
    }
}
