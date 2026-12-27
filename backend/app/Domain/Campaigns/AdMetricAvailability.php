<?php

namespace App\Domain\Campaigns;

/**
 * What each platform's reporting API offers per metric, and what we store of it. Written from the platforms' public
 * documentation, not checked against a live account: `basis` says so, and nothing here promises a figure.
 *
 *   api      the platform documents the metric
 *   partial  documented for some campaign types or audiences only
 *   no       the platform does not give it
 *
 * `stored` is what this product keeps today (metric_snapshots and the campaign row). A metric that is `api` but not
 * stored is `available_not_stored`: a dash with that reason until a sync reads it. One that is `no` is `not_provided`.
 */
final class AdMetricAvailability
{
    public const BASIS = 'platform_docs_not_verified_live';

    public const METRICS = ['reach', 'frequency', 'video_views', 'video_quartiles', 'video_completion', 'avg_watch_time', 'budget', 'schedule', 'objective', 'bid_strategy'];

    /** What this product keeps. */
    private const STORED = ['budget', 'schedule', 'objective'];

    private const API = [
        'meta' => ['reach' => 'api', 'frequency' => 'api', 'video_views' => 'api', 'video_quartiles' => 'api', 'video_completion' => 'api', 'avg_watch_time' => 'api'],
        'tiktok' => ['reach' => 'api', 'frequency' => 'api', 'video_views' => 'api', 'video_quartiles' => 'api', 'video_completion' => 'api', 'avg_watch_time' => 'api'],
        'snapchat' => ['reach' => 'api', 'frequency' => 'api', 'video_views' => 'api', 'video_quartiles' => 'api', 'video_completion' => 'api', 'avg_watch_time' => 'api'],
        'google_ads' => ['reach' => 'partial', 'frequency' => 'partial', 'video_views' => 'api', 'video_quartiles' => 'api', 'video_completion' => 'api', 'avg_watch_time' => 'no'],
        'linkedin' => ['reach' => 'partial', 'frequency' => 'partial', 'video_views' => 'api', 'video_quartiles' => 'api', 'video_completion' => 'api', 'avg_watch_time' => 'no'],
        'x' => ['reach' => 'partial', 'frequency' => 'partial', 'video_views' => 'api', 'video_quartiles' => 'api', 'video_completion' => 'api', 'avg_watch_time' => 'no'],
    ];

    /** Budget, schedule, objective and bid strategy are campaign settings every paid platform has. */
    private const SETTINGS = ['budget' => 'api', 'schedule' => 'api', 'objective' => 'api', 'bid_strategy' => 'api'];

    /** @return array<string,array{api:string,stored:bool,state:string}> */
    public static function for(?string $family): array
    {
        $api = $family !== null && isset(self::API[$family]) ? self::API[$family] + self::SETTINGS : array_fill_keys(self::METRICS, 'no');
        $out = [];

        foreach (self::METRICS as $m) {
            $a = $api[$m] ?? 'no';
            $stored = in_array($m, self::STORED, true) && $a !== 'no';
            $out[$m] = ['api' => $a, 'stored' => $stored, 'state' => $stored ? 'stored' : ($a === 'no' ? 'not_provided' : 'available_not_stored')];
        }

        return $out;
    }
}
