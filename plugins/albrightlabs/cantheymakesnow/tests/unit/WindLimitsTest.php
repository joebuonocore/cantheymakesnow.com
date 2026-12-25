<?php

use PHPUnit\Framework\TestCase;
use AlbrightLabs\CanTheyMakeSnow\Classes\WindLimits;

require_once __DIR__ . '/../../classes/WindLimits.php';

class WindLimitsTest extends TestCase
{
    private function day(int $gust, int $open, int $holds = 0, int $total = 10): array
    {
        return ['gust_mph' => $gust, 'lifts_total' => $total, 'lifts_open_11' => $open, 'holds_11' => $holds, 'lifts_open_14' => $open, 'holds_14' => $holds];
    }

    public function testTooFewWindyDaysLearnsNothing()
    {
        $this->assertNull(WindLimits::learn([$this->day(40, 2, 6), $this->day(35, 9), $this->day(20, 10)]));
    }

    public function testTheLightestGustOnAHeldDay()
    {
        $rows = [$this->day(32, 10), $this->day(34, 10), $this->day(38, 6, 3), $this->day(41, 4, 5), $this->day(36, 10), $this->day(50, 2, 7), $this->day(15, 10)];
        $this->assertSame(38, WindLimits::learn($rows));
    }

    public function testFewerLiftsThanOnCalmDaysCountsAsHeld()
    {
        // No "hold" statuses in this feed: lifts just close.
        $rows = [$this->day(10, 9), $this->day(12, 9), $this->day(18, 10), $this->day(31, 9), $this->day(33, 9), $this->day(37, 5), $this->day(42, 3), $this->day(35, 8), $this->day(39, 4)];
        $this->assertSame(37, WindLimits::learn($rows));
    }

    public function testAMountainThatRunsThroughWindGetsAHigherLimitWithinBounds()
    {
        $rows = array_map(fn ($g) => $this->day($g, 10), [31, 35, 40, 44, 48, 52]);
        $this->assertSame(57, WindLimits::learn($rows));
        $this->assertSame(60, WindLimits::learn(array_map(fn ($g) => $this->day($g, 10), [31, 35, 40, 44, 48, 70])));
        // Rows without a lift report or a gust don't count.
        $this->assertNull(WindLimits::learn([['gust_mph' => null, 'lifts_total' => 10, 'lifts_open_11' => 5, 'holds_11' => 0, 'lifts_open_14' => null, 'holds_14' => null]]));
    }
}
