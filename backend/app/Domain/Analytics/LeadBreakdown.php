<?php

namespace App\Domain\Analytics;

use App\Domain\Leads\LeadCounters;
use App\Models\CustomField;
use App\Models\Lead;
use App\Models\User;
use App\Services\Leads\LeadQueryBuilder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One dynamic breakdown for any lead dimension: how many leads carry each value of a column or of a workspace's own selectable
 * field (a form answer), inside the same filters the leads list takes. The rows are counted from the list's own query
 * (`LeadQueryBuilder`, visibility included), and every row's `href` is the list with the same filters plus that value, so a row and
 * the list it opens cannot differ. Leads with no value are one row with no link: the list has no way to ask for "none", and a number
 * that opens a different list is the thing this engine exists to prevent. Nothing here reads a name, a phone or an email.
 */
final class LeadBreakdown
{
    /** The columns a breakdown can be cut by; each is a filter the list already understands. */
    public const COLUMNS = ['platform' => 'platform[]', 'status' => 'status[]', 'source' => 'source', 'interest_level' => 'interest_level[]', 'temperature' => 'temperature[]', 'preferred_channel' => 'preferred_channel[]', 'campaign_name' => 'campaign_name', 'qualification_status' => 'qualification_status[]',
        // What the buyer told the form: columns the lead already carries, each with an exact-match list filter of the same name.
        'purchase_purpose' => 'purchase_purpose[]', 'payment_method' => 'payment_method[]', 'purchase_timeline' => 'purchase_timeline[]', 'bedrooms' => 'bedrooms[]'];

    /**
     * Dimensions whose value is a record of the workspace (a person, an ad) shown by its name, and opened by its uuid. Only the
     * workspace's own screen gets them: a link a client opens carries counts, never a colleague's name.
     */
    public const NAMED = ['owner' => ['table' => 'users', 'on' => 'assigned_to', 'param' => 'assigned_to'], 'ad' => ['table' => 'ads', 'on' => 'ad_ref_id', 'param' => 'ad_ref']];

    /**
     * Budget bands, in the workspace's currency (the upper end of what the buyer said, else the lower end). One definition for
     * the breakdown and for the list filter it opens, so a band's count is the length of its list.
     */
    public const BUDGET_BANDS = ['lt_500k' => [null, 500_000], '500k_1m' => [500_000, 1_000_000], '1m_2m' => [1_000_000, 2_000_000], '2m_5m' => [2_000_000, 5_000_000], 'gte_5m' => [5_000_000, null]];

    /** The band of a lead as SQL: a key from BUDGET_BANDS, or null when no budget was given. */
    public static function budgetBandSql(): string
    {
        $amount = 'coalesce(leads.budget_max, leads.budget_min)';
        $cases = [];

        foreach (self::BUDGET_BANDS as $key => [$from, $to]) {
            $cases[] = 'when '.implode(' and ', array_filter([$from !== null ? "{$amount} >= {$from}" : null, $to !== null ? "{$amount} < {$to}" : null]))." then '{$key}'";
        }

        return "(case when {$amount} is null then null ".implode(' ', $cases).' end)';
    }

    /** What a rep did to reach the lead, as recorded in the activity log (not what the customer said they prefer). */
    public const CONTACT_METHODS = ['called', 'whatsapp_sent', 'whatsapp_clicked', 'email_sent'];

    /** The lead's first recorded human contact, as SQL: a key from CONTACT_METHODS, or null when nobody has reached out. */
    public static function contactMethodSql(): string
    {
        $types = "'".implode("','", self::CONTACT_METHODS)."'";

        return "(select a.type from lead_activities a where a.tenant_id = leads.tenant_id and a.lead_id = leads.id and a.user_id is not null and a.type in ({$types}) order by a.created_at asc, a.id asc limit 1)";
    }

    /**
     * What the person who worked the lead last came to, and by which channel: the newest attempt (a person's call, WhatsApp or
     * email, never an automatic message) of the lead. One expression for the breakdown and for the list filter it opens, so a
     * row's count is the length of its list. Leads nobody has tried have no value.
     */
    public const ATTEMPT_KEYS = ['attempt_result' => 'attempt_result[]', 'attempt_channel' => 'attempt_channel[]'];

    public static function attemptSql(string $dimension): string
    {
        $pick = $dimension === 'attempt_channel'
            ? "case la.type when 'called' then 'call' when 'no_answer' then 'call' when 'whatsapp_clicked' then 'whatsapp' when 'whatsapp_sent' then 'whatsapp' when 'email_sent' then 'email' else 'other' end"
            : 'la.attempt_outcome';

        return "(select {$pick} from lead_activities la where la.lead_id = leads.id and la.tenant_id = leads.tenant_id and la.attempt_outcome is not null order by la.created_at desc, la.id desc limit 1)";
    }

    /**
     * Where a lead is, as the lead row records it (country is ISO-3166 alpha-2, region and city are text, all nullable), with how the
     * place was learned and how fine it is. They are offered only once the columns exist, so the engine never asks for what is not there.
     */
    public const GEO = ['country' => 'country[]', 'region' => 'region[]', 'city' => 'city[]', 'geo_source' => 'geo_source[]', 'geo_precision' => 'geo_precision[]'];

    /** @return array<string,string> the geo dimensions this database can answer */
    public static function geo(): array
    {
        // The table is read once per process, not once per column on every call: the breakdown stays inside its query budget.
        $columns = once(fn () => Schema::getColumnListing('leads'));

        return array_filter(self::GEO, fn (string $c) => in_array($c, $columns, true), ARRAY_FILTER_USE_KEY);
    }

    /** Field types that are a choice among fixed values: the only ones whose list filter is an exact match. */
    private const CHOICE_TYPES_EXCLUDED = ['text', 'boolean', 'number', 'date'];

    /** A group smaller than this is never shown to a reader outside the workspace: a handful of people in one city is a person. */
    public const HIDE_BELOW = 5;

    private const LIMIT = 50;

    /** The key a hidden remainder carries: groups under the threshold, folded together with no link and no name. */
    public const OTHER = '__other';

    /** Columns shown in a cross-tab: a grid that fits one screen. */
    private const COLS = 8;

    public function __construct(private LeadQueryBuilder $queries) {}

    /**
     * The dimensions a workspace can cut by now: the fixed columns and its own choice fields.
     *
     * @return list<array{key:string,label:string|null,kind:string}>
     */
    public function dimensions(): array
    {
        $fields = CustomField::query()->where('is_active', true)->whereNotIn('type', self::CHOICE_TYPES_EXCLUDED)->orderBy('sort_order')->get(['key', 'label']);

        return array_merge(
            array_map(fn (string $c) => ['key' => $c, 'label' => null, 'kind' => 'column'], [...array_keys(self::COLUMNS), 'contact_method', 'budget', ...array_keys(self::ATTEMPT_KEYS), ...array_keys(self::geo()), 'rep_action']),
            array_map(fn (string $c) => ['key' => $c, 'label' => null, 'kind' => 'record'], array_keys(self::NAMED)),
            $fields->map(fn (CustomField $f) => ['key' => 'cf:'.$f->key, 'label' => $f->label, 'kind' => 'field'])->all(),
        );
    }

    /** @return array{dimension:string,total:int,rows:list<array{value:?string,count:int,share:?float,href:?string}>}|null null when the dimension is not one of them */
    public function for(Request $request, User $user, string $dimension): ?array
    {
        $out = $this->cut($this->queries->build($request, $user), $dimension, $this->carried($request));

        return $out === null || ! $request->boolean('compare') ? $out : $this->withPrevious($out, $request, $user, $dimension);
    }

    /**
     * The same cut over the window just before this one, of equal length, so a row can say what it was. The `previous` key exists
     * only when a comparison was asked for and the window has a start (no range is "everything", which has no before). A row is
     * `null` when the earlier window held no leads at all (unknown, never a fall to zero); when it did, a value it did not have is a
     * real 0 and its change is simply not computable. The number is the length of the same list, one window earlier.
     *
     * @param  array<string,mixed>  $out
     * @return array<string,mixed>
     */
    private function withPrevious(array $out, Request $request, User $user, string $dimension): array
    {
        if (! $request->filled('date_from')) {
            return $out;
        }

        $from = Carbon::parse($request->input('date_from'))->startOfDay();
        $to = $request->filled('date_to') ? Carbon::parse($request->input('date_to'))->endOfDay() : now();
        $days = max(1, (int) $from->diffInDays($to) + 1);
        $before = $request->duplicate(array_merge($request->query(), ['date_from' => $from->copy()->subDays($days)->toDateString(), 'date_to' => $from->copy()->subDay()->toDateString()]));
        $earlier = $this->cut($this->queries->build($before, $user), $dimension, null);
        $had = $earlier !== null && $earlier['total'] > 0;
        $byValue = collect($earlier['rows'] ?? [])->mapWithKeys(fn (array $r) => [(string) ($r['value'] ?? "\0none") => $r['count']]);

        $out['previous_total'] = $had ? $earlier['total'] : null;
        $out['rows'] = array_map(fn (array $r) => $r + ['previous' => $had ? (int) ($byValue[(string) ($r['value'] ?? "\0none")] ?? 0) : null], $out['rows']);

        return $out;
    }

    /**
     * The same cut over any lead query (a shared report's own leads, its previous period). `$carry` is what each row's list
     * link keeps; `null` means no links at all (a reader outside the workspace is given counts, never a list).
     *
     * @param  Builder<Lead>  $query
     * @param  array<string,mixed>|null  $carry
     * @return array{dimension:string,total:int,rows:list<array{value:?string,count:int,share:?float,href:?string}>}|null
     */
    public function cut($query, string $dimension, ?array $carry, ?int $hideBelow = null): ?array
    {
        $query = (clone $query)->reorder();

        if ($dimension === 'rep_action') {
            return $this->repAction($query, $carry);
        }

        if ($dimension === 'contact_method') {
            $method = self::contactMethodSql();
            $rows = (clone $query)->toBase()->selectRaw("{$method} as value, count(*) as n")->groupBy(DB::raw($method))->orderByDesc('n')->limit(self::LIMIT)->get();
            $param = 'contact_method[]';
        } elseif (isset(self::geo()[$dimension])) {
            $column = 'leads.'.$dimension;
            $rows = (clone $query)->toBase()->selectRaw("{$column} as value, count(*) as n")->groupBy($column)->orderByDesc('n')->limit(self::LIMIT)->get();
            $param = self::geo()[$dimension];
        } elseif ($dimension === 'budget') {
            $band = self::budgetBandSql();
            $rows = (clone $query)->toBase()->selectRaw("{$band} as value, count(*) as n")->groupBy(DB::raw($band))->orderByDesc('n')->limit(self::LIMIT)->get();
            $param = 'budget_band[]';
        } elseif (isset(self::ATTEMPT_KEYS[$dimension])) {
            $expr = self::attemptSql($dimension);
            $rows = (clone $query)->toBase()->selectRaw("{$expr} as value, count(*) as n")->groupBy(DB::raw($expr))->orderByDesc('n')->limit(self::LIMIT)->get();
            $param = self::ATTEMPT_KEYS[$dimension];
        } elseif (isset(self::COLUMNS[$dimension])) {
            $column = 'leads.'.$dimension;
            $rows = (clone $query)->toBase()->selectRaw("{$column} as value, count(*) as n")->groupBy($column)->orderByDesc('n')->limit(self::LIMIT)->get();
            $param = self::COLUMNS[$dimension];
        } elseif (isset(self::NAMED[$dimension])) {
            // A reader outside the workspace (no links) never gets a person's or an ad's name.
            if ($carry === null) {
                return null;
            }

            ['table' => $table, 'on' => $on, 'param' => $param] = self::NAMED[$dimension];
            // The join carries the tenant itself: a query built on toBase() has no global scope to do it.
            $rows = (clone $query)->toBase()
                ->leftJoin("{$table} as rec", fn ($j) => $j->on('rec.id', '=', "leads.{$on}")->on('rec.tenant_id', '=', 'leads.tenant_id'))
                ->selectRaw('rec.uuid as value, max(rec.name) as label, count(*) as n')->groupBy('rec.uuid')->orderByDesc('n')->limit(self::LIMIT)->get();
        } elseif (str_starts_with($dimension, 'cf:')) {
            $field = CustomField::query()->where('is_active', true)->whereNotIn('type', self::CHOICE_TYPES_EXCLUDED)->where('key', substr($dimension, 3))->first();

            if ($field === null) {
                return null;
            }

            $rows = (clone $query)->toBase()
                ->leftJoin('custom_field_values as cfv', fn ($j) => $j->on('cfv.lead_id', '=', 'leads.id')->on('cfv.tenant_id', '=', 'leads.tenant_id')->where('cfv.custom_field_id', $field->id))
                ->selectRaw('lower(cfv.value) as value, count(*) as n')->groupBy(DB::raw('lower(cfv.value)'))->orderByDesc('n')->limit(self::LIMIT)->get();
            $param = 'cf['.$field->key.'][]';
        } else {
            return null;
        }

        $total = (int) $rows->sum('n');

        if ($hideBelow !== null) {
            $rows = $this->withoutSmallGroups($rows, $hideBelow);
        }

        return [
            'dimension' => $dimension,
            'total' => $total,
            'rows' => $rows->map(function (object $r) use ($total, $param, $carry) {
                $value = $r->value instanceof \BackedEnum ? $r->value->value : ($r->value === null || $r->value === '' ? null : (string) $r->value);

                return [
                    'value' => $value,
                    'label' => isset($r->label) && $value !== null ? (string) $r->label : null,
                    'count' => $r->n === null ? null : (int) $r->n,
                    'share' => $total > 0 && $r->n !== null ? round($r->n / $total * 100, 1) : null,
                    'href' => $value === null || $value === self::OTHER || $carry === null ? null : '/leads?'.http_build_query([$param => $value] + $carry, '', '&', PHP_QUERY_RFC3986),
                ];
            })->values()->all(),
        ];
    }

    /**
     * What the team did on each lead, read from the activity log. A lead counts once per action type, so the rows may overlap and
     * `total` is the number of leads, not the sum of rows. Each row opens `/leads?view=<rule>`, the same rule that counted it.
     *
     * @param  Builder<Lead>  $query
     * @param  array<string,mixed>|null  $carry
     */
    private function repAction($query, ?array $carry): array
    {
        $views = ['called' => 'rep_called', 'whatsapp_sent' => 'rep_whatsapped', 'none' => 'rep_no_action'];
        $sql = LeadCounters::sql('UTC');
        $total = (clone $query)->toBase()->count();

        return [
            'dimension' => 'rep_action',
            'total' => $total,
            'rows' => collect($views)->map(function (string $rule, string $value) use ($query, $sql, $total, $carry) {
                $n = (clone $query)->toBase()->whereRaw($sql[$rule])->count();

                return [
                    'value' => $value,
                    'count' => $n,
                    'share' => $total > 0 ? round($n / $total * 100, 1) : null,
                    'href' => $carry === null ? null : '/leads?'.http_build_query(['view' => $rule] + $carry, '', '&', PHP_QUERY_RFC3986),
                ];
            })->values()->all(),
        ];
    }

    /**
     * Two fixed columns at once (a cross-tab): how many leads carry each pair of values, inside the list's own filters. Every
     * cell's `href` is the list with both values, so a cell is the length of the list it opens. Only the fixed columns (no
     * join, so nothing can widen the set); the columns of the grid are the `COLS` most common values of `$by`, and a lead
     * whose value falls outside the shown ones is counted in `outside`, never dropped. A missing value is a row or column with no link.
     *
     * @return array{dimension:string,by:string,total:int,outside:int,rows:list<?string>,cols:list<?string>,cells:list<array{row:?string,col:?string,count:int,href:?string}>}|null
     */
    public function cross(Request $request, User $user, string $dimension, string $by, ?int $hideBelow = null): ?array
    {
        if (! $this->crossable($dimension) || ! $this->crossable($by) || $dimension === $by) {
            return null;
        }

        $query = $this->queries->build($request, $user)->reorder();
        $carry = $this->carried($request);
        [$a, $b] = [self::crossSql($dimension), self::crossSql($by)];
        $text = fn ($v) => $v instanceof \BackedEnum ? $v->value : ($v === null || $v === '' ? null : (string) $v);

        $cols = (clone $query)->toBase()->selectRaw("{$b} as value, count(*) as n")->groupBy(DB::raw($b))->orderByDesc('n')->limit(self::COLS)->get()->map(fn ($r) => $text($r->value))->all();
        $pairs = (clone $query)->toBase()->selectRaw("{$a} as a, {$b} as b, count(*) as n")->groupBy(DB::raw($a), DB::raw($b))->get();
        $total = (int) $pairs->sum('n');
        $shown = $pairs->filter(fn ($r) => in_array($text($r->b), $cols, true));
        $rows = $shown->groupBy(fn ($r) => (string) $text($r->a))->map(fn ($g) => $g->sum('n'))->sortDesc()->keys()->take(self::LIMIT)->map(fn ($k) => $k === '' ? null : (string) $k)->values()->all();

        $cells = $shown->filter(fn ($r) => in_array($text($r->a), $rows, true))->map(function ($r) use ($text, $carry, $dimension, $by) {
            [$row, $col] = [$text($r->a), $text($r->b)];

            return [
                'row' => $row, 'col' => $col, 'count' => (int) $r->n,
                'href' => $row === null || $col === null ? null : '/leads?'.http_build_query([self::crossParam($dimension) => $row, self::crossParam($by) => $col] + $carry, '', '&', PHP_QUERY_RFC3986),
            ];
        })->values()->all();

        if ($hideBelow !== null) {
            // A reader outside the workspace: no cell, row or column under the threshold, and what is left over is withheld if it is small
            // (the total minus what is shown must not single a small group out). Links are never given outside.
            $rowTotal = collect($cells)->groupBy('row')->map(fn ($g) => (int) $g->sum('count'));
            $colTotal = collect($cells)->groupBy('col')->map(fn ($g) => (int) $g->sum('count'));
            $cells = array_values(array_filter($cells, fn ($c) => $c['count'] >= $hideBelow && ($rowTotal[(string) $c['row']] ?? 0) >= $hideBelow && ($colTotal[(string) $c['col']] ?? 0) >= $hideBelow));
            $cells = array_map(fn ($c) => ['href' => null] + $c, $cells);
            $rows = array_values(array_filter($rows, fn ($r) => collect($cells)->contains(fn ($c) => $c['row'] === $r)));
            $cols = array_values(array_filter($cols, fn ($c2) => collect($cells)->contains(fn ($c) => $c['col'] === $c2)));
            $outside = $total - (int) array_sum(array_column($cells, 'count'));

            return ['dimension' => $dimension, 'by' => $by, 'total' => $total, 'outside' => $outside >= $hideBelow ? $outside : null, 'rows' => $rows, 'cols' => $cols, 'cells' => $cells];
        }

        return ['dimension' => $dimension, 'by' => $by, 'total' => $total, 'outside' => $total - (int) array_sum(array_column($cells, 'count')), 'rows' => $rows, 'cols' => $cols, 'cells' => $cells];
    }

    /** A fixed column or one of the attempt dimensions: each has a list filter and a plain SQL expression, so a grid cell is a list. */
    private function crossable(string $dimension): bool
    {
        return isset(self::COLUMNS[$dimension]) || isset(self::ATTEMPT_KEYS[$dimension]);
    }

    private static function crossSql(string $dimension): string
    {
        return isset(self::ATTEMPT_KEYS[$dimension]) ? self::attemptSql($dimension) : 'leads.'.$dimension;
    }

    private static function crossParam(string $dimension): string
    {
        return self::ATTEMPT_KEYS[$dimension] ?? self::COLUMNS[$dimension];
    }

    /**
     * Groups under the threshold become one OTHER row with no link. If that row is itself under the threshold the smallest shown
     * group joins it, so the difference between the total and the rows can never single a small group out; if it is still under
     * the threshold its count is withheld (null) and the total is the only number that remains. Leads with no value stay as they are.
     *
     * @param  Collection<int,object>  $rows
     * @return Collection<int,object>
     */
    private function withoutSmallGroups($rows, int $min)
    {
        $small = $rows->filter(fn ($r) => $r->value !== null && $r->n < $min);
        $big = $rows->filter(fn ($r) => $r->value !== null && $r->n >= $min)->values();
        $unknown = (int) $rows->filter(fn ($r) => $r->value === null)->sum('n');
        $other = (int) $small->sum('n');

        if ($other > 0 && $other < $min && $big->isNotEmpty()) {
            $smallest = $big->sortBy('n')->first();
            $other += (int) $smallest->n;
            $big = $big->reject(fn ($r) => $r === $smallest)->values();
        }

        $unknown > 0 && $big->push((object) ['value' => null, 'n' => $unknown]);
        $other > 0 && $big->push((object) ['value' => self::OTHER, 'n' => $other >= $min ? $other : null]);

        return $big;
    }

    /** The dimensions a report link may be cut by: the fixed columns and the budget bands (its own choice fields are matched by `cf:`). @return list<string> */
    public static function linkDimensions(): array
    {
        return [...array_keys(self::COLUMNS), 'budget'];
    }

    /**
     * The filters the list is opened with: the ones this request already carried, so a row's list is the same slice.
     *
     * @return array<string,mixed>
     */
    private function carried(Request $request): array
    {
        return array_filter($request->only(['date_from', 'date_to', 'platform', 'status', 'project_id', 'campaign_ref', 'ad_ref', 'campaign_id', 'ad_id', 'since_launch']), fn ($v) => $v !== null && $v !== '' && $v !== []);
    }
}
