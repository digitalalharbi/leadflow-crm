<?php

namespace Tests\Feature;

use App\Domain\Notifications\AlertKinds;
use App\Domain\Notifications\NotificationTemplates;
use Tests\TestCase;

/** The alerts that moved from wording in code to templates: same Arabic, an English twin, a category each. */
class NotificationTemplatesBatchOneTest extends TestCase
{
    public function test_the_arabic_wording_is_unchanged_and_each_has_an_english_twin(): void
    {
        $hot = NotificationTemplates::render('hot_lead', 'ar', ['lead_name' => 'سارة', 'about' => ' — مشروع النخيل · عبر ميتا']);
        $this->assertSame('عميل باهتمام مرتفع', $hot['title']);
        $this->assertSame('سارة صار اهتمامه مرتفعًا — مشروع النخيل · عبر ميتا — اتصل به الآن.', $hot['body']);
        $this->assertSame('critical', $hot['severity']);

        $en = NotificationTemplates::render('hot_lead', 'en', ['lead_name' => 'Sara', 'about' => ' — Project Palm · via Meta']);
        $this->assertStringContainsString('Sara is now highly interested', $en['body']);
        $this->assertStringNotContainsString('مشروع', $en['body']);

        $this->assertSame('ردّ عميل بالبريد', NotificationTemplates::render('customer_reply_email', 'ar', ['lead_name' => 'س'])['title']);
        $this->assertSame('رسالة بانتظار اعتمادك', NotificationTemplates::render('message_approval_needed', 'ar', ['lead_name' => 'س', 'by' => 'المساعد'])['title']);
    }

    public function test_a_lead_without_project_or_source_still_alerts_and_a_nameless_one_does_not(): void
    {
        $this->assertNotNull(NotificationTemplates::render('new_lead_unowned', 'ar', ['lead_name' => 'س', 'about' => '']));
        $this->assertNull(NotificationTemplates::render('new_lead_unowned', 'ar', ['lead_name' => '', 'about' => '']));
    }

    public function test_the_late_lead_stages_and_follow_ups_render_in_both_languages_with_a_category(): void
    {
        foreach (['sla_exhausted', 'sla_escalate', 'sla_unassigned', 'sla_deadline', 'sla_remind', 'follow_up_due', 'follow_up_overdue'] as $key) {
            foreach (['ar', 'en'] as $locale) {
                $copy = NotificationTemplates::render($key, $locale, ['lead_name' => 'X', 'attempts' => 3, 'minutes' => 40, 'owner' => '.']);
                $this->assertNotNull($copy, "{$key} {$locale}");
                $this->assertStringNotContainsString('{{', $copy['body']);
                $this->assertNotNull(AlertKinds::categoryOf($copy['kind']), "{$key} has no category");
            }
        }
    }
}
