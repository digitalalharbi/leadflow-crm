<?php

namespace Tests\Feature;

use App\Domain\Notifications\AlertKinds;
use App\Domain\Notifications\NotificationTemplates;
use Tests\TestCase;

/** Batch two of the alerts that moved from wording in code to templates: same Arabic, an English twin, a category each. */
class NotificationTemplatesBatchTwoTest extends TestCase
{
    public function test_the_arabic_wording_is_unchanged(): void
    {
        $this->assertSame('عميل يطلب موعدًا', NotificationTemplates::render('appointment_requested', 'ar', ['lead_name' => 'سارة', 'about' => ''])['title']);
        $this->assertSame('سارة طلب موعد زيارة — احجزه الآن.', NotificationTemplates::render('appointment_requested', 'ar', ['lead_name' => 'سارة', 'about' => ''])['body']);
        $this->assertSame('«قاعدة» نفّذت 50 إجراءً اليوم وتوقفت حتى الغد.', NotificationTemplates::render('rule_daily_cap', 'ar', ['rule_name' => 'قاعدة', 'cap' => 50])['body']);
        $this->assertSame('الوكيل «ملخص»: فشل', NotificationTemplates::render('agent_failed', 'ar', ['agent_name' => 'ملخص', 'why' => 'فشل'])['body']);
        $this->assertSame('عطل في التتبع — ميتا', NotificationTemplates::render('tracking_failure', 'ar', ['label' => 'ميتا', 'why' => 'x'])['title']);
    }

    public function test_each_has_an_english_twin_and_a_category(): void
    {
        $vars = ['lead_name' => 'Sara', 'about' => '', 'suggestion' => '', 'from' => '500,000', 'rule_prefix' => '', 'why' => 'x', 'agent_name' => 'A', 'rule_name' => 'R', 'cap' => 5, 'label' => 'Meta'];

        foreach (['interested_lead', 'appointment_requested', 'reservation_intent', 'high_value_lead', 'automation_failed', 'agent_failed', 'rule_daily_cap', 'tracking_failure'] as $key) {
            $en = NotificationTemplates::render($key, 'en', $vars);
            $this->assertNotNull($en, $key);
            $this->assertDoesNotMatchRegularExpression('/[\x{0600}-\x{06FF}]/u', $en['title'].$en['body'], "{$key} english copy has Arabic");
            $this->assertNotNull(AlertKinds::categoryOf($en['kind']), "{$key} has no category");
        }
    }
}
