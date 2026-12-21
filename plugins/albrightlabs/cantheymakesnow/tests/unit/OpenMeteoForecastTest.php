<?php

use Carbon\Carbon;
use PHPUnit\Framework\TestCase;
use AlbrightLabs\CanTheyMakeSnow\Classes\OpenMeteoForecast;
use AlbrightLabs\CanTheyMakeSnow\Classes\WeatherService;

require_once __DIR__ . '/../../classes/NoaaClient.php';
require_once __DIR__ . '/../../classes/OpenMeteoForecast.php';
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
                'apparent_temperature' => array_fill(0, 48, -11.0),
                'snowfall' => array_map(fn ($h) => $h < 6 ? 1.0 : 0.0, $hours), // cm per hour
                'precipitation_probability' => array_fill(0, 48, 80),
                'weather_code' => array_fill(0, 48, 73),
                'cloud_cover' => array_fill(0, 48, 100),
                'wind_speed_10m' => array_fill(0, 48, 20.0),
                'wind_gusts_10m' => array_fill(0, 48, 40.0),
            ],
            'daily' => [
                'time' => [$t0 + 28800, $t0 + 28800 + 86400],
                'temperature_2m_max' => [-4.0, -2.0],
                'temperature_2m_min' => [-9.0, -8.0],
                'snowfall_sum' => [15.24, 0.5],
                'weather_code' => [73, 3],
                'precipitation_probability_max' => [90, 20],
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

    public function testDailyValuesBecomeOutlookPeriodsWithNoaasSnowWording()
    {
        $periods = OpenMeteoForecast::toPeriods($this->json());
        $this->assertSame(['Today', 'Tonight'], [$periods[0]['name'], $periods[1]['name']]);
        $this->assertSame('2026-12-16', substr($periods[0]['startTime'], 0, 10), 'Local date');
        $this->assertSame('New snow accumulation of around 6 inches possible.', $periods[0]['detailedForecast']);
        $this->assertSame('New snow accumulation of less than one inch possible.', $periods[2]['detailedForecast']);

        $days = (new WeatherService())->parseOutlook(['properties' => ['periods' => $periods]]);
        $this->assertSame(['lo' => 6.0, 'hi' => 6.0], $days[0]['snow']);
        $this->assertEqualsWithDelta(-4.0, $days[0]['highC'], 0.01);
        $this->assertEqualsWithDelta(-9.0, $days[0]['lowC'], 0.01);
        $this->assertSame('snow', $days[0]['icon']);
        $this->assertSame([90, true], [$days[0]['precipPct'], $days[0]['snowWord']]);
    }

    public function testWeatherCodes()
    {
        $this->assertSame([], OpenMeteoForecast::weatherItems(2), 'Cloud cover says partly cloudy');
        $this->assertSame('freezing_rain', OpenMeteoForecast::weatherItems(66)[0]['weather']);
        $this->assertSame('Snow Showers', OpenMeteoForecast::weatherText(85));
        $this->assertSame('', OpenMeteoForecast::weatherText(null));
    }
}
