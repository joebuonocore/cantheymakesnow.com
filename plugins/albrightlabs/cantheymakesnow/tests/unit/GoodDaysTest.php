<?php

use Carbon\Carbon;
use PHPUnit\Framework\TestCase;
use AlbrightLabs\CanTheyMakeSnow\Classes\GoodDays;

require_once __DIR__ . '/../../classes/AlertRules.php';
require_once __DIR__ . '/../../classes/AreaAlerts.php';
require_once __DIR__ . '/../../classes/GoodDays.php';

class GoodDaysTest extends TestCase
{
    private function resort(string $name, float $lat, float $lon, string $rating, bool $fresh = true): array
    {
        $score = ['powder' => 3, 'good' => 2, 'fair' => 1, 'poor' => 0][$rating];
        return ['slug' => strtolower($name), 'name' => $name, 'state' => 'VT', 'url' => "/resorts/{$name}", 'lat' => $lat, 'lon' => $lon, 'fresh' => $fresh,
            'verdict' => ['days' => [['date' => '2026-12-26', 'rating' => $rating, 'score' => $score, 'early' => false, 'reason' => null]]]];
    }

    public function testOnlyInTheEveningAndOnlyOnPickedDays()
    {
        // 6 PM in Vermont on Christmas: tomorrow is Saturday the 26th.
        $this->assertSame('2026-12-26', GoodDays::tomorrowIfEvening(Carbon::parse('2026-12-25 18:00', 'America/New_York')->utc(), 'America/New_York'));
        $this->assertNull(GoodDays::tomorrowIfEvening(Carbon::parse('2026-12-25 12:00', 'America/New_York')->utc(), 'America/New_York'));
        $this->assertNull(GoodDays::tomorrowIfEvening(Carbon::parse('2026-12-25 21:00', 'America/New_York')->utc(), 'America/New_York'));
        $this->assertTrue(GoodDays::wanted('2026-12-26', ['sat', 'sun']));
        $this->assertFalse(GoodDays::wanted('2026-12-28', ['sat', 'sun']));
    }

    public function testGoodOrPowderOnlyBestFirstWithinTheArea()
    {
        $resorts = [
            $this->resort('Near', 44.30, -72.60, 'good'),
            $this->resort('Powder', 44.60, -72.80, 'powder'),
            $this->resort('Fair', 44.27, -72.58, 'fair'),
            $this->resort('Far', 40.0, -111.0, 'powder'),
            $this->resort('Stale', 44.28, -72.59, 'powder', false),
        ];
        $picks = GoodDays::inArea($resorts, ['lat' => 44.26, 'lon' => -72.58, 'radius' => 100], '2026-12-26');
        $this->assertSame(['Powder', 'Near'], array_column($picks, 'name'));
        $this->assertSame(['Near'], array_column(GoodDays::inArea($resorts, ['lat' => 44.26, 'lon' => -72.58, 'radius' => 100], '2026-12-26', ['near']), 'name'));
        $this->assertNull(GoodDays::goodDay($resorts[2]['verdict'], '2026-12-26'));
        $this->assertSame('good', GoodDays::goodDay($resorts[0]['verdict'], '2026-12-26')['rating']);
    }
}
