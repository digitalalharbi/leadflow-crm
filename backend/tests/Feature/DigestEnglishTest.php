<?php

namespace Tests\Feature;

use App\Domain\Digest\DigestTranslation;
use App\Domain\Mail\DigestEmail;
use Tests\TestCase;

/** A reader whose language is English gets the same summary, figures and links, in English. */
class DigestEnglishTest extends TestCase
{
    public function test_every_fixed_label_the_composer_writes_has_an_english_twin(): void
    {
        $source = (string) file_get_contents(app_path('Domain/Digest/DigestComposer.php'));
        preg_match_all("/(?:stat|campaigns|rateStat)\\('([^']*[\\x{0600}-\\x{06FF}][^']*)'|'title' => '([^']*[\\x{0600}-\\x{06FF}][^']*)'/u", $source, $found);
        $labels = array_filter(array_merge($found[1], $found[2]));

        $this->assertGreaterThan(40, count($labels));

        foreach ($labels as $label) {
            $this->assertArrayHasKey($label, DigestTranslation::EN, "no English for: {$label}");
        }
    }

    public function test_the_english_email_keeps_figures_and_links_and_drops_the_arabic_words(): void
    {
        $digest = [
            'kind' => 'daily_sales', 'title' => 'ملخص المبيعات اليومي', 'period' => '2026-12-09', 'href' => '/dashboard',
            'stats' => [['label' => 'إيراد أمس', 'value' => '1,200 ر.س.', 'change' => null, 'tone' => null, 'cost' => false, 'link' => '/reports'], ['label' => 'مصادر لا تصل منها عملاء', 'value' => 2, 'change' => null, 'tone' => 'bad', 'cost' => false, 'link' => '/integrations']],
            'lists' => [['title' => 'ابدأ بهؤلاء', 'items' => ['سارة — مهتم'], 'links' => ['/leads/abc']]],
        ];

        $en = DigestEmail::compose($digest, [], 'Co', 'en');
        $this->assertSame('Daily sales summary', $en['subject']);
        $this->assertStringContainsString('1,200 SAR', $en['html']);
        $this->assertStringContainsString('/integrations', $en['html']);
        $this->assertStringContainsString('/leads/abc', $en['html']);
        $this->assertStringContainsString('Sources not delivering', $en['html']);
        $this->assertStringContainsString('Open Mohtam', $en['html']);

        $ar = DigestEmail::compose($digest, [], 'Co', 'ar');
        $this->assertSame('ملخص المبيعات اليومي', $ar['subject']);
        $this->assertStringContainsString('افتح مهتم', $ar['html']);
    }
}
