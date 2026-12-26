<?php

namespace App\Domain\Analytics;

use App\Models\CustomField;
use App\Models\Lead;
use App\Models\User;
use App\Services\Leads\LeadQueryBuilder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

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
    public const COLUMNS = ['platform' => 'platform[]', 'status' => 'status[]', 'source' => 'source', 'interest_level' => 'interest_level[]', 'temperature' => 'temperature[]', 'preferred_channel' => 'preferred_channel[]'];

    /**
     * Dimensions whose value is a record of the workspace (a person, an ad) shown by its name, and opened by its uuid. Only the
     * workspace's own screen gets them: a link a client opens carries counts, never a colleague's name.
     */
    public const NAMED = ['owner' => ['table' => 'users', 'on' => 'assigned_to', 'param' => 'assigned_to'], 'ad' => ['table' => 'ads', 'on' => 'ad_ref_id', 'param' => 'ad_ref']];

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
            array_map(fn (string $c) => ['key' => $c, 'label' => null, 'kind' => 'column'], array_keys(self::COLUMNS)),
            array_map(fn (string $c) => ['key' => $c, 'label' => null, 'kind' => 'record'], array_keys(self::NAMED)),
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
    public function cut($query, string $dimension, ?array $carry): ?array
    {
        $query = (clone $query)->reorder();

        if (isset(self::COLUMNS[$dimension])) {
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

        return [
            'dimension' => $dimension,
            'total' => $total,
            'rows' => $rows->map(function (object $r) use ($total, $param, $carry) {
                $value = $r->value instanceof \BackedEnum ? $r->value->value : ($r->value === null || $r->value === '' ? null : (string) $r->value);

                return [
                    'value' => $value,
                    'label' => isset($r->label) && $value !== null ? (string) $r->label : null,
                    'count' => (int) $r->n,
                    'share' => $total > 0 ? round($r->n / $total * 100, 1) : null,
                    'href' => $value === null || $carry === null ? null : '/leads?'.http_build_query([$param => $value] + $carry, '', '&', PHP_QUERY_RFC3986),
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
