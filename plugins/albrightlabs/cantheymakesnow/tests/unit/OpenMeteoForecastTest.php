<?php

use Carbon\Carbon;
use PHPUnit\Framework\TestCase;
use AlbrightLabs\CanTheyMakeSnow\Classes\MetNorwayForecast;
use AlbrightLabs\CanTheyMakeSnow\Classes\OpenMeteoForecast;
use AlbrightLabs\CanTheyMakeSnow\Classes\WeatherService;

require_once __DIR__ . '/../../classes/NoaaClient.php';
require_once __DIR__ . '/../../classes/OpenMeteoBudget.php';
require_once __DIR__ . '/../../classes/OpenMeteoForecast.php';
require_once __DIR__ . '/../../classes/MetNorwayForecast.php';
require_once __DIR__ . '/../../classes/DayVerdict.php';
require_once __DIR__ . '/../../classes/WeatherService.php';

/**
 * Canada: Open-Meteo reshaped into NOAA's formats, so the same pipeline
 * (wet-bulb, snowmaking, snow totals, outlook) runs on it.
 */
class OpenMeteoForecastTest extends TestCase
{
    private function json(): array
    {
        $t0 = Carbon::parse('2026-12-16T00:00:00Z')->timestamp;
        $hours = range(0, 47);
        return [
            'timezone' => 'America/Vancouver', 'utc_offset_seconds' => -28800, 'elevation' => 675.0,
            'hourly' => [
                'time' => array_map(fn ($h) => $t0 + $h * 3600, $hours),
                'temperature_2m' => array_fill(0, 48, -6.0),
                'relative_humidity_2m' => array_fill(0, 48, 70),
                'snowfall' => array_map(fn ($h) => $h < 6 ? 1.0 : 0.0, $hours), // cm per hour
                'precipitation_probability' => array_fill(0, 48, 80),
                'weather_code' => array_fill(0, 48, 73),
                'cloud_cover' => array_fill(0, 48, 100),
                'wind_speed_10m' => array_fill(0, 48, 20.0),
                'wind_gusts_10m' => array_fill(0, 48, 40.0),
            ],
        ];
    }

    public function testHourlyValuesBecomeNoaaGridpointProperties()
    {
        $props = OpenMeteoForecast::toGridProps($this->json(), Carbon::parse('2026-12-16T01:00:00Z'));

        $this->assertSame(675.0, $props['elevation']['value']);
        $this->assertSame('2026-12-16T00:00:00+00:00/PT1H', $props['temperature']['values'][0]['validTime']);
        $this->assertSame(-6.0, $props['temperature']['values'][0]['value']);
        $this->assertSame('wmoUnit:mm', $props['snowfallAmount']['uom']);
        $this->assertSame(10.0, $props['snowfallAmount']['values'][0]['value'], '1 cm an hour is 10 mm');
        $this->assertSame([['coverage' => null, 'weather' => 'snow', 'intensity' => 'moderate']], $props['weather']['values'][0]['value']);
    }

    public function testTheSamePipelineRunsOnIt()
    {
        $weather = new WeatherService();
        $props = OpenMeteoForecast::toGridProps($this->json(), Carbon::parse('2026-12-16T01:00:00Z'));
        $now = Carbon::parse('2026-12-16T00:00:00Z');

        $series = $weather->hourlySeries($props['temperature']['values'], $props['relativeHumidity']['values'], 'wmoUnit:degC', $now, 48, 675.0);
        $this->assertCount(48, $series);
        $this->assertTrue($series[0]['snow'], '-6 °C at 70% humidity is snowmaking weather');

        // Six hours of 1 cm: about 2.4 inches in the first 6-hour bucket.
        $buckets = $weather->snowfallBuckets($props['snowfallAmount']['values'], $props['snowfallAmount']['uom'], $now, 72);
        $this->assertEqualsWithDelta(60 / 25.4, $buckets[0]['in'], 0.01);

        $conditions = $weather->conditionsAt($props, $now->copy()->addHour());
        $this->assertSame('snow', $conditions['icon']);
        $this->assertSame(80, $conditions['precipChance']);
    }

    public function testEachDayComesFromItsHoursInNoaasSnowWording()
    {
        // Local days in Vancouver: Dec 15 (8 hours of it), Dec 16 (all day) and the start of Dec 17.
        $json = $this->json();
        $json['hourly']['temperature_2m'][8] = -9.0;   // midnight on the 16th
        $json['hourly']['temperature_2m'][20] = -4.0;  // noon
        $json['hourly']['snowfall'][10] = 15.24;
        $json['hourly']['precipitation_probability'][12] = 90;
        $json['hourly']['weather_code'] = array_map(fn ($h) => $h === 15 ? 75 : 3, range(0, 47));
        $daily = OpenMeteoForecast::daily($json);
        $this->assertSame(['2026-12-15', '2026-12-16', '2026-12-17'], array_keys($daily));
        $this->assertSame(['max' => -4.0, 'min' => -9.0, 'snow' => 15.24, 'code' => 75, 'pop' => 90], $daily['2026-12-16']);

        $periods = OpenMeteoForecast::toPeriods($json);
        $this->assertSame(['Today', 'Tonight'], [$periods[0]['name'], $periods[1]['name']]);
        $this->assertSame('2026-12-16', substr($periods[2]['startTime'], 0, 10), 'Local date');
        $this->assertSame('New snow accumulation of around 6 inches possible.', $periods[2]['detailedForecast']);
        $days = (new WeatherService())->parseOutlook(['properties' => ['periods' => $periods]]);
        $this->assertSame(['lo' => 6.0, 'hi' => 6.0], $days[1]['snow']);
        $this->assertEqualsWithDelta(-4.0, $days[1]['highC'], 0.01);
        $this->assertEqualsWithDelta(-9.0, $days[1]['lowC'], 0.01);
        $this->assertSame([90, true], [$days[1]['precipPct'], $days[1]['snowWord']]);
    }

    public function testARequestIsOneCallAndFeelsLikeIsTheWindChill()
    {
        $this->assertLessThanOrEqual(10, count(OpenMeteoForecast::HOURLY), 'More than ten fields costs more than one call');
        $props = OpenMeteoForecast::toGridProps($this->json(), Carbon::parse('2026-12-16T01:00:00Z'));
        // -6 °C in a 20 km/h wind feels like about -13 °C.
        $this->assertEqualsWithDelta(-13.0, (new WeatherService())->conditionsAt($props, Carbon::parse('2026-12-16T01:00:00Z'))['feelsLikeC'], 0.6);
    }

    public function testMetNorwayFillsItsSixHourStepsAndLeavesOutWhatItLacks()
    {
        $step = fn (string $time, float $c, string $symbol, string $next = 'next_1_hours') => ['time' => $time, 'data' => ['instant' => ['details' => ['air_temperature' => $c, 'relative_humidity' => 80.0, 'cloud_area_fraction' => 100.0, 'wind_speed' => 5.0]], $next => ['summary' => ['symbol_code' => $symbol]]]];
        $hourly = MetNorwayForecast::hourly([
            $step('2026-12-27T00:00:00Z', -5.0, 'lightsnowshowers_night'), $step('2026-12-27T01:00:00Z', -6.0, 'heavysnow'),
            $step('2026-12-27T02:00:00Z', -7.0, 'sleet', 'next_6_hours'), $step('2026-12-27T08:00:00Z', -8.0, 'clearsky_day', 'next_6_hours'),
        ]);
        $this->assertCount(9, $hourly['time'], 'An hour, an hour, six hours and the last step');
        $this->assertSame([85, 75, 68, 68, 68, 68, 68, 68, 0], $hourly['weather_code']);
        $this->assertEqualsWithDelta(18.0, $hourly['wind_speed_10m'][0], 0.01, 'Metres a second to km/h');
        $props = OpenMeteoForecast::toGridProps(['hourly' => $hourly, 'elevation' => 300.0], Carbon::parse('2026-12-27T00:00:00Z'));
        $this->assertSame([[], [], []], [$props['snowfallAmount']['values'], $props['windGust']['values'], $props['probabilityOfPrecipitation']['values']]);
        $periods = OpenMeteoForecast::toPeriods(['hourly' => $hourly, 'utc_offset_seconds' => 32400]);
        $this->assertSame(['', null], [$periods[0]['detailedForecast'], $periods[0]['probabilityOfPrecipitation']]);
        $this->assertNull(MetNorwayForecast::weatherCode(null));
    }

    public function testWeatherCodes()
    {
        $this->assertSame([], OpenMeteoForecast::weatherItems(2), 'Cloud cover says partly cloudy');
        $this->assertSame('freezing_rain', OpenMeteoForecast::weatherItems(66)[0]['weather']);
        $this->assertSame('Snow Showers', OpenMeteoForecast::weatherText(85));
        $this->assertSame('', OpenMeteoForecast::weatherText(null));
    }

    public function testAForecastKeptPastMidnightStartsToday()
    {
        $p = fn (string $date, string $name, bool $day) => ['name' => $name, 'startTime' => $date . ($day ? 'T06:00:00' : 'T18:00:00'), 'isDaytime' => $day];
        $kept = [$p('2027-01-10', 'Today', true), $p('2027-01-10', 'Tonight', false), $p('2027-01-11', 'Monday', true), $p('2027-01-11', 'Monday Night', false), $p('2027-01-12', 'Tuesday', true)];
        $this->assertSame(['Today', 'Tonight', 'Tuesday'], array_column(\AlbrightLabs\CanTheyMakeSnow\Classes\OpenMeteoForecast::fromToday($kept, '2027-01-11'), 'name'));
        $this->assertSame(array_column($kept, 'name'), array_column(\AlbrightLabs\CanTheyMakeSnow\Classes\OpenMeteoForecast::fromToday($kept, '2027-01-10'), 'name'));
    }

    public function testTheSevenDayOutlookIsSevenDays()
    {
        $periods = [];
        for ($i = 0; $i < 8; $i++) {
            $date = \Carbon\Carbon::parse('2027-01-10')->addDays($i)->toDateString();
            $periods[] = ['name' => 'x', 'startTime' => $date . 'T06:00:00', 'isDaytime' => true];
            $periods[] = ['name' => 'x', 'startTime' => $date . 'T18:00:00', 'isDaytime' => false];
        }
        $kept = \AlbrightLabs\CanTheyMakeSnow\Classes\OpenMeteoForecast::fromToday($periods, '2027-01-10');
        $this->assertSame([14, '2027-01-16T18:00:00'], [count($kept), end($kept)['startTime']]);
    }

    public function testADayWithoutNoaasIconGetsItsSky()
    {
        $day = fn (string $text, string $icon = '') => ['name' => 'Monday', 'startTime' => '2027-01-04T06:00:00', 'isDaytime' => true, 'temperature' => -3, 'temperatureUnit' => 'C', 'shortForecast' => $text] + ($icon ? ['icon' => $icon] : []);
        $icon = fn (array $period) => (new \AlbrightLabs\CanTheyMakeSnow\Classes\WeatherService())->parseOutlook(['properties' => ['periods' => [$period]]])[0]['icon'];
        $this->assertSame(['sun', 'partly', 'partly', 'cloud', 'snow', 'sun'], [$icon($day('Sunny')), $icon($day('Mostly Sunny')), $icon($day('Partly Cloudy')), $icon($day('Cloudy')), $icon($day('Snow Showers')), $icon($day('Sunny', 'https://api.weather.gov/icons/land/day/few?size=medium'))]);
    }
}
