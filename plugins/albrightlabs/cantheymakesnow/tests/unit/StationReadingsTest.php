<?php

use Carbon\Carbon;
use PHPUnit\Framework\TestCase;
use AlbrightLabs\CanTheyMakeSnow\Classes\StationReadings;

require_once __DIR__ . '/../../classes/WeatherService.php';
require_once __DIR__ . '/../../classes/AlertRules.php';
require_once __DIR__ . '/../../classes/AreaAlerts.php';
require_once __DIR__ . '/../../classes/StationReadings.php';

/** The nearest station's reading and snow on the ground, in Japan and Canada (StationReadings). */
class StationReadingsTest extends TestCase
{
    private function japan(Carbon $at): array
    {
        $table = [
            '16217' => ['lat' => [42, 54.0], 'lon' => [140, 45.4], 'alt' => 176, 'enName' => 'Kutchan'],
            '16076' => ['lat' => [42, 58.0], 'lon' => [140, 40.0], 'alt' => 30, 'enName' => 'Kyowa'],
            '99999' => ['lat' => [42, 52.0], 'lon' => [140, 42.0], 'alt' => 1300, 'enName' => 'Summit Post'],
        ];
        $map = [
            '16217' => ['temp' => [-8.5, 0], 'humidity' => [91, 0], 'wind' => [2.5, 0], 'snow' => [127, 0]],
            '16076' => ['temp' => [-6.0, 0], 'humidity' => [80, 5]],          // humidity flagged as doubtful
            '99999' => ['temp' => [-15.0, 0], 'humidity' => [95, 0], 'snow' => [260, 0]],
            '00000' => ['temp' => [1.0, 0], 'humidity' => [50, 0]],            // not in the table
        ];
        return StationReadings::parseJapan($table, $map, $at);
    }

    public function testTheNearestStationAtASimilarHeight()
    {
        $now = Carbon::parse('2026-12-27T12:30:00Z');
        $stations = $this->japan(Carbon::parse('2026-12-27T21:20:00+09:00'));
        $this->assertSame(['Kutchan', 'Summit Post'], array_column($stations, 'name'), 'No usable humidity and no snow: nothing to show');

        $o = StationReadings::pick($stations, 'JP', 42.86, 140.70, 260.0, 'Asia/Tokyo', $now);
        $this->assertSame(['Kutchan', '9:20 PM', -8.5, 91.0, 577], [$o['stationName'], $o['timeLabel'], $o['tempC'], $o['rh'], $o['heightFt']]);
        $this->assertEqualsWithDelta(-8.9, $o['wetBulbC'], 0.3);
        $this->assertEqualsWithDelta(5.6, $o['windMph'], 0.1, '2.5 metres a second');
        $this->assertEqualsWithDelta(50.0, $o['snow']['in'], 0.01, '127 cm');
        $this->assertSame('Japan Meteorological Agency', $o['credit']['name']);
        // A base at 1,250 m gets the station up there, not the valley town's.
        $this->assertSame('Summit Post', StationReadings::pick($stations, 'JP', 42.86, 140.70, 1250.0, 'Asia/Tokyo', $now)['stationName']);
        // Too far, or too old: nothing.
        $this->assertNull(StationReadings::pick($stations, 'JP', 43.6, 141.5, 260.0, 'Asia/Tokyo', $now));
        $this->assertNull(StationReadings::pick($stations, 'JP', 42.86, 140.70, 260.0, 'Asia/Tokyo', $now->copy()->addHours(2)));
    }

    public function testCanadasNewestReadingOfEachKind()
    {
        $f = fn (string $time, array $p, array $at = [-122.74, 50.30, 204.0]) => ['geometry' => ['coordinates' => $at], 'properties' => ['stn_nam-value' => 'PEMBERTON AIRPORT (WINDS)', 'date_tm-value' => $time] + $p];
        $stations = StationReadings::parseCanada(['features' => [
            $f('2026-12-27T11:00:00Z', ['air_temp' => -1.0, 'rel_hum' => 90, 'avg_snw_dpth_pst5mts' => 41.0]),
            $f('2026-12-27T12:00:00Z', ['air_temp' => -2.0, 'rel_hum' => 88, 'avg_wnd_spd_10m_pst2mts' => 10.0]),
            $f('2026-12-27T12:00:00Z', ['air_temp' => 999, 'rel_hum' => 88], [-122.9, 50.1, 670.0]),   // impossible
            $f('2026-12-27T12:00:00Z', ['snw_dpth' => 150], [-122.95, 50.12, 650.0]),
        ]]);
        $this->assertCount(2, $stations);
        $now = Carbon::parse('2026-12-27T12:40:00Z');
        $o = StationReadings::pick($stations, 'CA', 50.113, -122.955, 500.0, 'America/Vancouver', $now);
        $this->assertSame(['Pemberton Airport', -2.0, 88.0], [$o['stationName'], $o['tempC'], $o['rh']]);
        $this->assertEqualsWithDelta(59.06, $o['snow']['in'], 0.01, 'From the nearer station that measures it');
        // Only snow near enough: that alone, with no reading.
        $o = StationReadings::pick($stations, 'CA', 50.113, -122.955, 1000.0, 'America/Vancouver', $now);
        $this->assertArrayNotHasKey('tempC', $o);
        $this->assertNotNull($o['snow']);
    }
}
