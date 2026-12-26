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
        'reply_waiting' => ['ردّ ينتظرنا', 'العميل كتب أخيرًا ولم يُجَب'],
        'due_later_today' => ['متابعة لاحقًا اليوم', 'موعد متابعته بين الآن ونهاية اليوم'],
        'hot_unassigned' => ['ساخن بلا مسؤول', 'ساخن ولا مالك له'],
        'no_reply_48h' => ['بلا رد ٤٨ ساعة', 'كتبنا ولم يرد ومضى يومان'],
        'due_today' => ['متابعة اليوم', 'موعد متابعته حتى نهاية اليوم'],
        'mine_today' => ['لي اليوم', 'متابعتي اليوم أو ينتظر تواصلي'],
        'not_qualified' => ['غير مؤهل', 'مفتوح وقيل عنه غير مؤهل بسبب'],
        'needs_review' => ['يحتاج مراجعة', 'القواعد لم تحسم تأهيله'],
        'unassessed' => ['لم يُقيَّم', 'مفتوح ولم يُحكم عليه بعد'],
        'unreachable' => ['تعذّر الوصول', 'مرّ كل تسلسل التواصل ولم يجب أحد'],
        'ready' => ['جاهز للإجراء', 'جاهز لزيارة أو حجز'],
        'message_failed' => ['فشلت رسائلهم', 'مفتوح وفشلت له رسالة خلال آخر ٧ أيام'],
    ];

    /** contact-coverage rules, opened with `contact=` */
    private const CONTACT = [
        'attempted' => ['حاولنا الوصول', 'حاول شخص الوصول إليه مرة على الأقل'],
        'unattempted' => ['بلا محاولة', 'لم يحاول أحد الوصول إليه'],
        'reached' => ['وصلنا إليه', 'وصل إليه شخص فعلًا أو ردّ العميل'],
        'attempted_in_target' => ['محاولة ضمن الهدف', 'أول محاولة جاءت ضمن هدف أول تواصل'],
    ];

    /** @return list<array{key:string,label:string,formula:string,source:string,href:string}> */
    public static function all(): array
    {
        $out = [];

        foreach (LeadViews::KEYS as $key) {
            [$label, $formula] = self::WORDS[$key] ?? ['', ''];
            $out[] = ['key' => $key, 'label' => $label, 'formula' => $formula, 'source' => "LeadCounters::{$key}", 'href' => "/leads?view={$key}"];
        }

        foreach (self::CONTACT as $key => [$label, $formula]) {
            $out[] = ['key' => $key, 'label' => $label, 'formula' => $formula, 'source' => "LeadCounters::{$key}", 'href' => "/leads?contact={$key}"];
        }

        return $out;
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
        $keys = array_column($kpis, 'key');
        $counts = LeadCounters::tally(Lead::query()->visibleTo($user), $keys, LeadCounters::timezoneFor($user), LeadCounters::targetFor($user), (int) $user->id);

        return array_map(fn (array $k) => $k + ['count' => $counts[$k['key']]], $kpis);
    }
}
