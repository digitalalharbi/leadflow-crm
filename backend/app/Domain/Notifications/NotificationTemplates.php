<?php

namespace App\Domain\Notifications;

use Illuminate\Support\Facades\Log;

/**
 * The words of the product's own alerts, in one place and in both languages, instead of in the job that sends them. A
 * template says which variables it cannot do without: missing one, nothing is sent, because a broken message is worse
 * than a late one, and the gap is logged. Customer-facing messages are not here: a company writes those itself.
 */
class NotificationTemplates
{
    /** Variables a template declares but may be empty: the project and source of a lead, the owner of a late one. */
    public const OPTIONAL = ['about', 'owner', 'suggestion', 'rule_prefix'];

    /** key => [kind, severity, [variables it needs], cta, ar [title, body, cta], en [title, body, cta]] */
    public const TEMPLATES = [
        'hot_lead' => ['kind' => 'hot_lead', 'severity' => 'critical', 'needs' => ['lead_name', 'about'],
            'ar' => ['عميل باهتمام مرتفع', '{{lead_name}} صار اهتمامه مرتفعًا{{about}} — اتصل به الآن.', 'فتح العميل'],
            'en' => ['High-interest lead', '{{lead_name}} is now highly interested{{about}} — call now.', 'Open the lead']],
        'new_lead_unowned' => ['kind' => 'new_lead', 'severity' => 'warning', 'needs' => ['lead_name', 'about'],
            'ar' => ['عميل جديد بلا مسؤول', '{{lead_name}}{{about}} — أسنده إلى مندوب.', 'فتح العميل'],
            'en' => ['New lead with no owner', '{{lead_name}}{{about}} — assign it to a rep.', 'Open the lead']],
        'customer_reply_whatsapp' => ['kind' => 'customer_reply', 'severity' => 'warning', 'needs' => ['lead_name', 'about'],
            'ar' => ['ردّ عميل على واتساب', '{{lead_name}} ردّ عليك{{about}} — جاوبه الآن.', 'فتح المحادثة'],
            'en' => ['A customer replied on WhatsApp', '{{lead_name}} replied to you{{about}} — answer now.', 'Open the conversation']],
        'customer_reply_email' => ['kind' => 'customer_reply', 'severity' => 'warning', 'needs' => ['lead_name', 'about'],
            'ar' => ['ردّ عميل بالبريد', '{{lead_name}} ردّ عليك{{about}} — جاوبه الآن.', 'فتح المحادثة'],
            'en' => ['A customer replied by email', '{{lead_name}} replied to you{{about}} — answer now.', 'Open the conversation']],
        'message_approval_needed' => ['kind' => 'message_approval_needed', 'severity' => 'warning', 'needs' => ['lead_name', 'by', 'about'],
            'ar' => ['رسالة بانتظار اعتمادك', '{{by}} اقترح رسالة إلى {{lead_name}}{{about}} — ولن تُرسل قبل موافقتك.', 'فتح القرارات'],
            'en' => ['A message waits for your approval', '{{by}} proposed a message to {{lead_name}}{{about}} — it will not be sent without your approval.', 'Open decisions']],
        'follow_up_due' => ['kind' => 'follow_up_due', 'severity' => 'info', 'needs' => ['lead_name'],
            'ar' => ['متابعة مستحقة اليوم', 'متابعة {{lead_name}}', 'فتح المتابعات'],
            'en' => ['A follow-up is due today', 'Follow-up with {{lead_name}}', 'Open follow-ups']],
        'follow_up_overdue' => ['kind' => 'follow_up_overdue', 'severity' => 'warning', 'needs' => ['lead_name'],
            'ar' => ['متابعة متأخرة', 'متابعة {{lead_name}}', 'فتح المتابعات'],
            'en' => ['A follow-up is overdue', 'Follow-up with {{lead_name}}', 'Open follow-ups']],
        'sla_exhausted' => ['kind' => 'sla', 'severity' => 'critical', 'needs' => ['lead_name', 'attempts'],
            'ar' => ['تعذّر الوصول لعميل', '{{lead_name}}: {{attempts}} محاولات اتصال بلا رد.', 'فتح العميل'],
            'en' => ['A customer could not be reached', '{{lead_name}}: {{attempts}} call attempts with no answer.', 'Open the lead']],
        'sla_escalate' => ['kind' => 'sla', 'severity' => 'critical', 'needs' => ['lead_name', 'minutes'],
            'ar' => ['تصعيد: عميل بلا تواصل', '{{lead_name}} مضى عليه {{minutes}} دقيقة دون تواصل من المندوب.', 'فتح العميل'],
            'en' => ['Escalation: a customer with no contact', '{{lead_name}} has waited {{minutes}} minutes with no contact from the rep.', 'Open the lead']],
        'sla_unassigned' => ['kind' => 'sla', 'severity' => 'critical', 'needs' => ['lead_name', 'minutes'],
            'ar' => ['عميل بلا مسؤول تجاوز المهلة', '{{lead_name}} ما انسند لأحد منذ {{minutes}} دقيقة — وزّعه أو خذه بنفسك.', 'فتح العميل'],
            'en' => ['An unassigned lead is past its deadline', '{{lead_name}} has had no owner for {{minutes}} minutes — assign it or take it yourself.', 'Open the lead']],
        'sla_deadline' => ['kind' => 'sla', 'severity' => 'critical', 'needs' => ['lead_name', 'minutes', 'owner'],
            'ar' => ['تجاوز مهلة أول تواصل', '{{lead_name}} فاتت مهلة أول تواصل بـ{{minutes}} دقيقة{{owner}}', 'فتح العميل'],
            'en' => ['First-contact deadline missed', '{{lead_name}} missed the first-contact deadline by {{minutes}} minutes{{owner}}', 'Open the lead']],
        'sla_remind' => ['kind' => 'sla', 'severity' => 'critical', 'needs' => ['lead_name', 'minutes'],
            'ar' => ['تذكير: عميل ينتظر أول تواصل', '{{lead_name}} ينتظر أول تواصل منذ {{minutes}} دقيقة.', 'فتح العميل'],
            'en' => ['Reminder: a customer is waiting for first contact', '{{lead_name}} has been waiting for first contact for {{minutes}} minutes.', 'Open the lead']],
        'lead_reassigned' => ['kind' => 'lead_reassigned', 'severity' => 'info', 'needs' => ['lead_name'],
            'ar' => ['أُسند إليك عميل', '{{lead_name}} أصبح مسؤوليتك الآن.', 'فتح العميل'],
            'en' => ['A lead was assigned to you', '{{lead_name}} is now yours.', 'Open the lead']],
        'task_due' => ['kind' => 'task_due', 'severity' => 'info', 'needs' => ['task_title'],
            'ar' => ['مهمة يحين وقتها', '{{task_title}}', 'فتح المهام'],
            'en' => ['A task is due', '{{task_title}}', 'Open tasks']],
        'task_overdue' => ['kind' => 'task_overdue', 'severity' => 'warning', 'needs' => ['task_title'],
            'ar' => ['مهمة متأخرة', '{{task_title}}', 'فتح المهام'],
            'en' => ['A task is overdue', '{{task_title}}', 'Open tasks']],
        'appointment_reminder' => ['kind' => 'appointment_reminder', 'severity' => 'info', 'needs' => ['lead_name', 'appointment_date', 'appointment_time'],
            'ar' => ['تذكير بموعد', 'موعد {{lead_name}} في {{appointment_date}} الساعة {{appointment_time}}.', 'فتح العميل'],
            'en' => ['Appointment reminder', '{{lead_name}} is booked for {{appointment_date}} at {{appointment_time}}.', 'Open the lead']],
        'appointment_changed' => ['kind' => 'appointment_changed', 'severity' => 'info', 'needs' => ['lead_name', 'appointment_date', 'appointment_time'],
            'ar' => ['تغيّر موعد', 'أصبح موعد {{lead_name}} في {{appointment_date}} الساعة {{appointment_time}}.', 'فتح العميل'],
            'en' => ['An appointment moved', '{{lead_name}} is now booked for {{appointment_date}} at {{appointment_time}}.', 'Open the lead']],
        'appointment_cancelled' => ['kind' => 'appointment_cancelled', 'severity' => 'info', 'needs' => ['lead_name'],
            'ar' => ['أُلغي موعد', 'أُلغي موعد {{lead_name}}.', 'فتح العميل'],
            'en' => ['An appointment was cancelled', 'The appointment with {{lead_name}} was cancelled.', 'Open the lead']],
        'visit_completed' => ['kind' => 'visit_completed', 'severity' => 'info', 'needs' => ['lead_name'],
            'ar' => ['تمت الزيارة', 'تمت زيارة {{lead_name}}. سجّل نتيجتها.', 'فتح العميل'],
            'en' => ['Visit done', 'The visit with {{lead_name}} took place. Record the outcome.', 'Open the lead']],
        'reservation_created' => ['kind' => 'reservation_created', 'severity' => 'info', 'needs' => ['lead_name'],
            'ar' => ['حجز جديد', 'حُجزت وحدة لـ{{lead_name}}.', 'فتح العميل'],
            'en' => ['New reservation', 'A unit was reserved for {{lead_name}}.', 'Open the lead']],
        'reservation_expiring' => ['kind' => 'reservation_expiring', 'severity' => 'warning', 'needs' => ['lead_name'],
            'ar' => ['حجز يوشك أن ينتهي', 'ينتهي حجز {{lead_name}} خلال 24 ساعة.', 'فتح العميل'],
            'en' => ['A reservation is about to lapse', 'The hold for {{lead_name}} ends within 24 hours.', 'Open the lead']],
        'reservation_expiring_soon' => ['kind' => 'reservation_expiring_soon', 'severity' => 'critical', 'needs' => ['lead_name', 'hours'],
            'ar' => ['حجز ينتهي قريب', 'حجز {{lead_name}} ينتهي بعد {{hours}} ساعة تقريبًا. مدّده أو افرج الوحدة.', 'فتح العميل'],
            'en' => ['A hold ends soon', 'The hold for {{lead_name}} ends in about {{hours}} hours. Extend it or release the unit.', 'Open the lead']],
        'reservation_cancelled' => ['kind' => 'reservation_cancelled', 'severity' => 'info', 'needs' => ['lead_name'],
            'ar' => ['أُلغي حجز', 'أُلغي حجز {{lead_name}}.', 'فتح العميل'],
            'en' => ['A reservation was cancelled', 'The hold for {{lead_name}} was cancelled.', 'Open the lead']],
        'sale_completed' => ['kind' => 'sale_completed', 'severity' => 'info', 'needs' => ['lead_name'],
            'ar' => ['صفقة مكتملة', 'تمّت الصفقة مع {{lead_name}}.', 'فتح العميل'],
            'en' => ['Sale completed', 'The sale with {{lead_name}} is done.', 'Open the lead']],
        'sheets_sync_failed' => ['kind' => 'sheet_sync_failed', 'severity' => 'warning', 'needs' => ['source_name'],
            'ar' => ['تعذرت مزامنة جدول Google', 'لم تُقرأ صفوف جديدة من «{{source_name}}».', 'فتح التكاملات'],
            'en' => ['A Google Sheet failed to sync', 'No new rows were read from "{{source_name}}".', 'Open integrations']],
        'interested_lead' => ['kind' => 'interested_lead', 'severity' => 'warning', 'needs' => ['lead_name', 'about', 'suggestion'],
            'ar' => ['عميل مهتم', '{{lead_name}} أبدى اهتمامًا{{about}} — تواصل معه قبل غيرك.{{suggestion}}', 'فتح العميل'],
            'en' => ['An interested lead', '{{lead_name}} showed interest{{about}} — reach out before anyone else.{{suggestion}}', 'Open the lead']],
        'appointment_requested' => ['kind' => 'appointment_requested', 'severity' => 'critical', 'needs' => ['lead_name', 'about'],
            'ar' => ['عميل يطلب موعدًا', '{{lead_name}} طلب موعد زيارة{{about}} — احجزه الآن.', 'فتح العميل'],
            'en' => ['A customer asks for an appointment', '{{lead_name}} asked for a visit{{about}} — book it now.', 'Open the lead']],
        'reservation_intent' => ['kind' => 'reservation_intent', 'severity' => 'critical', 'needs' => ['lead_name', 'about'],
            'ar' => ['عميل يريد الحجز', '{{lead_name}} يريد حجز وحدة{{about}} — أكمل معه الآن.', 'فتح العميل'],
            'en' => ['A customer wants to reserve', '{{lead_name}} wants to reserve a unit{{about}} — continue with them now.', 'Open the lead']],
        'high_value_lead' => ['kind' => 'high_value_lead', 'severity' => 'warning', 'needs' => ['lead_name', 'about', 'from'],
            'ar' => ['عميل عالي القيمة', '{{lead_name}}{{about}} — ميزانية تتجاوز {{from}} ر.س.', 'فتح العميل'],
            'en' => ['A high-value lead', '{{lead_name}}{{about}} — budget above SAR {{from}}.', 'Open the lead']],
        'automation_failed' => ['kind' => 'automation_failed', 'severity' => 'warning', 'needs' => ['rule_prefix', 'why'],
            'ar' => ['فشل في الأتمتة', '{{rule_prefix}}{{why}}', 'فتح الأتمتة'],
            'en' => ['An automation failed', '{{rule_prefix}}{{why}}', 'Open automation']],
        'agent_failed' => ['kind' => 'agent_failed', 'severity' => 'warning', 'needs' => ['agent_name', 'why'],
            'ar' => ['تعذّر تشغيل وكيل', 'الوكيل «{{agent_name}}»: {{why}}', 'فتح الوكلاء'],
            'en' => ['An agent could not run', 'Agent “{{agent_name}}”: {{why}}', 'Open agents']],
        'rule_daily_cap' => ['kind' => 'rule_daily_cap', 'severity' => 'warning', 'needs' => ['rule_name', 'cap'],
            'ar' => ['قاعدة بلغت سقفها اليومي', '«{{rule_name}}» نفّذت {{cap}} إجراءً اليوم وتوقفت حتى الغد.', 'فتح السجل'],
            'en' => ['A rule reached its daily cap', '“{{rule_name}}” carried out {{cap}} actions today and stopped until tomorrow.', 'Open the history']],
        'tracking_failure' => ['kind' => 'tracking_failure', 'severity' => 'critical', 'needs' => ['label', 'why'],
            'ar' => ['عطل في التتبع — {{label}}', '{{why}}', 'فتح التتبع'],
            'en' => ['Tracking problem — {{label}}', '{{why}}', 'Open tracking']],
        'interest_sla_due_soon' => ['kind' => 'interest_sla_due_soon', 'severity' => 'warning', 'needs' => ['label', 'lead_name', 'minutes_left'],
            'ar' => ['عميل {{label}} يقترب موعده', '{{lead_name}} — تبقّى {{minutes_left}} دقيقة.', 'فتح العميل'],
            'en' => ['A {{label}} lead is near its deadline', '{{lead_name}} — {{minutes_left}} minutes left.', 'Open the lead']],
        'interest_sla_breached' => ['kind' => 'interest_sla_breached', 'severity' => 'critical', 'needs' => ['label', 'lead_name', 'target_minutes'],
            'ar' => ['عميل {{label}} ينتظر ردًّا', '{{lead_name}} تجاوز مهلة {{target_minutes}} دقيقة — تواصل معه الآن.', 'فتح العميل'],
            'en' => ['A {{label}} lead is waiting for a reply', '{{lead_name}} is past the {{target_minutes}}-minute deadline — reach out now.', 'Open the lead']],
        'interest_sla_escalated' => ['kind' => 'interest_sla_escalated', 'severity' => 'critical', 'needs' => ['label', 'lead_name', 'owner_name'],
            'ar' => ['تصعيد: عميل {{label}} بلا رد', '{{lead_name}} عند {{owner_name}} تجاوز مهلته.', 'فتح العميل'],
            'en' => ['Escalation: a {{label}} lead with no reply', '{{lead_name}}, with {{owner_name}}, is past the deadline.', 'Open the lead']],
        'visit_no_show' => ['kind' => 'visit_no_show', 'severity' => 'warning', 'needs' => ['lead_name'],
            'ar' => ['عميل لم يحضر الزيارة', '{{lead_name}} لم يحضر موعده — تواصل معه لإعادة الجدولة.', 'فتح العميل'],
            'en' => ['A customer missed the visit', '{{lead_name}} did not show up — reach out to reschedule.', 'Open the lead']],
        'customer_reply_unassigned' => ['kind' => 'customer_reply_unassigned', 'severity' => 'warning', 'needs' => [],
            'ar' => ['ردّ واتساب يحتاج إسناد', 'وصلت رسالة واتساب من عميل له أكثر من فرصة — حدّد الفرصة الصحيحة.', 'فتح الصندوق'],
            'en' => ['A WhatsApp reply needs placing', 'A WhatsApp message arrived from a customer with more than one opportunity — pick the right one.', 'Open the inbox']],
        'delivery_failed' => ['kind' => 'delivery_failed', 'severity' => 'critical', 'needs' => ['lead_name'],
            'ar' => ['تعذّر الوصول إلى عميل آليًا', '{{lead_name}}: فشل واتساب والبريد — اتصل به مباشرة.', 'فتح العميل'],
            'en' => ['A customer could not be reached automatically', '{{lead_name}}: WhatsApp and email both failed — call them directly.', 'Open the lead']],
        'reply_overdue_backlog' => ['kind' => 'reply_overdue_backlog', 'severity' => 'critical', 'needs' => ['count'],
            'ar' => ['{{count}} عملاء تجاوزوا مهلة الرد', 'عملاء مهتمون ما ردّ عليهم أحد ضمن مهلة مستواهم.', 'فتح القائمة'],
            'en' => ['{{count}} leads are past their reply deadline', 'Interested leads nobody answered within their level window.', 'Open the list']],
        'source_sync_failing' => ['kind' => 'source_sync_failing', 'severity' => 'warning', 'needs' => ['provider_name'],
            'ar' => ['تعثّرت قراءة {{provider_name}}', 'ما وصلت عملاء جدد من {{provider_name}}. راجع الربط وصحة المزامنة.', 'فتح التكاملات'],
            'en' => ['Reading {{provider_name}} is failing', 'No new leads arrived from {{provider_name}}. Check the connection and sync health.', 'Open integrations']],
        'source_silent' => ['kind' => 'source_silent', 'severity' => 'warning', 'needs' => ['provider_name'],
            'ar' => ['سكتت {{provider_name}}', 'ما وصل عميل جديد من {{provider_name}} أطول من المعتاد لهذا المصدر. تأكد أن الحملة شغالة والربط سليم.', 'فتح التكاملات'],
            'en' => ['{{provider_name}} went quiet', 'No new lead arrived from {{provider_name}} for longer than usual for this source. Check the campaign is running and the connection is healthy.', 'Open integrations']],
        'provider_disconnected' => ['kind' => 'provider_disconnected', 'severity' => 'critical', 'needs' => ['provider_name'],
            'ar' => ['انقطع الاتصال بـ{{provider_name}}', 'يلزم إعادة الربط، وإلى ذلك الحين لا يعمل هذا التكامل.', 'فتح التكاملات'],
            'en' => ['{{provider_name}} is disconnected', 'It needs connecting again, and does not work until then.', 'Open integrations']],
        'connection_expiring' => ['kind' => 'connection_expiring', 'severity' => 'warning', 'needs' => ['provider_name'],
            'ar' => ['جدّد ربط {{provider_name}}', 'صلاحية الربط تنتهي قريب أو انتهت. أعد الربط قبل ما يتوقف.', 'فتح التكاملات'],
            'en' => ['Renew the {{provider_name}} connection', 'Its access is ending or has ended. Connect it again before it stops.', 'Open integrations']],
        'delivery_failing' => ['kind' => 'delivery_failing', 'severity' => 'warning', 'needs' => ['channel_name', 'reason_name', 'count'],
            'ar' => ['رسائل {{channel_name}} ما وصلت', '{{count}} رسالة فشلت اليوم بسبب: {{reason_name}}.', 'فتح صحة الإرسال'],
            'en' => ['{{channel_name}} messages are not arriving', '{{count}} messages failed today: {{reason_name}}.', 'Open delivery health']],
        'webhook_failed' => ['kind' => 'webhook_failed', 'severity' => 'warning', 'needs' => ['webhook_name'],
            'ar' => ['أُوقف Webhook بعد فشل متكرر', 'توقف الإرسال إلى «{{webhook_name}}».', 'فتح التكاملات'],
            'en' => ['A webhook was paused after repeated failures', 'Sending to "{{webhook_name}}" has stopped.', 'Open integrations']],
        'lead_intake_failed' => ['kind' => 'lead_intake_failed', 'severity' => 'critical', 'needs' => ['provider_name'],
            'ar' => ['تعذّر استلام عميل من {{provider_name}}', 'العميل ما دخل مهتم. راجع الربط.', 'فتح التكاملات'],
            'en' => ['A lead from {{provider_name}} could not be received', 'The lead did not reach Mohtam. Check the connection.', 'Open integrations']],
        'sheet_mirror_failed' => ['kind' => 'sheet_mirror_failed', 'severity' => 'warning', 'needs' => [],
            'ar' => ['تعذرت كتابة عميل في جدول Google', 'العميل محفوظ في مهتم، لكنه لم يظهر في الجدول.', 'فتح التكاملات'],
            'en' => ['A lead could not be written to Google Sheets', 'The lead is safe in Mohtam, but is not in the sheet.', 'Open integrations']],
    ];

    /** @return array{kind:string, severity:string, title:string, body:string, cta:string}|null null: a variable it needs is missing */
    public static function render(string $key, ?string $locale, array $variables): ?array
    {
        $template = self::TEMPLATES[$key] ?? null;

        if ($template === null) {
            return null;
        }

        foreach ($template['needs'] as $needed) {
            if (! in_array($needed, self::OPTIONAL, true) && blank($variables[$needed] ?? null)) {
                Log::warning('notification.template_incomplete', ['template' => $key, 'missing' => $needed]);

                return null;
            }
        }

        [$title, $body, $cta] = $template[$locale === 'en' ? 'en' : 'ar'];
        $fill = fn (string $text) => preg_replace_callback('/\{\{\s*(\w+)\s*\}\}/', fn ($m) => (string) ($variables[$m[1]] ?? ''), $text);

        return ['kind' => $template['kind'], 'severity' => $template['severity'], 'title' => $fill($title), 'body' => $fill($body), 'cta' => $cta];
    }
}
