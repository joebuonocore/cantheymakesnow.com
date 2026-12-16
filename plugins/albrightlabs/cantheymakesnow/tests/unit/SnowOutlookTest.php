<?php

use Carbon\Carbon;
use PHPUnit\Framework\TestCase;
use AlbrightLabs\CanTheyMakeSnow\Classes\SnowOutlook;

require_once __DIR__ . '/../../classes/NoaaClient.php';
require_once __DIR__ . '/../../classes/SnowOutlook.php';

/**
 * The model snow outlook (Open-Meteo, three models) past NOAA's snow amounts.
 */
class SnowOutlookTest extends TestCase
{
    private function response(array $gfs, array $ecmwf, array $gem): array
    {
        $dates = array_map(fn ($i) => Carbon::parse('2026-12-16')->addDays($i)->toDateString(), array_keys($gfs));
        return ['daily' => [
            'time' => $dates,
            'snowfall_sum_gfs_seamless' => $gfs,
            'snowfall_sum_ecmwf_ifs025' => $ecmwf,
            'snowfall_sum_gem_seamless' => $gem,
        ]];
    }

    public function testRangeAndMedianInInchesFromCentimetres()
    {
        $days = SnowOutlook::parse($this->response([25.4, 0.0], [5.08, 0.0], [12.7, 0.0]));

        // 25.4 cm = 10″, 5.08 cm = 2″, 12.7 cm = 5″.
        $this->assertSame(['low' => 2.0, 'high' => 10.0, 'median' => 5.0, 'models' => 3, 'agree' => false], $days['2026-12-16']);
        $this->assertSame(0.0, $days['2026-12-17']['high']);
        $this->assertTrue($days['2026-12-17']['agree']);
    }

    public function testAgreementIsWithinAnInchOrHalfTheBiggest()
    {
        $days = SnowOutlook::parse($this->response([2.54 * 6, 2.54 * 1.5], [2.54 * 4, 2.54 * 0.5], [2.54 * 5, 2.54 * 1.0]));
        $this->assertTrue($days['2026-12-16']['agree'], '4–6″: within half of 6″');
        $this->assertTrue($days['2026-12-17']['agree'], '0.5–1.5″: within an inch');
    }

    public function testMissingModelsAndDays()
    {
        $days = SnowOutlook::parse($this->response([2.54, null], [null, null], [2.54 * 3, null]));
        $this->assertSame(2, $days['2026-12-16']['models']);
        $this->assertSame(2.0, $days['2026-12-16']['median'], 'Two models: the median is their mean');
        $this->assertArrayNotHasKey('2026-12-17', $days, 'No model reaches it');
        $this->assertSame([], SnowOutlook::parse([]));
    }

    public function testThePageShowsTheDaysAfterNoaasSnowAmountsToDayTen()
    {
        $outlook = SnowOutlook::parse($this->response(array_fill(0, 12, 1.0), array_fill(0, 12, 1.0), array_fill(0, 12, 1.0)));
        $daily = [
            ['date' => '2026-12-16', 'snowCovered' => true],
            ['date' => '2026-12-17', 'snowCovered' => true],
            ['date' => '2026-12-18', 'snowCovered' => true],
            ['date' => '2026-12-19', 'snowCovered' => false],
        ];
        $rows = SnowOutlook::forPage($outlook, $daily, 'America/New_York', Carbon::parse('2026-12-16T17:00:00Z'));

        $this->assertSame('2026-12-19', $rows[0]['date']);
        $this->assertSame('2026-12-25', end($rows)['date'], 'Day 10 counting today');
        $this->assertSame([], SnowOutlook::forPage(null, $daily, 'America/New_York', Carbon::now()));
    }
}
