<?php

namespace App\Domain\Tracking\Forms;

use App\Models\CustomField;
use App\Models\LandingForm;
use App\Models\LandingFormVersion;
use App\Models\Lead;
use App\Support\WorkspaceDay;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What the answers say, for any business: no field is known in advance. Every custom field a form's leads carry is read as
 * it is — a choice, a yes/no, a number, free words — and answered with how many answered it, which answers came with leads that
 * were qualified or won, and which spellings were folded into one. The originals are kept: a group shows what people really wrote.
 *
 * Free words (many different answers) are never listed — they can hold a name or a number — only how many filled them in.
 * Everything is the leads of THIS form in THIS period and THIS workspace (the tenant scope on Lead and CustomFieldValue).
 */
class FormAnswerAnalytics
{
    /** More distinct answers than this and a field is free text: counted, never listed. */
    private const MAX_CHOICES = 12;

    /** Fewer leads than this behind an answer and it is not named best or worst: a rate from two people is not a finding. */
    private const MIN_FOR_VERDICT = 3;

    /** A group smaller than this shows no rate and no average in `quality`: five people are a handful, not a measure (and one is identifiable). */
    public const MIN_GROUP = 5;

    /**
     * The people behind one answer, by the very cohort and folding the count uses: this form's unique leads of the period, the
     * answers of one field that fold to `$answer`, or (for a number) the ones inside a band `lo..hi`. A number and the list it opens
     * cannot differ. A field or form of another workspace matches nothing (the tenant scope on every model here).
     *
     * @return list<int>
     */
    public static function leadIds(LandingForm $form, string $fieldKey, string $answer, ?string $from, ?string $to): array
    {
        $field = CustomField::query()->where('is_active', true)->where('key', $fieldKey)->first();

        if ($field === null) {
            return [];
        }

        $ids = Lead::query()->where('landing_form_id', $form->id)->whereNull('merged_into_id')
            ->when($from, fn ($q) => $q->where('leads.created_at', '>=', WorkspaceDay::startOf((string) $from)))
            ->when($to, fn ($q) => $q->where('leads.created_at', '<=', WorkspaceDay::endOf((string) $to)))->pluck('leads.id');
        $rows = $ids->isEmpty() ? collect() : DB::table('custom_field_values')->whereIn('lead_id', $ids)->where('custom_field_id', $field->id)
            ->whereNotNull('value')->where('value', '!=', '')->get(['lead_id', 'value']);

        if ($field->type === 'number' && preg_match('/^(-?\d+(?:\.\d+)?)\.\.(-?\d+(?:\.\d+)?)$/', $answer, $m) === 1) {
            return $rows->filter(fn ($r) => is_numeric($r->value) && (float) $r->value >= (float) $m[1] && (float) $r->value <= (float) $m[2])->pluck('lead_id')->map(fn ($v) => (int) $v)->values()->all();
        }

        return $rows->filter(fn ($r) => self::fold((string) $r->value) === $answer)->pluck('lead_id')->map(fn ($v) => (int) $v)->values()->all();
    }

    /**
     * A number question (a budget, a count of rooms) read in up to four bands of the same size of people, each with its range, so
     * "who can pay what" is a reading and not a column of different numbers. Nothing is invented: the edges are the answers' own.
     *
     * @param  Collection<int,object>  $rows
     * @return list<array<string,mixed>>
     */
    private function bands($rows, $outcome): array
    {
        $vals = $rows->filter(fn ($r) => is_numeric($r->value))->map(fn ($r) => ['v' => (float) $r->value, 'lead' => $r->lead_id])->sortBy('v')->values();

        if ($vals->count() < 4) {
            return [];
        }

        $edges = collect([0, 0.25, 0.5, 0.75, 1])->map(fn ($q) => $vals[(int) floor($q * ($vals->count() - 1))]['v'])->unique()->values();

        if ($edges->count() < 2) {
            return [];
        }

        $fmt = fn (float $v) => rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');
        $bands = [];

        for ($i = 0; $i < $edges->count() - 1; $i++) {
            $lo = $edges[$i];
            $hi = $edges[$i + 1];
            $last = $i === $edges->count() - 2;
            $in = $vals->filter(fn ($x) => $x['v'] >= $lo && ($last ? $x['v'] <= $hi : $x['v'] < $hi));
            // The list is asked with an inclusive range, so a shared edge belongs to the band that ends there only when it is the last.
            $upper = $last ? $hi : (float) ($vals->filter(fn ($x) => $x['v'] < $hi)->max('v') ?? $lo);
            $n = $in->count();
            $q = $in->filter(fn ($x) => $outcome[$x['lead']]?->qualified_at ?? null)->count();
            $w = $in->filter(fn ($x) => $outcome[$x['lead']]?->won_at ?? null)->count();
            $bands[] = ['ref' => $fmt($lo).'..'.$fmt($upper), 'from' => $lo, 'to' => $upper, 'n' => $n, 'qualified' => $q, 'won' => $w,
                'qualified_rate' => $n > 0 ? round($q / $n * 100, 1) : null, 'won_rate' => $n > 0 ? round($w / $n * 100, 1) : null];
        }

        return $bands;
    }

    /**
     * One form's answers, kept apart by the version the customer saw: a question that was reworded, added or removed in a later version is
     * never counted into an earlier one. The base of a version is the customers who submitted through it in the period; a version nobody
     * submitted through has no rate (null, shown as a dash). Answers from before versions were recorded are their own group, without a base.
     *
     * @return array{versions:list<array<string,mixed>>,unversioned:list<array<string,mixed>>}
     */
    public function byVersion(LandingForm $form, Carbon $from, Carbon $to): array
    {
        $versions = LandingFormVersion::query()->where('landing_form_id', $form->id)->orderBy('version')->get();
        $bases = DB::table('lead_source_events')->whereIn('form_version_id', $versions->pluck('id'))->whereBetween('received_at', [$from, $to])
            ->whereNotNull('lead_id')->selectRaw('form_version_id, count(distinct lead_id) as n')->groupBy('form_version_id')->pluck('n', 'form_version_id');

        $answers = DB::table('custom_field_values as v')->join('leads as l', 'l.id', '=', 'v.lead_id')
            ->where('v.form_ref', $form->uuid)->whereNotNull('v.value')->where('v.value', '!=', '')->whereBetween('l.created_at', [$from, $to])
            ->selectRaw('v.form_version_id, v.custom_field_id, max(v.question) as question, count(distinct v.lead_id) as n')->groupBy('v.form_version_id', 'v.custom_field_id')->get();

        $keys = CustomField::query()->pluck('key', 'id');
        $rows = fn ($group, ?int $base) => $group->map(fn ($a) => [
            'key' => $keys[$a->custom_field_id] ?? null, 'question' => $a->question, 'answered' => (int) $a->n,
            'rate' => $base !== null && $base > 0 ? round($a->n / $base * 100, 1) : null,
        ])->sortBy('key')->values()->all();

        return [
            'versions' => $versions->map(function (LandingFormVersion $v) use ($answers, $bases, $rows) {
                $base = isset($bases[$v->id]) ? (int) $bases[$v->id] : 0;

                return ['id' => $v->uuid, 'version' => $v->version, 'leads' => $base, 'questions' => $rows($answers->where('form_version_id', $v->id), $base)];
            })->all(),
            'unversioned' => $rows($answers->whereNull('form_version_id'), null),
        ];
    }

    /** @return array<string,mixed> */
    public function for(LandingForm $form, Carbon $from, Carbon $to): array
    {
        $leads = Lead::query()->where('landing_form_id', $form->id)->whereBetween('leads.created_at', [$from, $to]);
        $received = (clone $leads)->count();
        $unique = (clone $leads)->whereNull('merged_into_id')->count();
        $ids = (clone $leads)->whereNull('merged_into_id')->pluck('leads.id');

        $outcome = Lead::query()->whereIn('id', $ids)->get(['id', 'qualified_at', 'won_at', 'platform', 'score'])->keyBy('id');

        $fields = CustomField::query()->where('is_active', true)->orderBy('sort_order')->get();
        $values = $ids->isEmpty() ? collect() : DB::table('custom_field_values')->whereIn('lead_id', $ids)->whereIn('custom_field_id', $fields->pluck('id'))
            ->whereNotNull('value')->where('value', '!=', '')->get(['custom_field_id', 'lead_id', 'value'])->groupBy('custom_field_id');

        // The list a number opens takes the workspace's calendar days, so the days are read in its zone, not in UTC.
        $day = fn (Carbon $at): string => $at->copy()->setTimezone(WorkspaceDay::zone())->toDateString();
        $out = [];

        foreach ($fields as $field) {
            $rows = $values->get($field->id, collect());
            $out[] = $this->field($field, $rows, $outcome, $unique, ['form' => $form->uuid, 'from' => $day($from), 'to' => $day($to)]);
        }

        $answered = collect($out)->pluck('answered_rate')->filter(fn ($v) => $v !== null);

        return [
            'totals' => [
                'received' => $received,
                'unique' => $unique,
                'repeats' => max(0, $received - $unique),
                'repeat_rate' => $received > 0 ? round(max(0, $received - $unique) / $received * 100, 1) : null,
                'completeness' => $answered->isEmpty() ? null : round($answered->avg(), 1),
            ],
            'fields' => $out,
            'platforms' => $this->platforms($outcome),
        ];
    }

    /**
     * Every form of the workspace side by side: how many came, how many were really new, how many were qualified and won, how
     * complete the answers are, and the same split by platform and by campaign — one reading, any business.
     *
     * @return array<string,mixed>
     */
    public function compare(Carbon $from, Carbon $to): array
    {
        $rows = [];

        foreach (LandingForm::query()->orderBy('name')->get() as $form) {
            $leads = Lead::query()->where('landing_form_id', $form->id)->whereBetween('leads.created_at', [$from, $to])->get(['id', 'platform', 'campaign_name', 'qualified_at', 'won_at', 'merged_into_id']);

            if ($leads->isEmpty()) {
                continue;
            }

            $unique = $leads->whereNull('merged_into_id');
            $detail = $this->for($form, $from, $to);
            $rate = fn ($set, string $col) => $set->count() > 0 ? round($set->whereNotNull($col)->count() / $set->count() * 100, 1) : null;
            $split = fn (string $by) => $unique->groupBy(fn ($l) => $l->{$by} ?: null)->map(fn ($g, $k) => ['key' => $k === '' ? null : $k, 'leads' => $g->count(), 'qualified_rate' => $rate($g, 'qualified_at'), 'won_rate' => $rate($g, 'won_at')])->sortByDesc('leads')->values()->all();

            $rows[] = [
                'id' => $form->uuid, 'name' => $form->name,
                'received' => $detail['totals']['received'], 'unique' => $detail['totals']['unique'], 'repeat_rate' => $detail['totals']['repeat_rate'], 'completeness' => $detail['totals']['completeness'],
                'qualified_rate' => $rate($unique, 'qualified_at'), 'won_rate' => $rate($unique, 'won_at'),
                'platforms' => $split('platform'), 'campaigns' => array_slice($split('campaign_name'), 0, 8),
            ];
        }

        usort($rows, fn ($a, $b) => $b['unique'] <=> $a['unique']);

        return ['forms' => $rows];
    }

    /** @return array<string,mixed> */
    /** @param array{form:string,from:string,to:string} $scope */
    private function field(CustomField $field, $rows, $outcome, int $unique, array $scope = []): array
    {
        $groups = [];

        foreach ($rows as $row) {
            $key = self::fold((string) $row->value);
            $lead = $outcome[$row->lead_id] ?? null;
            $groups[$key] ??= ['originals' => [], 'n' => 0, 'qualified' => 0, 'won' => 0, 'score_sum' => 0, 'scored' => 0];
            $groups[$key]['originals'][trim((string) $row->value)] = ($groups[$key]['originals'][trim((string) $row->value)] ?? 0) + 1;
            $groups[$key]['n']++;
            $groups[$key]['qualified'] += $lead?->qualified_at ? 1 : 0;
            $groups[$key]['won'] += $lead?->won_at ? 1 : 0;

            // `leads.score` is never null: 0 is the default of a lead nobody has scored, so it is left out of the average, not averaged in.
            if ((int) ($lead?->score ?? 0) > 0) {
                $groups[$key]['score_sum'] += (int) $lead->score;
                $groups[$key]['scored']++;
            }
        }

        $answered = $rows->count();
        $free = in_array($field->type, ['number', 'date'], true) || ($field->type === 'text' && count($groups) > self::MAX_CHOICES);

        $shaped = [];

        if (! $free) {
            uasort($groups, fn ($a, $b) => $b['n'] <=> $a['n']);

            foreach (array_slice($groups, 0, self::MAX_CHOICES, true) as $g) {
                arsort($g['originals']);
                $shaped[] = [
                    'ref' => self::fold((string) array_key_first($g['originals'])),
                    'answer' => (string) array_key_first($g['originals']),
                    'originals' => array_map(fn ($text, $n) => ['text' => (string) $text, 'n' => $n], array_keys($g['originals']), array_values($g['originals'])),
                    'n' => $g['n'],
                    'share' => $answered > 0 ? round($g['n'] / $answered * 100, 1) : null,
                    'qualified' => $g['qualified'], 'won' => $g['won'],
                    'qualified_rate' => round($g['qualified'] / $g['n'] * 100, 1),
                    'won_rate' => round($g['won'] / $g['n'] * 100, 1),
                    // The list this number opens (`/leads?landing_form&cfx[key][]`): the same form, window and unmerged leads, and every spelling
                    // folded into this answer, matched exactly on the trimmed lower-cased value, for every field type.
                    'href' => $scope !== []
                        ? '/leads?'.http_build_query(['landing_form' => $scope['form'], 'date_from' => $scope['from'], 'date_to' => $scope['to'], 'cfx' => [$field->key => array_keys($g['originals'])]])
                        : null,
                    // The same group read for decisions: nothing is shown for a group under MIN_GROUP (null, drawn as a dash), and a lead
                    // with no score is left out of the average rather than counted as zero.
                    'quality' => $g['n'] < self::MIN_GROUP
                        ? ['suppressed' => true, 'avg_score' => null, 'qualified_rate' => null, 'won_rate' => null]
                        : ['suppressed' => false, 'avg_score' => $g['scored'] > 0 ? round($g['score_sum'] / $g['scored'], 1) : null, 'qualified_rate' => round($g['qualified'] / $g['n'] * 100, 1), 'won_rate' => round($g['won'] / $g['n'] * 100, 1)],
                ];
            }
        }

        $judged = collect($shaped)->filter(fn ($g) => $g['n'] >= self::MIN_FOR_VERDICT);

        return [
            'key' => $field->key, 'label' => $field->label, 'type' => $field->type,
            'answered' => $answered, 'blank' => max(0, $unique - $answered),
            'answered_rate' => $unique > 0 ? round($answered / $unique * 100, 1) : null,
            'distinct' => count($groups),
            'free_text' => $free,
            'answers' => $shaped,
            // A number question: its bands, each with the range its list is asked by. Empty for every other kind.
            'bands' => $field->type === 'number' ? $this->bands($rows, $outcome) : [],
            'best' => $judged->count() > 1 ? $judged->sortBy([['qualified_rate', 'desc'], ['won_rate', 'desc']])->first()['answer'] ?? null : null,
        ];
    }

    /** Where this form's leads came from and how they went, so the same form can be read against another platform. @return list<array<string,mixed>> */
    private function platforms($outcome): array
    {
        return $outcome->groupBy(fn ($l) => $l->platform ?: 'unknown')->map(fn ($g, $platform) => [
            'platform' => $platform, 'leads' => $g->count(),
            'qualified_rate' => round($g->filter(fn ($l) => $l->qualified_at)->count() / $g->count() * 100, 1),
            'won_rate' => round($g->filter(fn ($l) => $l->won_at)->count() / $g->count() * 100, 1),
        ])->sortByDesc('leads')->values()->all();
    }

    /** One spelling of an answer: case, spaces, Arabic-Indic digits, diacritics and the alef/ya/ta-marbuta variants folded. */
    public static function fold(string $answer): string
    {
        $s = mb_strtolower(trim($answer));
        $s = strtr($s, ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ى' => 'ي', 'ة' => 'ه', 'ـ' => '']);
        $s = preg_replace('/[\x{064B}-\x{065F}]/u', '', $s) ?? $s;

        return preg_replace('/\s+/u', ' ', $s) ?? $s;
    }
}
