<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Forecasts outside NOAA's coverage (Canada first) from Open-Meteo, reshaped
 * into NOAA's gridpoint and /forecast formats, so the rest of the pipeline
 * (wet-bulb from temperature and humidity at the forecast's elevation,
 * snowmaking windows, snow totals and storms, the 7-day outlook) runs
 * unchanged and every resort is judged the same way.
 *
 * Open-Meteo's free API is for non-commercial use (memory note
 * international-and-outlook); data CC BY 4.0, credited on the page.
 */
class OpenMeteoForecast
{
    const URL = 'https://api.open-meteo.com/v1/forecast';
    /** The models update every 1–6 hours; the hourly recompute moves a cached series on to the new hour. */
    const CACHE_SECONDS = 7200;
    const STALE_SECONDS = 21600;
    const TIMEOUT = 10;
    const DAYS = 8;

    /** Open-Meteo's request cost used by this instance (its X-RateLimit-Cost). */
    public float $cost = 0.0;

    public bool $degraded = false;

    /**
     * How old a cached forecast may be before it's fetched again (OpenMeteoBudget sets it per
     * resort in the hourly refresh; null: keep any saved forecast, however old).
     */
    public ?int $maxAge = OpenMeteoBudget::VISITOR_SECONDS;

    public function __construct(protected bool $staleOk = true)
    {
    }

    /**
     * The forecast for a point at an elevation (null: Open-Meteo's own
     * terrain height) as ['ok', 'error', 'data' => ['properties' => NOAA-style
     * gridpoint properties, 'timeZone', 'periods' => NOAA-style /forecast periods]].
     */
    public function grid(float $lat, float $lon, ?float $elevationM = null): array
    {
        $query = [
            'latitude' => round($lat, 4), 'longitude' => round($lon, 4),
            'hourly' => 'temperature_2m,relative_humidity_2m,apparent_temperature,snowfall,precipitation_probability,weather_code,cloud_cover,wind_speed_10m,wind_gusts_10m,visibility,freezing_level_height',
            'daily' => 'temperature_2m_max,temperature_2m_min,snowfall_sum,weather_code,precipitation_probability_max',
            'forecast_days' => self::DAYS, 'timezone' => 'auto', 'timeformat' => 'unixtime',
        ];
        if ($elevationM !== null) {
            $query['elevation'] = round($elevationM);
        }
        $key = 'openmeteo:grid:' . md5(json_encode($query));
        $saved = Cache::get($key);
        if ($saved && ($this->maxAge === null || now()->timestamp - $saved['at'] < $this->maxAge)) {
            return ['ok' => true, 'error' => null, 'data' => $saved['data']];
        }

        $json = null;
        try {
            $response = Http::withHeaders(['User-Agent' => NoaaClient::USER_AGENT])->timeout(self::TIMEOUT)->get(self::URL, $query);
            $cost = (float) ($response->header('X-RateLimit-Cost') ?: 1);
            $this->cost += $cost;
            OpenMeteoBudget::add($cost);
            $json = $response->successful() ? $response->json() : null;
        } catch (\Throwable $e) {
            $json = null;
        }

        if (is_array($json) && !empty($json['hourly']['time'])) {
            $data = [
                'properties' => self::toGridProps($json, Carbon::now('UTC')),
                'timeZone' => $json['timezone'] ?? 'UTC',
                'periods' => self::toPeriods($json),
            ];
            Cache::put($key, ['at' => now()->timestamp, 'data' => $data], OpenMeteoBudget::KEEP_SECONDS);
            return ['ok' => true, 'error' => null, 'data' => $data];
        }
        $this->degraded = true;
        if ($this->staleOk && $saved) {
            return ['ok' => true, 'error' => null, 'data' => $saved['data']];
        }
        return ['ok' => false, 'error' => 'unavailable', 'data' => null];
    }

    /**
     * Open-Meteo's hourly arrays → NOAA gridpoint properties: values lists of
     * ['validTime' => 'ISO/PT1H', 'value'] with NOAA's units (°C, %, mm,
     * km/h) and the forecast elevation.
     */
    public static function toGridProps(array $json, Carbon $fetched): array
    {
        $h = $json['hourly'];
        $times = $h['time'];
        $series = function (string $field, callable $map = null) use ($h, $times) {
            $values = [];
            foreach ($times as $i => $t) {
                $v = $h[$field][$i] ?? null;
                if ($v === null) {
                    continue;
                }
                $values[] = ['validTime' => gmdate('Y-m-d\TH:i:s', (int) $t) . '+00:00/PT1H', 'value' => $map ? $map($v) : $v];
            }
            return $values;
        };
        return [
            'updateTime' => $fetched->toIso8601String(),
            'elevation' => ['unitCode' => 'wmoUnit:m', 'value' => isset($json['elevation']) ? (float) $json['elevation'] : null],
            'temperature' => ['uom' => 'wmoUnit:degC', 'values' => $series('temperature_2m')],
            'relativeHumidity' => ['uom' => 'wmoUnit:percent', 'values' => $series('relative_humidity_2m')],
            'apparentTemperature' => ['uom' => 'wmoUnit:degC', 'values' => $series('apparent_temperature')],
            // Open-Meteo snowfall is centimetres per hour; NOAA's snowfallAmount is millimetres.
            'snowfallAmount' => ['uom' => 'wmoUnit:mm', 'values' => $series('snowfall', fn ($cm) => $cm * 10)],
            'probabilityOfPrecipitation' => ['uom' => 'wmoUnit:percent', 'values' => $series('precipitation_probability')],
            'skyCover' => ['uom' => 'wmoUnit:percent', 'values' => $series('cloud_cover')],
            'windSpeed' => ['uom' => 'wmoUnit:km_h-1', 'values' => $series('wind_speed_10m')],
            'windGust' => ['uom' => 'wmoUnit:km_h-1', 'values' => $series('wind_gusts_10m')],
            'visibility' => ['uom' => 'wmoUnit:m', 'values' => $series('visibility')],
            // Snow usually reaches about 300 m below the freezing level.
            'snowLevel' => ['uom' => 'wmoUnit:m', 'values' => $series('freezing_level_height', fn ($m) => max(0, $m - 300))],
            'weather' => ['values' => $series('weather_code', fn ($code) => self::weatherItems((int) $code))],
        ];
    }

    /**
     * Open-Meteo's daily values → NOAA-style /forecast periods (a day and its
     * night), for WeatherService::parseOutlook(). Snow is written the way NOAA
     * words it ("New snow accumulation of around 3 inches possible").
     */
    public static function toPeriods(array $json): array
    {
        $d = $json['daily'] ?? [];
        $offset = (int) ($json['utc_offset_seconds'] ?? 0);
        $periods = [];
        foreach ($d['time'] ?? [] as $i => $t) {
            $local = Carbon::createFromTimestampUTC((int) $t + $offset);
            $date = $local->format('Y-m-d');
            $name = $i === 0 ? 'Today' : $local->format('l');
            $code = isset($d['weather_code'][$i]) ? (int) $d['weather_code'][$i] : null;
            $snowIn = isset($d['snowfall_sum'][$i]) ? $d['snowfall_sum'][$i] / 2.54 : 0.0;
            $detail = '';
            if ($snowIn >= 0.1) {
                $detail = $snowIn < 1 ? 'New snow accumulation of less than one inch possible.'
                    : 'New snow accumulation of around ' . (int) round($snowIn) . ' inches possible.';
            }
            $pop = isset($d['precipitation_probability_max'][$i]) ? ['unitCode' => 'wmoUnit:percent', 'value' => (int) $d['precipitation_probability_max'][$i]] : null;
            $periods[] = [
                'name' => $name, 'startTime' => "{$date}T06:00:00", 'isDaytime' => true,
                'temperature' => $d['temperature_2m_max'][$i] ?? null, 'temperatureUnit' => 'C',
                'shortForecast' => self::weatherText($code), 'detailedForecast' => $detail,
                'probabilityOfPrecipitation' => $pop,
            ];
            $periods[] = [
                'name' => ($i === 0 ? 'Tonight' : $local->format('l') . ' Night'), 'startTime' => "{$date}T18:00:00", 'isDaytime' => false,
                'temperature' => $d['temperature_2m_min'][$i] ?? null, 'temperatureUnit' => 'C',
                'shortForecast' => self::weatherText($code), 'detailedForecast' => '',
                'probabilityOfPrecipitation' => null,
            ];
        }
        return $periods;
    }

    /**
     * A WMO weather code (Open-Meteo's weather_code) as NOAA weather items,
     * for WeatherService::describeWeather() and weatherIcon(). Clear and
     * cloudy codes give none: the sky cover says those.
     */
    public static function weatherItems(int $code): array
    {
        [$weather, $intensity] = match (true) {
            in_array($code, [45, 48], true) => ['fog', null],
            in_array($code, [51, 53, 55], true) => ['drizzle', [51 => 'light', 53 => 'moderate', 55 => 'heavy'][$code]],
            in_array($code, [56, 57], true) => ['freezing_drizzle', null],
            in_array($code, [61, 63, 65], true) => ['rain', [61 => 'light', 63 => 'moderate', 65 => 'heavy'][$code]],
            in_array($code, [66, 67], true) => ['freezing_rain', null],
            in_array($code, [71, 73, 75, 77], true) => ['snow', [71 => 'light', 73 => 'moderate', 75 => 'heavy', 77 => 'light'][$code]],
            in_array($code, [80, 81, 82], true) => ['rain_showers', null],
            in_array($code, [85, 86], true) => ['snow_showers', $code === 86 ? 'heavy' : null],
            in_array($code, [95, 96, 99], true) => ['thunderstorms', null],
            default => [null, null],
        };
        return $weather ? [['coverage' => null, 'weather' => $weather, 'intensity' => $intensity]] : [];
    }

    /** A WMO weather code in NOAA's short-forecast wording ("Light Snow", "Partly Cloudy"). */
    public static function weatherText(?int $code): string
    {
        return match (true) {
            $code === null => '',
            $code === 0 => 'Sunny',
            $code === 1 => 'Mostly Sunny',
            $code === 2 => 'Partly Cloudy',
            $code === 3 => 'Cloudy',
            in_array($code, [45, 48], true) => 'Fog',
            in_array($code, [51, 53, 55], true) => 'Drizzle',
            in_array($code, [56, 57, 66, 67], true) => 'Freezing Rain',
            $code === 61 => 'Light Rain',
            in_array($code, [63, 65], true) => 'Rain',
            in_array($code, [71, 77], true) => 'Light Snow',
            in_array($code, [73, 75], true) => 'Snow',
            in_array($code, [80, 81, 82], true) => 'Rain Showers',
            in_array($code, [85, 86], true) => 'Snow Showers',
            in_array($code, [95, 96, 99], true) => 'Thunderstorms',
            default => '',
        };
    }
}
