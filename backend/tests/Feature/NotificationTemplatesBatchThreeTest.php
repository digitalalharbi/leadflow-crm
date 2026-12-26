<?php

namespace Tests\Feature;

use App\Domain\Notifications\AlertKinds;
use App\Domain\Notifications\NotificationTemplates;
use Tests\TestCase;

/** Batch three: the interest deadlines, the missed visit, the unplaced WhatsApp reply and the unreachable customer. */
class NotificationTemplatesBatchThreeTest extends TestCase
{
    public function test_the_arabic_wording_is_unchanged(): void
    {
        $this->assertSame('عميل مهتم ينتظر ردًّا', NotificationTemplates::render('interest_sla_breached', 'ar', ['label' => 'مهتم', 'lead_name' => 'سارة', 'target_minutes' => 30])['title']);
        $this->assertSame('سارة — تبقّى 5 دقيقة.', NotificationTemplates::render('interest_sla_due_soon', 'ar', ['label' => 'مهتم', 'lead_name' => 'سارة', 'minutes_left' => 5])['body']);
        $this->assertSame('سارة: فشل واتساب والبريد — اتصل به مباشرة.', NotificationTemplates::render('delivery_failed', 'ar', ['lead_name' => 'سارة'])['body']);
        $this->assertSame('ردّ واتساب يحتاج إسناد', NotificationTemplates::render('customer_reply_unassigned', 'ar', [])['title']);
    }

    public function test_each_has_an_english_twin_and_a_category(): void
    {
        $vars = ['label' => 'interested', 'lead_name' => 'Sara', 'target_minutes' => 30, 'minutes_left' => 5, 'owner_name' => 'Omar'];

        foreach (['interest_sla_due_soon', 'interest_sla_breached', 'interest_sla_escalated', 'visit_no_show', 'customer_reply_unassigned', 'delivery_failed'] as $key) {
            $en = NotificationTemplates::render($key, 'en', $vars);
            $this->assertNotNull($en, $key);
            $this->assertDoesNotMatchRegularExpression('/[\x{0600}-\x{06FF}]/u', $en['title'].$en['body'], "{$key} english copy has Arabic");
            $this->assertNotNull(AlertKinds::categoryOf($en['kind']), "{$key} has no category");
        }
    }
}
