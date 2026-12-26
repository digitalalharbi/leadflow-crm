<?php

namespace Tests\Unit;

use App\Domain\Integrations\SilenceThreshold;
use App\Enums\IntegrationProvider;
use PHPUnit\Framework\TestCase;

class SilenceThresholdTest extends TestCase
{
    public function test_a_source_with_too_few_arrivals_uses_its_types_default_not_a_global_number(): void
    {
        $this->assertSame(72, SilenceThreshold::hours(IntegrationProvider::Meta, [], 2));
        $this->assertSame(168, SilenceThreshold::hours(IntegrationProvider::LandingForm, [], 0));
        $this->assertSame(336, SilenceThreshold::hours(IntegrationProvider::GoogleSheets, [], 4));
    }

    public function test_a_busy_source_goes_silent_sooner_than_a_slow_one(): void
    {
        $busy = SilenceThreshold::hours(IntegrationProvider::LandingForm, [], 720);   // about one an hour
        $slow = SilenceThreshold::hours(IntegrationProvider::LandingForm, [], 6);     // about one every five days

        $this->assertSame(48, $busy, 'floored: one quiet night is not silence');
        $this->assertGreaterThan($busy, $slow);
        $this->assertSame((int) ceil(720 / 6 * 5), $slow);
    }

    public function test_the_threshold_never_goes_under_the_floor_or_over_the_cap(): void
    {
        $this->assertSame(24, SilenceThreshold::hours(IntegrationProvider::Meta, [], 100000));
        $this->assertLessThanOrEqual(SilenceThreshold::CAP_HOURS, SilenceThreshold::hours(IntegrationProvider::GoogleSheets, [], 5));
    }

    public function test_the_owners_own_number_wins_and_is_clamped(): void
    {
        $this->assertSame(12, SilenceThreshold::hours(IntegrationProvider::Meta, ['silent_after_hours' => 12], 3));
        $this->assertSame(SilenceThreshold::CAP_HOURS, SilenceThreshold::hours(IntegrationProvider::Meta, ['silent_after_hours' => 999999], 3));
        // Nonsense is ignored, never trusted.
        $this->assertSame(72, SilenceThreshold::hours(IntegrationProvider::Meta, ['silent_after_hours' => 'soon'], 3));
        $this->assertSame(72, SilenceThreshold::hours(IntegrationProvider::Meta, ['silent_after_hours' => -5], 3));
    }
}
