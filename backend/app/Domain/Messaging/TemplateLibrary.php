<?php

namespace App\Domain\Messaging;

use App\Models\MessageTemplate;

/**
 * Ready-made messages for each moment of the customer's journey, in Saudi white dialect.
 *
 * Nothing here is sent by being listed, and nothing installed is on: every message is written into the workspace
 * switched off, so a company reads it, edits it and decides. Each is installed once per workspace (the library key
 * is unique), and a workspace's own edits are never overwritten by installing again.
 *
 * Variables carry a safe fallback after a bar, {{name|بك}}: the words used when the lead has no such value. A
 * placeholder with no value and no fallback is removed by the renderer; one never reaches a customer.
 *
 * A WhatsApp message is registered as a draft: outside the 24-hour window Meta only delivers a template it approved,
 * so the workspace registers the twin with Meta and records the outcome here.
 */
final class TemplateLibrary
{
    /** The journey, in the order a customer meets it. */
    public const STAGES = ['first_contact', 'no_answer', 'follow_up', 'appointment_reminder', 'post_visit', 'reactivation', 'thank_you'];

    public const CHANNELS = ['whatsapp', 'email'];

    /** Which saved-message purpose each stage answers, so a rule asking for "the reminder" finds it once activated. */
    private const PURPOSE = [
        'first_contact' => 'welcome',
        'no_answer' => 'reminder',
        'follow_up' => 'interested_follow_up',
        'appointment_reminder' => 'appointment',
        'post_visit' => 'post_visit',
        'reactivation' => 'reactivation',
        'thank_you' => 'thank_you',
    ];

    private const STOP = "\n\nللإيقاف أرسل: إيقاف";

    /** @return list<array<string,mixed>> */
    public static function entries(): array
    {
        $whatsapp = [
            'first_contact' => ['أول تواصل', 'هلا {{name|بك}}، معك {{agent|فريق المبيعات}} من {{company}}. وصلنا اهتمامك بـ{{project|مشاريعنا}}، وأحب أعرف وش اللي يهمك فيه أكثر؟ أقدر أرتب لك اتصال بالوقت اللي يناسبك.'],
            'no_answer' => ['ما رد عليّ', 'هلا {{name|بك}}، حاولت أتصل فيك بخصوص {{project|اهتمامك}} وما لحقتك. متى يناسبك أتصل؟ أو اكتب لي هنا وأرد عليك مباشرة.'],
            'follow_up' => ['متابعة', 'هلا {{name|بك}}، حبيت أطمّن إذا وصلتك تفاصيل {{project|المشروع}}. إذا عندك أي سؤال أنا حاضر، وإذا تفضل نرتب اتصال قصير قل لي الوقت.'.self::STOP],
            'appointment_reminder' => ['تذكير بالموعد', 'هلا {{name|بك}}، تذكير بموعدك {{appointment_time|القادم}} لزيارة {{project|المشروع}}. إذا تغيّر عندك شيء أخبرني وأعدّل الموعد.'],
            'post_visit' => ['بعد الزيارة', 'هلا {{name|بك}}، شكرًا على زيارتك لـ{{project|المشروع}}. وش كان انطباعك؟ وإذا تبي نراجع الأسعار أو الخيارات المناسبة لك أنا جاهز.'],
            'reactivation' => ['إعادة التواصل', 'هلا {{name|بك}}، مرّ وقت من آخر تواصل بخصوص {{project|اهتمامك}}. فيه تحديثات جديدة قد تهمك، تحب أرسلها لك؟'.self::STOP],
            'thank_you' => ['شكر', 'شكرًا لك {{name|عميلنا الكريم}} على ثقتك بـ{{company|شركتنا}}. يسعدنا نخدمك دائمًا، وإذا احتجت أي شيء اكتب لنا هنا.'],
        ];

        $email = [
            'first_contact' => ['أول تواصل', 'شكرًا لاهتمامك {{name|بك}}', "هلا {{name|بك}}،\n\nمعك {{agent|فريق المبيعات}} من {{company}}. وصلنا اهتمامك بـ{{project|مشاريعنا}} وأحب أتعرف على احتياجك أكثر.\n\n{{facts}}\n\nردّ على هذه الرسالة بالوقت المناسب لك ونرتب اتصالًا أو زيارة.", 'أهلًا بك'],
            'no_answer' => ['ما رد عليّ', 'حاولنا الوصول إليك', "هلا {{name|بك}}،\n\nحاولت أتصل فيك بخصوص {{project|اهتمامك}} وما لحقتك.\n\nقل لي الوقت الأنسب لك وأتصل فيك، أو ردّ على هذه الرسالة بأي سؤال.", 'ما لحقناك'],
            'follow_up' => ['متابعة', 'هل وصلتك التفاصيل؟', "هلا {{name|بك}}،\n\nحبيت أطمّن إذا اطّلعت على تفاصيل {{project|المشروع}}. إذا عندك أي سؤال أو تفضل نرتب مكالمة قصيرة، اكتب لي هنا وأتولى الباقي.", 'متابعة سريعة'],
            'appointment_reminder' => ['تذكير بالموعد', 'تذكير بموعدك', "هلا {{name|بك}}،\n\nنذكّرك بموعدك {{appointment_time|القادم}} لزيارة {{project|المشروع}}.\n\nإذا احتجت تغيير الوقت ردّ على هذه الرسالة ونرتب لك موعدًا آخر.", 'موعدك قريب'],
            'post_visit' => ['بعد الزيارة', 'شكرًا على زيارتك', "هلا {{name|بك}}،\n\nشكرًا على زيارتك لـ{{project|المشروع}}. يسعدنا نسمع انطباعك، وإذا تحب نراجع الخيارات والأسعار المناسبة لك فنحن جاهزون.", 'شكرًا لزيارتك'],
            'reactivation' => ['إعادة التواصل', 'جديد قد يهمك', "هلا {{name|بك}}،\n\nمرّ وقت من آخر تواصل بخصوص {{project|اهتمامك}}. عندنا تحديثات جديدة قد تناسبك، وإذا تحب أرسلها لك ردّ على هذه الرسالة.", 'اشتقنا لك'],
            'thank_you' => ['شكر', 'شكرًا لثقتك', "هلا {{name|بك}}،\n\nشكرًا لثقتك بـ{{company|شركتنا}}. يسعدنا نخدمك دائمًا، ونحن حاضرون لأي شيء تحتاجه.", 'شكرًا لك'],
        ];

        $entries = [];
        $order = 100;

        foreach (self::STAGES as $stage) {
            [$name, $body] = $whatsapp[$stage];
            $entries[] = [
                'key' => "{$stage}_whatsapp", 'stage' => $stage, 'channel' => 'whatsapp', 'purpose' => self::PURPOSE[$stage],
                'name' => "مكتبة: {$name}", 'subject' => null, 'body' => $body, 'design' => null, 'sort_order' => $order++,
            ];

            [$name, $subject, $text, $heading] = $email[$stage];
            $entries[] = [
                'key' => "{$stage}_email", 'stage' => $stage, 'channel' => 'email', 'purpose' => self::PURPOSE[$stage],
                'name' => "مكتبة: {$name}", 'subject' => $subject, 'body' => $text, 'sort_order' => $order++,
                'design' => ['show_logo' => true, 'heading' => $heading, 'blocks' => [['type' => 'divider']]],
            ];
        }

        return $entries;
    }

    /** @return array<string,mixed>|null */
    public static function find(string $key): ?array
    {
        foreach (self::entries() as $entry) {
            if ($entry['key'] === $key) {
                return $entry;
            }
        }

        return null;
    }

    /**
     * Writes the chosen messages into the current workspace, off. Returns the keys that were written; a key already
     * installed, or an unknown one, is skipped and never overwritten.
     *
     * @param  list<string>  $keys
     * @return list<string>
     */
    public function install(array $keys): array
    {
        $installed = MessageTemplate::query()->whereNotNull('library_key')->pluck('library_key')->all();
        $written = [];

        foreach (array_unique($keys) as $key) {
            $entry = self::find((string) $key);

            if ($entry === null || in_array($entry['key'], $installed, true)) {
                continue;
            }

            // A name already taken by the workspace's own message is theirs: the library takes a numbered one.
            $name = $entry['name'];
            $n = 1;
            while (MessageTemplate::query()->where('name', $name)->exists()) {
                $name = $entry['name'].' '.++$n;
            }

            MessageTemplate::create([
                'name' => $name,
                'channel' => $entry['channel'],
                'subject' => $entry['subject'],
                'body' => $entry['body'],
                'design' => $entry['design'],
                'purpose' => $entry['purpose'],
                'stage' => null,
                'language' => null,
                'is_active' => false,
                'sort_order' => $entry['sort_order'],
                'library_key' => $entry['key'],
                'approval_status' => $entry['channel'] === 'whatsapp' ? 'draft' : null,
                'approval_changed_at' => $entry['channel'] === 'whatsapp' ? now() : null,
            ]);

            $written[] = $entry['key'];
        }

        return $written;
    }
}
