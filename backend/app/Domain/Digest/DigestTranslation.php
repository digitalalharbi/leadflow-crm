<?php

namespace App\Domain\Digest;

/**
 * The summaries are composed once, in Arabic, by DigestComposer. For a reader whose language is English this says the
 * same fixed words in English at the last step, so the figures, the order and the links are exactly the composed ones.
 * Words it does not know (a campaign's own name, a source's name) stay as they are; nothing is invented.
 */
final class DigestTranslation
{
    public const EN = [
        'عملاء الأمس' => 'Yesterday’s leads', 'بانتظار أول تواصل' => 'Waiting for first contact', 'باهتمام مرتفع' => 'High interest',
        'عملاء مهتمون بانتظار الرد' => 'Interested, waiting for a reply', 'تجاوز مهلة الرد' => 'Past the reply deadline', 'متابعات متأخرة' => 'Overdue follow-ups',
        'طلبات زيارة' => 'Visit requests', 'زيارات اليوم' => 'Visits today', 'حجوزات بانتظار التأكيد' => 'Reservations to confirm', 'صفقات أمس' => 'Yesterday’s deals',
        'إيراد أمس' => 'Yesterday’s revenue', 'فشل الأتمتة' => 'Automation failures', 'مصادر لا تصل منها عملاء' => 'Sources not delivering',
        'ملخص المبيعات اليومي' => 'Daily sales summary', 'ابدأ بهؤلاء' => 'Start with these', 'مصادر تحتاج انتباهًا' => 'Sources that need attention',
        'الإنفاق' => 'Spend', 'العملاء' => 'Leads', 'مؤهلون' => 'Qualified', 'مهتمون' => 'Interested', 'زيارات' => 'Visits', 'حجوزات' => 'Reservations', 'صفقات' => 'Deals',
        'الإيراد' => 'Revenue', 'تكلفة العميل' => 'Cost per lead', 'تكلفة الاكتساب' => 'Acquisition cost', 'العائد على الإنفاق' => 'Return on spend',
        'ملخص التسويق الأسبوعي' => 'Weekly marketing summary', 'أفضل عائد' => 'Best return', 'إنفاق بلا تأهيل — راجعه' => 'Spend with no qualified leads — review it',
        'ملخص التسويق الأسبوعي — حسب مصدر العميل' => 'Weekly marketing summary — by lead source', 'حسب المنصة (لا حملات مزامنة؛ الأرقام من مصدر كل عميل)' => 'By platform (no synced campaigns; figures come from each lead’s source)',
        'عملاء جدد' => 'New leads', 'مبيعات' => 'Sales', 'منصات في خطر' => 'Platforms at risk', 'الملخص التنفيذي الأسبوعي' => 'Weekly executive summary', 'أفضل الحملات' => 'Best campaigns',
        'نسبة التأهيل' => 'Qualification rate', 'نسبة الاهتمام' => 'Interest rate', 'نسبة الإغلاق' => 'Close rate', 'الرد في الوقت' => 'Replied on time', 'نسبة التواصل' => 'Contact rate',
        'نجاح الأتمتة' => 'Automation success', 'الملخص التنفيذي الشهري' => 'Monthly executive summary', 'أفضل حملات الشهر عائدًا' => 'Best campaigns of the month by return',
        'إنفاق بلا تأهيل — أوقفه أو راجعه' => 'Spend with no qualified leads — stop or review it', 'أسباب الخسارة' => 'Loss reasons', 'ملاحظات الشهر' => 'Notes of the month',
        'نسبة التحويل' => 'Conversion rate', 'سرعة أول تواصل' => 'Time to first contact', 'مدة إغلاق الصفقة' => 'Deal cycle', 'نصيب الأتمتة من العمل' => 'Automation’s share of the work',
        'وقت وفّرته الأتمتة (تقدير)' => 'Time automation saved (estimate)', 'الإسناد حسب المنصة' => 'Attribution by platform', 'مشاكل التتبع' => 'Tracking problems', 'مشاكل الأتمتة' => 'Automation problems',
    ];

    /** Fixed fragments inside a line (units and phrases); applied after the exact matches. */
    public const FRAGMENTS = [
        ' ر.س.' => ' SAR', ' عميل،' => ' leads,', ' مؤهل،' => ' qualified,', ' صفقة' => ' deals', ' عميل' => ' leads', ' يوم' => ' days', ' د' => ' min',
        'اهتمام مرتفع' => 'High interest', 'جاهز للزيارة' => 'Ready for a visit', 'جاهز للحجز' => 'Ready to reserve', 'مهتم' => 'Interested',
        'مصدر غير معروف' => 'Unknown source', ' — لا يصل منها ما يكفي، راجع الربط' => ' — not enough is arriving, check the connection',
        ' إجراء لم يكتمل' => ' actions did not finish', ' عميل ينتظر مندوبًا بعد الأتمتة' => ' leads wait for a rep after automation',
    ];

    /**
     * @param  array<string,mixed>  $digest
     * @return array<string,mixed>
     */
    public static function toEnglish(array $digest): array
    {
        $say = fn (?string $text) => $text === null ? null : (self::EN[$text] ?? strtr($text, self::FRAGMENTS));

        $digest['title'] = $say($digest['title'] ?? null);
        $digest['stats'] = array_map(function (array $stat) use ($say) {
            $stat['label'] = $say($stat['label']);

            if (is_string($stat['value'] ?? null)) {
                $stat['value'] = strtr($stat['value'], self::FRAGMENTS);
            }

            return $stat;
        }, $digest['stats'] ?? []);
        $digest['lists'] = array_map(function (array $list) use ($say) {
            $list['title'] = $say($list['title']);
            $list['items'] = array_map(fn ($item) => strtr((string) $item, self::FRAGMENTS), $list['items'] ?? []);

            return $list;
        }, $digest['lists'] ?? []);

        return $digest;
    }
}
