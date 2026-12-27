<?php

namespace App\Domain\Analytics;

use App\Domain\Leads\LeadCounters;
use App\Domain\Leads\LeadViews;
use App\Models\Lead;
use App\Models\User;

/**
 * The one list of every figure a report card may show: its name, its formula in a few words, the rule it is counted by
 * and the list that rule opens. A card reads its definition here (an icon with a tooltip), and the count it shows is
 * the length of the list behind `href` because both come from the same `LeadCounters` rule. A figure that has no
 * definition, or no list, is not in the registry and cannot be a card; `KpiRegistryTest` fails for it.
 *
 * Each entry: key (the `LeadCounters` rule), label, formula (Arabic, short), source, href (the real list).
 */
final class KpiRegistry
{
    /** @return array<string,array{label:string,formula:string}> rule => words */
    private const WORDS = [
        'needs_human' => ['يحتاج شخصًا', 'مفتوح، سلّمته الأتمتة ولم يتصرف أحد بعد التسليم'],
        'no_reply' => ['بلا رد', 'كتبنا ولم يرد، ومضى يوم'],
        'high_value' => ['قيمة عالية', 'مفتوح وقيمته فوق حد المساحة'],
        'new_today' => ['جديد اليوم', 'وصل اليوم بتوقيت المساحة'],
        'qualified' => ['مؤهل الآن', 'مفتوح وحالة تأهيله «مؤهل» حاليًا'],
        'stalled' => ['متوقف', 'مفتوح بلا نشاط أكثر من المدة المحددة'],
        'interested' => ['مهتم', 'مفتوح ومستوى اهتمامه مهتم أو أعلى'],
        'hot' => ['ساخن', 'مفتوح وحرارته ساخن'],
        'awaiting_contact' => ['ينتظر أول تواصل', 'مفتوح وجديد ولم يُتصل به وتجاوز هدف أول تواصل'],
        'uncontacted' => ['بلا تواصل', 'مفتوح ولم يتواصل معه أحد بعد'],
        'overdue' => ['متابعة متأخرة', 'مفتوح وموعد متابعته فات'],
        'needs_follow_up' => ['يحتاج متابعة', 'ينتظر أول تواصل أو متابعته متأخرة'],
        'priority' => ['أولوية', 'مفتوح ومعلَّم أولوية'],
        'unassigned' => ['بلا مسؤول', 'مفتوح ولا مالك له'],
        'replied' => ['ردّ الآن', 'مفتوح وقد أجاب العميل'],
        'wrong_fit' => ['غير مناسب', 'مفتوح ومعلَّم غير مناسب'],
        'attention' => ['يحتاج انتباهًا', 'عملاء صفوف مركز القيادة، كل عميل مرة واحدة'],
        'attention_all' => ['يحتاج انتباهًا (الكل)', 'كما سبق مع عملاء بلا مسؤول لمن يرى الجميع'],
        'team_waiting' => ['ينتظر الفريق', 'غير مغلق وتصنيفه أولوية أو حار أو مؤهل'],
        'reply_waiting' => ['ردّ ينتظرنا', 'العميل كتب أخيرًا ولم يُجَب'],
        'due_later_today' => ['متابعة لاحقًا اليوم', 'موعد متابعته بين الآن ونهاية اليوم'],
        'hot_unassigned' => ['ساخن بلا مسؤول', 'ساخن ولا مالك له'],
        'no_reply_48h' => ['بلا رد ٤٨ ساعة', 'كتبنا ولم يرد ومضى يومان'],
        'due_today' => ['متابعة اليوم', 'موعد متابعته حتى نهاية اليوم'],
        'mine_today' => ['لي اليوم', 'متابعتي اليوم أو ينتظر تواصلي'],
        'queue' => ['قائمة العمل', 'مفتوح وليس تحت المتابعة الآلية إلا إن صار حاراً أو أولوية أو مؤهلاً'],
        'automated' => ['تحت المتابعة الآلية', 'يتولاه المسار الآلي ولا يحتاج شخصاً الآن'],
        'not_qualified' => ['غير مؤهل', 'مفتوح وقيل عنه غير مؤهل بسبب'],
        'needs_review' => ['يحتاج مراجعة', 'القواعد لم تحسم تأهيله'],
        'unassessed' => ['لم يُقيَّم', 'مفتوح ولم يُحكم عليه بعد'],
        'unreachable' => ['تعذّر الوصول', 'مرّ كل تسلسل التواصل ولم يجب أحد'],
        'ready' => ['جاهز للإجراء', 'جاهز لزيارة أو حجز'],
        'rep_called' => ['اتصلنا به', 'سجلنا له اتصالًا مرة أو أكثر، ويُعدّ مرة واحدة'],
        'rep_whatsapped' => ['راسلناه واتساب', 'أرسلنا له واتساب مرة أو أكثر، ويُعدّ مرة واحدة'],
        'rep_no_action' => ['بلا تواصل', 'لا اتصال ولا واتساب مسجّل'],
        'message_failed' => ['فشلت رسائلهم', 'مفتوح وفشلت له رسالة خلال آخر ٧ أيام'],
        'interest_late' => ['تجاوز مهلة الرد', 'مهتم ولم يجبه أحد خلال مهلة مستواه'],
    ];

    /** contact-coverage rules, opened with `contact=` */
    private const CONTACT = [
        'attempted' => ['حاولنا الوصول', 'حاول شخص الوصول إليه مرة على الأقل'],
        'unattempted' => ['بلا محاولة', 'لم يحاول أحد الوصول إليه'],
        'reached' => ['وصلنا إليه', 'وصل إليه شخص فعلًا أو ردّ العميل'],
        'attempted_in_target' => ['محاولة ضمن الهدف', 'أول محاولة جاءت ضمن هدف أول تواصل'],
    ];

    /** Funnel steps, each opened by `?funnel=` (LeadFunnel's own condition: reached this step or any later one). */
    private const STEPS = [
        'contacted' => ['وصلنا إليه', 'جرى التواصل معه أو ردّ أو تقدّم في المسار'],
        'qualified' => ['بلغ التأهيل', 'بلغ مرحلة التأهيل أو ما بعدها'],
        'interested' => ['بلغ الاهتمام', 'اهتمامه مهتم أو أعلى، أو حجز موعدًا'],
        'visit' => ['بلغ الزيارة', 'زار فعلًا أو ما بعدها'],
        'reservation' => ['بلغ الحجز', 'له حجز قائم أو ما بعده'],
        'won' => ['كُسب', 'حالته «مكسوب»'],
    ];

    /** Money figures: the count is the length of the list; `value` is the amount, in minor units, over exactly that list. */
    private const MONEY = [
        'won_revenue' => ['إيراد المكسوب', 'مجموع قيمة صفقات العملاء المكسوبين', 'won'],
    ];

    /**
     * Ad figures (kind `ad`): numbers over the platform's snapshots and our leads by campaign, ad set and ad, computed by
     * `AdKpis`. They open the campaigns screen, not a lead list, so the "count equals its list" test does not apply to
     * them; `AdKpisTest` pins their own rules (a dash with a reason, never zero; no mixed currency; no summed reach).
     */
    private const ADS = [
        'spend' => ['الإنفاق', 'إنفاق المنصة في الفترة كما قرأناه'],
        'impressions' => ['الظهور', 'مرات ظهور الإعلان كما أبلغت المنصة'],
        'clicks' => ['النقرات', 'النقرات كما أبلغت المنصة'],
        'ctr' => ['نسبة النقر', 'النقرات ÷ الظهور'],
        'cpc' => ['تكلفة النقرة', 'الإنفاق ÷ النقرات'],
        'cpm' => ['تكلفة الألف ظهور', 'الإنفاق ÷ الظهور × ١٠٠٠'],
        'platform_leads' => ['عملاء بحسب المنصة', 'ما تدّعيه المنصة، منفصل عما وصلنا'],
        'leads' => ['عملاء وصلونا', 'عملاء مهتم المنسوبون للحملة أو المجموعة أو الإعلان'],
        'contacted' => ['وصلنا إليهم', 'من وصلنا ممن جرى التواصل معه أو ردّ أو تقدّم في المسار'],
        'qualified' => ['مؤهلون منسوبون', 'من وصلنا ممن بلغ التأهيل'],
        'opportunities' => ['فرص', 'من وصلنا ممن بلغ التأهيل وما زال غير خاسر'],
        'visits' => ['زيارات', 'من وصلنا ممن زار فعلًا أو ما بعده'],
        'reservations' => ['حجوزات', 'من وصلنا ممن له حجز قائم أو ما بعده'],
        'won' => ['مبيعات', 'من وصلنا ممن حالته مكسوب'],
        'lost' => ['خاسرون', 'من وصلنا ممن حالته «خاسر» وسببه مسجّل'],
        'not_reached' => ['تعذّر الوصول', 'من حاول موظف الوصول إليه ولم يُرد بعد'],
        'qualified_rate' => ['نسبة التأهيل', 'المؤهلون ÷ العملاء الذين وصلونا من الإعلان نفسه'],
        'cpl' => ['تكلفة العميل', 'الإنفاق ÷ العملاء الذين وصلونا'],
        'cost_per_qualified' => ['تكلفة المؤهل', 'الإنفاق ÷ المؤهلين المنسوبين'],
        'cost_per_opportunity' => ['تكلفة الفرصة', 'الإنفاق ÷ الفرص المنسوبة'],
        'cost_per_won' => ['تكلفة البيع', 'الإنفاق ÷ المبيعات المنسوبة'],
        'reach' => ['الوصول', 'غير متاح من المنصة؛ لا يُجمع عبر المنصات'],
        'frequency' => ['التكرار', 'غير متاح من المنصة؛ لا يُحسب بمتوسط عبر المنصات'],
        'video_views' => ['مشاهدات الفيديو', 'بتعريف كل منصة؛ لا تُقارن عبر المنصات'],
        'video_completion' => ['إكمال الفيديو', 'نسبة من أكمل المشاهدة بحسب المنصة'],
    ];

    /**
     * Whether a figure may be offered on a link a client opens: a plain count of leads by what became of them, with no person, no
     * money and no detail of how the team works. Every figure is listed here on purpose, true or false; `KpiRegistryTest` fails for one
     * that is not, so a new figure is decided before it can reach a shared report. The link builder reads this from the server.
     *
     * @var array<string,bool>
     */
    public const EXTERNAL_SAFE = [
        'new_today' => true, 'qualified' => true, 'interested' => true, 'hot' => true, 'replied' => true, 'ready' => true, 'not_qualified' => true,
        'attempted' => true, 'reached' => true,
        'contacted' => true, 'visit' => true, 'reservation' => true, 'won' => true,
        'needs_human' => false, 'no_reply' => false, 'high_value' => false, 'stalled' => false, 'awaiting_contact' => false, 'uncontacted' => false,
        'overdue' => false, 'needs_follow_up' => false, 'priority' => false, 'unassigned' => false, 'wrong_fit' => false, 'attention' => false,
        'attention_all' => false, 'reply_waiting' => false, 'due_later_today' => false, 'hot_unassigned' => false, 'no_reply_48h' => false,
        'due_today' => false, 'mine_today' => false, 'needs_review' => false, 'unassessed' => false, 'unreachable' => false, 'message_failed' => false, 'interest_late' => false, 'team_waiting' => false, 'automated' => false, 'queue' => false,
        'unattempted' => false, 'attempted_in_target' => false, 'won_revenue' => false,
        'rep_called' => false, 'rep_whatsapped' => false, 'rep_no_action' => false,
        // Ad figures: what was shown and what it brought are plain counts; anything that is a price or a spend is money.
        'ad_impressions' => true, 'ad_clicks' => true, 'ad_ctr' => true, 'ad_reach' => true, 'ad_frequency' => true, 'ad_platform_leads' => true, 'ad_leads' => true, 'ad_qualified' => true,
        'ad_spend' => false, 'ad_cpc' => false, 'ad_cpm' => false, 'ad_cpl' => false, 'ad_cost_per_qualified' => false,
        // The later steps of the ad funnel and their costs: not offered on a client's link until the owner decides to.
        'ad_contacted' => false, 'ad_opportunities' => false, 'ad_visits' => false, 'ad_reservations' => false, 'ad_won' => false, 'ad_lost' => false, 'ad_not_reached' => false, 'ad_qualified_rate' => false, 'ad_cost_per_opportunity' => false, 'ad_cost_per_won' => false, 'ad_video_views' => false, 'ad_video_completion' => false,
    ];

    /** @return list<array{key:string,kind:string,label:string,formula:string,source:string,href:string,external_safe:?bool}> */
    public static function all(): array
    {
        $out = [];

        foreach (LeadViews::KEYS as $key) {
            [$label, $formula] = self::WORDS[$key] ?? ['', ''];
            $out[] = ['key' => $key, 'kind' => 'lead', 'label' => $label, 'formula' => $formula, 'source' => "LeadCounters::{$key}", 'href' => "/leads?view={$key}"];
        }

        foreach (self::CONTACT as $key => [$label, $formula]) {
            $out[] = ['key' => $key, 'kind' => 'lead', 'label' => $label, 'formula' => $formula, 'source' => "LeadCounters::{$key}", 'href' => "/leads?contact={$key}"];
        }

        foreach (self::STEPS as $key => [$label, $formula]) {
            $out[] = ['key' => $key, 'kind' => 'step', 'label' => $label, 'formula' => $formula, 'source' => "LeadFunnel::stages()[{$key}]", 'href' => "/leads?funnel={$key}"];
        }

        foreach (self::MONEY as $key => [$label, $formula, $step]) {
            $out[] = ['key' => $key, 'kind' => 'money', 'label' => $label, 'formula' => $formula, 'source' => 'LeadFunnel::wonRevenue', 'href' => "/leads?funnel={$step}"];
        }

        foreach (self::ADS as $key => [$label, $formula]) {
            $out[] = ['key' => 'ad_'.$key, 'kind' => 'ad', 'label' => $label, 'formula' => $formula, 'source' => "AdKpis::{$key}", 'href' => '/campaigns'];
        }

        return array_map(fn (array $k) => $k + ['external_safe' => self::EXTERNAL_SAFE[$k['key']] ?? null], $out);
    }

    /**
     * One figure's words and list by its key, for a payload that cannot call the protected endpoint (a shared report).
     * `$kind` says which figure is meant when two share a key: «qualified» is both a list of people qualified now (`lead`)
     * and a funnel step that counts everyone who reached it (`step`); a funnel step must never borrow the list of the other.
     */
    public static function find(string $key, ?string $kind = null): ?array
    {
        foreach (self::all() as $k) {
            if ($k['key'] === $key && ($kind === null || $k['kind'] === $kind)) {
                return $k;
            }
        }

        return null;
    }

    /**
     * Every figure with its definition and today's count, for the viewer's own leads. The count is the length of the list
     * `href` opens (same rule, same timezone, same target).
     *
     * @return list<array<string,mixed>>
     */
    public static function for(User $user): array
    {
        $kpis = self::all();
        $keys = array_column(array_filter($kpis, fn ($k) => $k['kind'] === 'lead'), 'key');
        $keys = array_values($keys);
        $counts = LeadCounters::tally(Lead::query()->visibleTo($user), $keys, LeadCounters::timezoneFor($user), LeadCounters::targetFor($user), (int) $user->id);
        $stages = LeadFunnel::stages();

        return array_map(function (array $k) use ($counts, $stages, $user) {
            if ($k['kind'] === 'lead') {
                return $k + ['count' => $counts[$k['key']]];
            }
            // An ad figure has no lead list; its numbers are per campaign, ad set and ad (AdKpis).
            if ($k['kind'] === 'ad') {
                return $k + ['count' => null];
            }
            $q = Lead::query()->visibleTo($user)->reorder();
            $k['key'] === 'contacted'
                ? $q->whereRaw("(leads.first_contact_at is not null or leads.first_response_at is not null or leads.status <> 'new')")
                : $q->whereRaw($stages[$k['kind'] === 'money' ? 'won' : $k['key']]);

            return $k + ['count' => (clone $q)->count()] + ($k['kind'] === 'money' ? ['value' => LeadFunnel::wonRevenue($q)] : []);
        }, $kpis);
    }
}
