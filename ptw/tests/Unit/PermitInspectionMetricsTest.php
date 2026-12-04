<?php

namespace Tests\Unit;

use App\Models\PermitToWork;
use Carbon\Carbon;
use Tests\TestCase;

class PermitInspectionMetricsTest extends TestCase
{
    public function test_returns_null_metrics_when_start_date_is_missing(): void
    {
        $permit = new PermitToWork();

        $this->assertSame(
            ['days' => null, 'target' => null, 'not_started' => false],
            $permit->inspectionMetrics(Carbon::parse('2026-12-04'))
        );
    }

    public function test_returns_not_started_when_today_is_before_start_date(): void
    {
        $permit = new PermitToWork([
            'start_date' => '2026-12-07',
            'end_date' => '2026-12-10',
        ]);

        $this->assertSame(
            ['days' => 0, 'target' => 0, 'not_started' => true],
            $permit->inspectionMetrics(Carbon::parse('2026-12-04'))
        );
    }

    public function test_counts_weekdays_inclusively_and_skips_weekends(): void
    {
        $permit = new PermitToWork([
            'start_date' => '2026-12-04', // Friday
            'end_date' => '2026-12-10',   // Thursday
        ]);

        // Same day (Friday): 1 weekday
        $this->assertSame(
            ['days' => 1, 'target' => 2, 'not_started' => false],
            $permit->inspectionMetrics(Carbon::parse('2026-12-04'))
        );

        // Monday Dec 7: Fri + Mon = 2 weekdays (Sat & Sun skipped)
        $this->assertSame(
            ['days' => 2, 'target' => 4, 'not_started' => false],
            $permit->inspectionMetrics(Carbon::parse('2026-12-07'))
        );
    }

    public function test_caps_days_at_end_date(): void
    {
        $permit = new PermitToWork([
            'start_date' => '2026-12-03', // Thursday
            'end_date' => '2026-12-04',   // Friday
        ]);

        $this->assertSame(
            ['days' => 2, 'target' => 4, 'not_started' => false],
            $permit->inspectionMetrics(Carbon::parse('2026-12-10'))
        );
    }

    public function test_weekend_start_date_before_first_weekday_gives_zero_days(): void
    {
        $permit = new PermitToWork([
            'start_date' => '2026-12-05', // Saturday
            'end_date' => '2026-12-08',
        ]);

        $this->assertSame(
            ['days' => 0, 'target' => 0, 'not_started' => false],
            $permit->inspectionMetrics(Carbon::parse('2026-12-06')) // Sunday
        );
    }
}
