<?php

use Carbon\Carbon;
use PHPUnit\Framework\TestCase;
use AlbrightLabs\CanTheyMakeSnow\Classes\ResortHistory;

if (!class_exists('Model')) {
    class_alias(\October\Rain\Database\Model::class, 'Model');
}
require_once __DIR__ . '/../../classes/WeatherService.php';
require_once __DIR__ . '/../../models/ResortHour.php';
require_once __DIR__ . '/../../classes/ResortHistory.php';

class ResortHistoryTest extends TestCase
{
    public function testObservationRow()
    {
        $row = ResortHistory::observationRow(4, ['observation' => [
            'time' => Carbon::parse('2026-12-06T14:51:00-05:00'), 'stationId' => 'KMPV', 'stationName' => 'Barre-Montpelier',
            'tempC' => -3.456, 'rh' => 72.0, 'windMph' => 9.6, 'gustMph' => null, 'text' => 'Light Snow',
        ]]);

        $this->assertSame(['resort_id' => 4, 'observed_at' => '2026-12-06 19:51:00', 'station_id' => 'KMPV', 'station_name' => 'Barre-Montpelier',
            'temp_c' => -3.46, 'rh' => 72.0, 'wind_mph' => 10, 'gust_mph' => null, 'text' => 'Light Snow'], $row);
        $this->assertNull(ResortHistory::observationRow(4, ['observation' => null]));
    }

    public function testSnapshotIsIssuedOnTheResortsLocalDate()
    {
        $rows = ResortHistory::snapshotRows(4, ['timeZone' => 'America/Denver', 'daily' => [
            ['date' => '2026-12-06', 'smHours' => 10, 'greatHours' => 4, 'coldestWb' => -6.1, 'snowIn' => 1.5, 'highC' => -1.0, 'lowC' => -9.0, 'hoursCovered' => 18],
        ]], Carbon::parse('2026-12-07T05:30:00Z')); // 10:30 PM Dec 6 in Denver

        $this->assertSame('2026-12-06', $rows[0]['issued_on']);
        $this->assertSame(['2026-12-06', 10, 4, -6.1, 1.5], [$rows[0]['target_date'], $rows[0]['sm_hours'], $rows[0]['great_hours'], $rows[0]['coldest_wb'], $rows[0]['snow_in']]);
        $this->assertSame([], ResortHistory::snapshotRows(4, ['timeZone' => 'America/Denver'], Carbon::now()));
    }

    public function testCrawlersAreNotCountedAsPeople()
    {
        $this->assertTrue(ResortHistory::isBot('Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)'));
        $this->assertTrue(ResortHistory::isBot('Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; GPTBot/1.2)'));
        $this->assertTrue(ResortHistory::isBot(null));
        $this->assertFalse(ResortHistory::isBot('Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1'));
    }
}
