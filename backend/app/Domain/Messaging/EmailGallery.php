<?php

namespace App\Domain\Messaging;

use App\Models\MessageTemplate;

/**
 * Branded email layouts, each written in Arabic and in English: its own colour, heading and arrangement.
 *
 * It sits beside the journey library and follows the same rules: nothing here is sent by being listed, a layout is
 * written into the workspace switched off and once only, and a company's own edits are never overwritten. A
 * placeholder carries a fallback after a bar, so a lead with no such value never sees a bare placeholder.
 */
final class EmailGallery
{
    public const LAYOUTS = ['welcome', 'follow_up', 'appointment', 'thank_you'];

    public const LANGUAGES = ['ar', 'en'];

    private const PURPOSE = ['welcome' => 'welcome', 'follow_up' => 'interested_follow_up', 'appointment' => 'appointment', 'thank_you' => 'thank_you'];

    private const ACCENT = ['welcome' => '#1D5E52', 'follow_up' => '#2F4E9E', 'appointment' => '#B8651B', 'thank_you' => '#7A3E9D'];

    /** @return list<array<string,mixed>> */
    public static function entries(): array
    {
        $copy = [
            'ar' => [
                'welcome' => ['ترحيب', 'أهلًا بك {{name|بك}}', 'أهلًا بك', "هلا {{name|بك}}،\n\nمعك {{agent|فريق المبيعات}} من {{company}}. وصلنا اهتمامك بـ{{project|مشاريعنا}} ويسعدنا نخدمك.\n\nردّ على هذه الرسالة بالوقت المناسب لك ونرتب اتصالًا."],
                'follow_up' => ['متابعة', 'هل وصلتك التفاصيل؟', 'متابعة سريعة', "هلا {{name|بك}}،\n\nحبيت أطمّن إذا اطّلعت على تفاصيل {{project|المشروع}}.\n\nإذا عندك أي سؤال اكتب لي هنا وأتولى الباقي."],
                'appointment' => ['موعد', 'تذكير بموعدك', 'موعدك قريب', "هلا {{name|بك}}،\n\nنذكّرك بموعدك {{appointment_time|القادم}} لزيارة {{project|المشروع}}.\n\nإذا احتجت تغيير الوقت ردّ على هذه الرسالة."],
                'thank_you' => ['شكر', 'شكرًا لثقتك', 'شكرًا لك', "هلا {{name|بك}}،\n\nشكرًا لثقتك بـ{{company|شركتنا}}. يسعدنا نخدمك دائمًا ونحن حاضرون لأي شيء تحتاجه."],
            ],
            'en' => [
                'welcome' => ['Welcome', 'Welcome, {{name|there}}', 'Welcome', "Hello {{name|there}},\n\nThis is {{agent|our sales team}} from {{company}}. We received your interest in {{project|our projects}} and we are glad to help.\n\nReply with a time that suits you and we will arrange a call."],
                'follow_up' => ['Follow-up', 'Did the details reach you?', 'A quick follow-up', "Hello {{name|there}},\n\nI wanted to check that you saw the details of {{project|the project}}.\n\nIf you have a question, write back here and I will take care of the rest."],
                'appointment' => ['Appointment', 'A reminder of your appointment', 'Your appointment is near', "Hello {{name|there}},\n\nThis is a reminder of your appointment {{appointment_time|soon}} to visit {{project|the project}}.\n\nIf you need another time, reply to this email."],
                'thank_you' => ['Thank you', 'Thank you for your trust', 'Thank you', "Hello {{name|there}},\n\nThank you for trusting {{company|us}}. We are always glad to help with anything you need."],
            ],
        ];

        $entries = [];
        $order = 300;

        foreach (self::LAYOUTS as $layout) {
            foreach (self::LANGUAGES as $language) {
                [$name, $subject, $heading, $body] = $copy[$language][$layout];
                $entries[] = [
                    'key' => "gallery_{$layout}_{$language}", 'layout' => $layout, 'language' => $language, 'purpose' => self::PURPOSE[$layout],
                    'name' => ($language === 'ar' ? 'معرض: ' : 'Gallery: ').$name, 'subject' => $subject, 'body' => $body, 'sort_order' => $order++,
                    'design' => ['show_logo' => true, 'accent' => self::ACCENT[$layout], 'heading' => $heading, 'blocks' => [['type' => 'divider']]],
                ];
            }
        }

        return $entries;
    }

    /** Writes the chosen layouts into the current workspace, off. Returns the keys written; one already held, or unknown, is skipped. */
    public function install(array $keys): array
    {
        $held = MessageTemplate::query()->whereNotNull('library_key')->pluck('library_key')->all();
        $byKey = array_column(self::entries(), null, 'key');
        $written = [];

        foreach (array_unique($keys) as $key) {
            $entry = $byKey[$key] ?? null;

            if ($entry === null || in_array($key, $held, true)) {
                continue;
            }

            $name = $entry['name'];
            $n = 1;
            while (MessageTemplate::query()->where('name', $name)->exists()) {
                $name = $entry['name'].' '.++$n;
            }

            MessageTemplate::create([
                'name' => $name, 'channel' => 'email', 'subject' => $entry['subject'], 'body' => $entry['body'], 'design' => $entry['design'],
                'purpose' => $entry['purpose'], 'stage' => null, 'language' => $entry['language'], 'is_active' => false,
                'sort_order' => $entry['sort_order'], 'library_key' => $key,
            ]);

            $written[] = $key;
        }

        return $written;
    }
}
