<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * A stored time is UTC and a person's day is the workspace's: `whereDate('created_at', ...)` compares the UTC date, so a lead that
 * arrived at 00:30 in Riyadh lands on the day before. Use `WorkspaceDay::startOf/endOf`. This fails when a new comparison of that
 * kind appears in app/; the names below are the only places still allowed, each with who owns the fix.
 */
class NoUtcDateComparisonGuardTest extends TestCase
{
    /** whereDate and its relatives on a time column. */
    private const FILTERS = ['app/Domain/Insights/AnomalyDetector.php' => 'M9: anomaly windows', 'app/Domain/Leads/LeadCounters.php' => 'M10: receivedSince (assigned_at)'];

    /** `date(<time column>)` used to group a series by day: the series is zero-filled on the application date, one change with it. */
    private const GROUPINGS = [
        'app/Services/Analytics/DashboardAnalytics.php' => 'daily series',
        'app/Http/Controllers/Api/V1/ProjectController.php' => 'project sparkline',
        'app/Http/Controllers/Api/V1/DashboardController.php' => 'dashboard 14-day trend',
        'app/Domain/Automation/AutomationCentre.php' => 'automation daily series',
        'app/Domain/Automation/AutomationInsights.php' => 'automation outcomes by day',
        'app/Domain/Ingestion/IngestionInsights.php' => 'ingestion daily series',
        'app/Domain/Tracking/TrackingHealth.php' => 'tracking health daily series',
    ];

    /** @return array<string,list<int>> file => lines */
    private function find(string $pattern): array
    {
        $found = [];

        foreach (File::allFiles(base_path('app')) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            foreach (file($file->getPathname()) as $n => $line) {
                if (preg_match($pattern, $line)) {
                    $found['app/'.str_replace('\\', '/', $file->getRelativePathname())][] = $n + 1;
                }
            }
        }

        return $found;
    }

    public function test_no_new_where_date_on_a_time_column(): void
    {
        $unlisted = array_diff_key($this->find('/->(or)?where(Date|Day|Month|Year)\(/i'), self::FILTERS);

        $this->assertSame([], $unlisted, 'Compare a workspace day with WorkspaceDay::startOf/endOf, not whereDate (UTC date): '.json_encode($unlisted));
    }

    public function test_no_new_utc_date_grouping_of_a_time_column(): void
    {
        $unlisted = array_diff_key($this->find('/\bdate\((leads\.)?(created_at|updated_at|won_at|lost_at|assigned_at|received_at)\)/'), self::GROUPINGS);

        $this->assertSame([], $unlisted, 'Group by the workspace day, not date(<UTC time>): '.json_encode($unlisted));
    }

    public function test_the_named_exceptions_still_exist(): void
    {
        foreach ([...array_keys(self::FILTERS), ...array_keys(self::GROUPINGS)] as $path) {
            $this->assertFileExists(base_path($path), "{$path} is listed as an exception but is gone: remove it from the list");
        }
    }
}
