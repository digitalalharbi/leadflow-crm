<?php

namespace App\Domain\Analytics;

use App\Models\CustomField;
use App\Models\Lead;
use App\Models\User;
use App\Services\Leads\LeadQueryBuilder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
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
    public const COLUMNS = ['platform' => 'platform[]', 'status' => 'status[]', 'source' => 'source', 'interest_level' => 'interest_level[]', 'temperature' => 'temperature[]',
        // What the buyer told the form: columns the lead already carries, each with an exact-match list filter of the same name.
        'purchase_purpose' => 'purchase_purpose[]', 'payment_method' => 'payment_method[]', 'purchase_timeline' => 'purchase_timeline[]', 'bedrooms' => 'bedrooms[]'];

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

    /**
     * Where a lead is, as the lead row records it (country is ISO-3166 alpha-2, region and city are text, all nullable), with how the
     * place was learned and how fine it is. They are offered only once the columns exist, so the engine never asks for what is not there.
     */
    public const GEO = ['country' => 'country[]', 'region' => 'region[]', 'city' => 'city[]', 'geo_source' => 'geo_source[]', 'geo_precision' => 'geo_precision[]'];

    /** A group smaller than this is never shown to a reader outside the workspace: a handful of people in one city is a person. */
    public const HIDE_BELOW = 5;

    /** @return array<string,string> the geo dimensions this database can answer */
    public static function geo(): array
    {
        return array_filter(self::GEO, fn (string $p, string $c) => Schema::hasColumn('leads', $c), ARRAY_FILTER_USE_BOTH);
    }

    /** Field types that are a choice among fixed values: the only ones whose list filter is an exact match. */
    private const CHOICE_TYPES_EXCLUDED = ['text', 'boolean', 'number', 'date'];

    private const LIMIT = 50;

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
            array_map(fn (string $c) => ['key' => $c, 'label' => null, 'kind' => 'column'], [...array_keys(self::COLUMNS), 'budget', ...array_keys(self::geo())]),
            $fields->map(fn (CustomField $f) => ['key' => 'cf:'.$f->key, 'label' => $f->label, 'kind' => 'field'])->all(),
        );
    }

    /** @return array{dimension:string,total:int,rows:list<array{value:?string,count:int,share:?float,href:?string}>}|null null when the dimension is not one of them */
    public function for(Request $request, User $user, string $dimension): ?array
    {
        return $this->cut($this->queries->build($request, $user), $dimension, $this->carried($request));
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

        if (isset(self::geo()[$dimension])) {
            $column = 'leads.'.$dimension;
            $rows = (clone $query)->toBase()->selectRaw("{$column} as value, count(*) as n")->groupBy($column)->orderByDesc('n')->limit(self::LIMIT)->get();
            $param = self::geo()[$dimension];
        } elseif ($dimension === 'budget') {
            $band = self::budgetBandSql();
            $rows = (clone $query)->toBase()->selectRaw("{$band} as value, count(*) as n")->groupBy(DB::raw($band))->orderByDesc('n')->limit(self::LIMIT)->get();
            $param = 'budget_band[]';
        } elseif (isset(self::COLUMNS[$dimension])) {
            $column = 'leads.'.$dimension;
            $rows = (clone $query)->toBase()->selectRaw("{$column} as value, count(*) as n")->groupBy($column)->orderByDesc('n')->limit(self::LIMIT)->get();
            $param = self::COLUMNS[$dimension];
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
                    'count' => $r->n === null ? null : (int) $r->n,
                    'share' => $total > 0 && $r->n !== null ? round($r->n / $total * 100, 1) : null,
                    'href' => $value === null || $value === '__other' || $carry === null ? null : '/leads?'.http_build_query([$param => $value] + $carry, '', '&', PHP_QUERY_RFC3986),
                ];
            })->values()->all(),
        ];
    }

    /**
     * Groups under the threshold become one "other" row with no link. If that row is itself under the threshold the smallest shown
     * group joins it, so the difference between the total and the rows can never single a small group out; if it is still under
     * the threshold its count is withheld (null), and the total is the only number that remains.
     *
     * @param  Collection<int,object>  $rows
     * @return Collection<int,object>
     */
    private function withoutSmallGroups($rows, int $min)
    {
        [$small, $big] = [$rows->filter(fn ($r) => $r->n < $min && $r->value !== null), $rows->filter(fn ($r) => $r->n >= $min || $r->value === null)];
        $unknown = $big->filter(fn ($r) => $r->value === null)->sum('n');
        $big = $big->filter(fn ($r) => $r->value !== null)->values();
        $other = (int) $small->sum('n');

        if ($other > 0 && $other < $min && $big->isNotEmpty()) {
            $smallest = $big->sortBy('n')->first();
            $other += (int) $smallest->n;
            $big = $big->reject(fn ($r) => $r === $smallest)->values();
        }

        if ($unknown > 0) {
            $big->push((object) ['value' => null, 'n' => $unknown]);
        }

        if ($other > 0) {
            $big->push((object) ['value' => '__other', 'n' => $other >= $min ? $other : null]);
        }

        return $big;
    }

    /**
     * Two fixed columns at once (a cross-tab): how many leads carry each pair of values, inside the list's own filters. Every
     * cell's `href` is the list with both values, so a cell is the length of the list it opens. Only the fixed columns (no
     * join, so nothing can widen the set); the columns of the grid are the `COLS` most common values of `$by`, and a lead
     * whose value falls outside the shown ones is counted in `outside`, never dropped. A missing value is a row or column with no link.
     *
     * @return array{dimension:string,by:string,total:int,outside:int,rows:list<?string>,cols:list<?string>,cells:list<array{row:?string,col:?string,count:int,href:?string}>}|null
     */
    public function cross(Request $request, User $user, string $dimension, string $by): ?array
    {
        if (! isset(self::COLUMNS[$dimension], self::COLUMNS[$by]) || $dimension === $by) {
            return null;
        }

        $query = $this->queries->build($request, $user)->reorder();
        $carry = $this->carried($request);
        [$a, $b] = ['leads.'.$dimension, 'leads.'.$by];
        $text = fn ($v) => $v instanceof \BackedEnum ? $v->value : ($v === null || $v === '' ? null : (string) $v);

        $cols = (clone $query)->toBase()->selectRaw("{$b} as value, count(*) as n")->groupBy($b)->orderByDesc('n')->limit(self::COLS)->get()->map(fn ($r) => $text($r->value))->all();
        $pairs = (clone $query)->toBase()->selectRaw("{$a} as a, {$b} as b, count(*) as n")->groupBy($a, $b)->get();
        $total = (int) $pairs->sum('n');
        $shown = $pairs->filter(fn ($r) => in_array($text($r->b), $cols, true));
        $rows = $shown->groupBy(fn ($r) => (string) $text($r->a))->map(fn ($g) => $g->sum('n'))->sortDesc()->keys()->take(self::LIMIT)->map(fn ($k) => $k === '' ? null : (string) $k)->values()->all();

        $cells = $shown->filter(fn ($r) => in_array($text($r->a), $rows, true))->map(function ($r) use ($text, $carry, $dimension, $by) {
            [$row, $col] = [$text($r->a), $text($r->b)];

            return [
                'row' => $row, 'col' => $col, 'count' => (int) $r->n,
                'href' => $row === null || $col === null ? null : '/leads?'.http_build_query([self::COLUMNS[$dimension] => $row, self::COLUMNS[$by] => $col] + $carry, '', '&', PHP_QUERY_RFC3986),
            ];
        })->values()->all();

        return ['dimension' => $dimension, 'by' => $by, 'total' => $total, 'outside' => $total - (int) array_sum(array_column($cells, 'count')), 'rows' => $rows, 'cols' => $cols, 'cells' => $cells];
    }

    /**
     * The filters the list is opened with: the ones this request already carried, so a row's list is the same slice.
     *
     * @return array<string,mixed>
     */
    private function carried(Request $request): array
    {
        return array_filter($request->only(['date_from', 'date_to', 'platform', 'status', 'project_id', 'campaign_ref', 'ad_ref', 'campaign_id', 'ad_id']), fn ($v) => $v !== null && $v !== '' && $v !== []);
    }
}
