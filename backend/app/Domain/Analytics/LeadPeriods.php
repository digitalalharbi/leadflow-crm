<?php

namespace App\Domain\Analytics;

use App\Domain\Leads\LeadCounters;
use App\Models\Lead;
use App\Models\Project;
use App\Models\User;
use App\Services\Leads\LeadQueryBuilder;
use App\Support\Uuid;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

/**
 * Leads by when they arrived, as the sheet's period strip reads: today, yesterday, the last 7 days, the last 30 days and since the
 * first lead. Days are the workspace's own (midnight to midnight in its timezone) and each count is the length of the list its `href`
 * opens, counted by the list's own query from the same parameters. "Since launch" starts at the day of the first lead the person can
 * see; with no lead there is no start and no figure (null, never 0).
 */
final class LeadPeriods
{
    /** Filters a period keeps from the page it sits on, so its list is the same slice. */
    private const CARRIED = ['project_id', 'platform', 'campaign_id', 'ad_id'];

    public function __construct(private LeadQueryBuilder $queries) {}

    /** @param array<string,mixed> $carry */
    private function known(array $carry, User $user): bool
    {
        if (isset($carry['project_id']) && ! Project::query()->whereIn('uuid', Uuid::onlyValid($carry['project_id']))->exists()) {
            return false;
        }

        foreach (['campaign_id', 'ad_id'] as $key) {
            if (isset($carry[$key]) && ! Lead::query()->visibleTo($user)->reorder()->where("leads.{$key}", (string) $carry[$key])->exists()) {
                return false;
            }
        }

        return true;
    }

    /** @return array{periods:list<array{key:string,from:?string,to:?string,count:?int,href:?string}>} */
    public function for(Request $request, User $user): array
    {
        $tz = LeadCounters::timezoneFor($user);
        $today = CarbonImmutable::now($tz)->startOfDay();
        $carry = array_filter($request->only(self::CARRIED), fn ($v) => $v !== null && $v !== '' && $v !== []);

        // A carried id is echoed into every link, so it must be one this workspace knows: an id that is another company's (or nobody's)
        // matches nothing here and is never handed back. Every period then reads zero with no link, rather than a link that names it.
        if (! $this->known($carry, $user)) {
            return ['periods' => array_map(fn (string $key) => ['key' => $key, 'from' => null, 'to' => null, 'count' => 0, 'href' => null], ['today', 'yesterday', 'last7', 'last30', 'since_launch'])];
        }

        $first = $this->queries->build(Request::create('/leads', 'GET', $carry), $user)->reorder()->min('leads.created_at');
        $launch = $first === null ? null : CarbonImmutable::parse($first, 'UTC')->setTimezone($tz)->startOfDay();

        $windows = [
            'today' => [$today, $today],
            'yesterday' => [$today->subDay(), $today->subDay()],
            'last7' => [$today->subDays(6), $today],
            'last30' => [$today->subDays(29), $today],
            'since_launch' => [$launch, $launch === null ? null : $today],
        ];

        return ['periods' => array_map(function (string $key, array $w) use ($carry, $user) {
            if ($w[0] === null) {
                return ['key' => $key, 'from' => null, 'to' => null, 'count' => null, 'href' => null];
            }
            $params = ['day_from' => $w[0]->toDateString(), 'day_to' => $w[1]->toDateString()] + $carry;

            return [
                'key' => $key,
                'from' => $params['day_from'],
                'to' => $params['day_to'],
                'count' => (int) $this->queries->build(Request::create('/leads', 'GET', $params), $user)->reorder()->count(),
                'href' => '/leads?'.http_build_query($params, '', '&', PHP_QUERY_RFC3986),
            ];
        }, array_keys($windows), array_values($windows))];
    }
}
