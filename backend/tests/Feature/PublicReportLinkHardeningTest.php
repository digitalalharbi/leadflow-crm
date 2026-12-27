<?php

namespace Tests\Feature;

use App\Domain\Reports\ReportTemplates;
use App\Models\ReportShare;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The link of a shared report is the whole key to it, so the key and what it opens are tested as an outsider would meet them,
 * with a second workspace next to the first:
 * the token cannot be guessed, a password cannot be ground down, an ended link says nothing, the page carries no person,
 * and search engines and caches are told to keep away.
 */
class PublicReportLinkHardeningTest extends AdSectionsFixture
{
    private function share(array $t, array $extra = [], ?array $on = null): array
    {
        $layout = array_map(fn (string $key) => ['key' => $key, 'on' => in_array($key, $on ?? ReportTemplates::SECTIONS, true)], ReportTemplates::SECTIONS);
        $share = $this->actingAs($t['admin'])->postJson('/api/v1/report-shares', ['name' => 'SECRET-REPORT-NAME', 'template' => 'executive', 'layout' => $layout] + $extra)->assertCreated()->json('data.share');
        $this->app['auth']->forgetGuards();

        return $share + ['token' => basename($share['url'])];
    }

    private function open(string $token, array $headers = [], string $suffix = '')
    {
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        return $this->withHeaders($headers)->getJson('/api/v1/shared/reports/'.$token.$suffix);
    }

    public function test_the_token_is_long_random_and_never_stored_or_listed_in_the_clear(): void
    {
        $a = $this->provisionTenant('Link Token A');
        $b = $this->provisionTenant('Link Token B');
        $tokens = [$this->share($a)['token'], $this->share($a)['token'], $this->share($b)['token']];

        foreach ($tokens as $token) {
            $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{40}$/', $token, '40 letters and digits: about 238 bits');
            $this->assertGreaterThan(15, count(array_unique(str_split($token))), 'not a pattern');
        }
        $this->assertCount(3, array_unique($tokens), 'no two links share a token');

        foreach ($tokens as $token) {
            $this->assertSame(0, DB::table('report_shares')->where('token_hash', $token)->count(), 'the table keeps a hash, not the token');
            $this->assertSame(0, DB::table('report_shares')->where('token_enc', $token)->count());
            $this->assertSame(1, DB::table('report_shares')->where('token_hash', ReportShare::hash($token))->count());
        }

        // The list answers the address to the managers of that workspace only; the other workspace's list has none of A's tokens.
        $this->app['auth']->forgetGuards();
        $listB = $this->actingAs($b['admin'])->getJson('/api/v1/report-shares')->assertOk()->getContent();
        $this->assertStringNotContainsString($tokens[0], $listB);
        $this->assertStringNotContainsString($tokens[1], $listB);
        $this->assertStringNotContainsString('token_hash', $listB);
        $this->assertStringNotContainsString('password_hash', $listB);
    }

    public function test_a_token_of_the_wrong_shape_is_refused_before_anything_is_looked_up_and_a_guess_says_nothing(): void
    {
        $a = $this->provisionTenant('Link Guess A');
        $real = $this->share($a)['token'];

        foreach ([substr($real, 0, 39), $real.'x', str_repeat('a', 41), strtoupper($real).'!', '../'.$real] as $odd) {
            $this->open($odd)->assertNotFound();
        }

        $guess = $this->open(str_repeat('A', 40));
        $guess->assertNotFound();
        $this->assertStringNotContainsString('password', strtolower($guess->getContent()));
        $this->assertStringNotContainsString('expired', strtolower($guess->getContent()));

        // The same refusal for a revoked link and for one that never existed.
        $share = $this->share($a);
        $this->app['auth']->forgetGuards();
        $this->actingAs($a['admin'])->postJson("/api/v1/report-shares/{$share['id']}/revoke")->assertOk();
        $revoked = $this->open($share['token']);
        $this->assertSame($guess->getStatusCode(), $revoked->getStatusCode());
        $this->assertSame($guess->json('message'), $revoked->json('message'));
        $this->assertSame($guess->json('data'), $revoked->json('data'));
    }

    public function test_guessing_tokens_is_throttled_per_address(): void
    {
        RateLimiter::clear('x');
        $statuses = [];

        for ($i = 0; $i < 62; $i++) {
            $statuses[] = $this->open(str_pad((string) $i, 40, 'z'))->getStatusCode();
        }

        $this->assertSame(404, $statuses[0]);
        $this->assertContains(429, $statuses, 'a flood of guesses is cut off');
    }

    public function test_a_password_cannot_be_ground_down_and_a_wrong_one_proves_nothing_to_a_stranger(): void
    {
        $a = $this->provisionTenant('Link Password A');
        $this->seedAdWork($a, 'a');
        $mine = $this->share($a, ['password' => 'correct-horse-9']);
        $other = $this->share($a, ['password' => 'another-one-77']);

        // Without the token there is nothing to try a password against.
        $this->open(str_repeat('B', 40), ['X-Share-Password' => 'correct-horse-9'])->assertNotFound();

        foreach (range(1, 5) as $i) {
            $this->open($mine['token'], ['X-Share-Password' => "wrong-{$i}"])->assertStatus(401);
        }

        // After five wrong tries even the right password waits, and the answer holds back every figure.
        $locked = $this->open($mine['token'], ['X-Share-Password' => 'correct-horse-9']);
        $locked->assertStatus(429);
        $this->assertNull($locked->json('data'));
        $this->assertStringNotContainsString('SECRET-REPORT-NAME', $locked->getContent());

        // The count belongs to the link: another protected link is not affected, and the page with no guess still draws the password screen.
        $this->open($other['token'], ['X-Share-Password' => 'another-one-77'])->assertOk();
        $this->open($mine['token'])->assertStatus(401)->assertJsonPath('data.password_required', true);

        // The screen answers only what the password screen needs: no figure, no section, no person.
        $screen = $this->open($mine['token'])->json('data');
        $this->assertEqualsCanonicalizing(['password_required', 'workspace', 'name'], array_keys($screen));
        $this->assertStringNotContainsString(self::NAME, json_encode($screen, JSON_UNESCAPED_UNICODE));

        // The password is stored as a hash.
        $this->assertSame(0, DB::table('report_shares')->where('password_hash', 'correct-horse-9')->count());
    }

    public function test_an_ended_link_gives_nothing_away_whatever_ended_it(): void
    {
        $a = $this->provisionTenant('Link Ended A');
        $b = $this->provisionTenant('Link Ended B');
        $this->seedAdWork($a, 'a');
        $this->seedAdWork($b, 'b');
        $bShare = $this->share($b);

        $ends = [
            'expired' => fn (array $s) => DB::table('report_shares')->where('uuid', $s['id'])->update(['expires_at' => now()->subMinute()]),
            'paused' => fn (array $s) => $this->actingAs($a['admin'])->postJson("/api/v1/report-shares/{$s['id']}/pause")->assertOk(),
            'revoked' => fn (array $s) => $this->actingAs($a['admin'])->postJson("/api/v1/report-shares/{$s['id']}/revoke")->assertOk(),
            'archived' => fn (array $s) => $this->actingAs($a['admin'])->postJson("/api/v1/report-shares/{$s['id']}/archive")->assertOk(),
        ];

        foreach ($ends as $how => $end) {
            $share = $this->share($a, ['allow_download' => true]);
            $this->open($share['token'])->assertOk();

            $end($share);
            $this->app['auth']->forgetGuards();

            foreach ([$this->open($share['token']), $this->open($share['token'], [], '/export')] as $res) {
                $this->assertContains($res->getStatusCode(), [404, 410], $how);
                $body = $res->getContent();

                foreach (['SECRET-REPORT-NAME', self::NAME, self::EMAIL, 'kpis', 'funnel', 'workspace', 'platforms', 'P1 a', 'حملة a'] as $must_not) {
                    $this->assertStringNotContainsString($must_not, $body, "{$how}: {$must_not}");
                }
            }
        }

        // Another workspace's live link keeps working, and never shows workspace A's names.
        $live = $this->open($bShare['token'])->assertOk()->getContent();
        $this->assertStringNotContainsString('P1 a', $live);
        $this->assertStringNotContainsString('حملة a', $live);
    }

    public function test_a_renewed_link_locks_the_old_address_and_the_new_one_opens_the_same_report(): void
    {
        $a = $this->provisionTenant('Link Renew A');
        $share = $this->share($a);
        $this->open($share['token'])->assertOk();

        $this->app['auth']->forgetGuards();
        $new = $this->actingAs($a['admin'])->postJson("/api/v1/report-shares/{$share['id']}/regenerate")->assertOk()->json('data.share');
        $newToken = basename($new['url']);

        $this->assertNotSame($share['token'], $newToken);
        $old = $this->open($share['token'])->assertNotFound();
        $this->assertStringNotContainsString('SECRET-REPORT-NAME', $old->getContent());
        $this->open($newToken)->assertOk();
        $this->assertSame(0, DB::table('report_shares')->where('token_hash', ReportShare::hash($share['token']))->count(), 'the old hash is gone, not just ignored');
    }

    public function test_the_whole_public_answer_and_its_download_carry_no_person_and_nothing_of_another_workspace(): void
    {
        $a = $this->provisionTenant('Link Person A');
        $b = $this->provisionTenant('Link Person B');
        $this->seedAdWork($a, 'a');
        $this->seedAdWork($b, 'bbb');
        $share = $this->share($a, ['allow_download' => true]);

        $page = $this->open($share['token'])->assertOk();
        $json = $page->json();
        $text = json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $this->assertNotEmpty($json['data']['ads'] ?? [], 'the page really carries its ad figures, so the scan below means something');

        $files = ['page' => $text];
        $this->app['auth']->forgetGuards();
        $csv = $this->get('/api/v1/shared/reports/'.$share['token'].'/export?format=csv')->assertOk();
        $files['csv'] = (string) ($csv->streamedContent() ?: $csv->getContent());

        foreach ($files as $name => $body) {
            foreach ([self::NAME, self::EMAIL, 'secret-person', '+9665520', '9665520'] as $needle) {
                $this->assertStringNotContainsString($needle, $body, "{$name}: {$needle}");
            }

            // Whatever the seed, nothing shaped like an address or a number: scanned over the whole text, key and value alike.
            $this->assertSame(0, preg_match('/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/', $body), "{$name}: an e-mail address");
            $this->assertSame(0, preg_match('/(?:\+?966|\b0)5\d{8}\b/', $body), "{$name}: a Saudi mobile number");
            $this->assertSame(0, preg_match('/"(phone|phone_normalized|email|full_name|whatsapp|mobile)"\s*:/', $body), "{$name}: a personal field");

            // Nothing of the other workspace.
            $this->assertStringNotContainsString('bbb', $body, "{$name}: workspace B");
        }
    }

    public function test_every_answer_of_a_shared_link_says_keep_out_and_do_not_store(): void
    {
        $a = $this->provisionTenant('Link Headers A');
        $this->seedAdWork($a, 'a');
        $open = $this->share($a, ['allow_download' => true]);
        $protected = $this->share($a, ['password' => 'p-4-s-s-w-0-r-d']);
        $ended = $this->share($a);
        DB::table('report_shares')->where('uuid', $ended['id'])->update(['expires_at' => now()->subMinute()]);

        $answers = [
            'ok' => $this->open($open['token']),
            'export' => $this->open($open['token'], [], '/export?format=csv'),
            'password screen' => $this->open($protected['token']),
            'expired' => $this->open($ended['token']),
            'unknown' => $this->open(str_repeat('Q', 40)),
        ];

        foreach ($answers as $which => $res) {
            $this->assertSame('noindex, nofollow', $res->headers->get('X-Robots-Tag'), $which);
            $this->assertStringContainsString('no-store', (string) $res->headers->get('Cache-Control'), $which);
            $this->assertSame('no-referrer', $res->headers->get('Referrer-Policy'), $which);
        }
    }

    public function test_the_front_door_and_the_preview_page_keep_the_report_address_out_of_search(): void
    {
        $spa = file_get_contents(base_path('../docker/nginx/spa.conf'));
        $this->assertSame(1, preg_match('#location ~ "\^/\(\?:r\|reports/share\)/[^"]+"\s*\{[^}]*X-Robots-Tag "noindex, nofollow" always;#s', $spa), 'nginx marks /r/<token> noindex');

        $a = $this->provisionTenant('Link Preview A');
        $share = $this->share($a);
        $res = $this->get('/share-preview/'.$share['token'])->assertOk();
        $this->assertSame('noindex, nofollow', $res->headers->get('X-Robots-Tag'));
        $this->assertStringContainsString('<meta name="robots" content="noindex, nofollow">', $res->getContent());
        $this->assertStringNotContainsString(self::NAME, $res->getContent());
    }
}
