<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;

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
    /** Ten fields: Open-Meteo counts a request with up to ten as one call, and more as a share more. */
    const HOURLY = ['temperature_2m', 'relative_humidity_2m', 'snowfall', 'precipitation_probability', 'weather_code',
        'cloud_cover', 'wind_speed_10m', 'wind_gusts_10m', 'visibility', 'freezing_level_height'];
    /** Part of the saved forecasts' keys: raise it when the saved shape changes (they outlive a deploy). */
    const VERSION = 2;
    /** When Open-Meteo fails, a saved forecast this old still serves; past it, MET Norway is asked. */
    const BACKUP_SECONDS = 43200;
    const TIMEOUT = 10;
    const DAYS = 8;

    /** Open-Meteo's request cost used by this instance (its X-RateLimit-Cost). */
    public float $cost = 0.0;

    public bool $degraded = false;

    /** How many forecasts this instance took from the backup (MetNorwayForecast). */
    public int $backups = 0;

    /**
     * How old a cached forecast may be before it's fetched again (OpenMeteoBudget sets it per
     * resort in the hourly refresh; null: keep any saved forecast, however old; false: a visitor's).
     */
    public int|false|null $maxAge = false;

    /** Save forecasts in the store a deploy doesn't clear: on for resorts (SnowReport), a fixed set. */
    public bool $keep = false;

    public function __construct(protected bool $staleOk = true)
    {
    }

    /** Places in one request (Open-Meteo takes up to 1,000; this keeps an answer small). It costs the same as one at a time. */
    const BATCH = 50;
    const FREE_PAUSE_SECONDS = 6;

    /** The question for one point. */
    protected static function query(float $lat, float $lon, ?float $elevationM): array
    {
        $query = [
            'latitude' => round($lat, 4), 'longitude' => round($lon, 4),
            'hourly' => implode(',', self::HOURLY),
            'forecast_days' => self::DAYS, 'timezone' => 'auto', 'timeformat' => 'unixtime',
        ];
        return $query + ($elevationM === null ? [] : ['elevation' => round($elevationM)]);
    }

    protected static function key(array $query): string
    {
        return 'openmeteo:grid:' . self::VERSION . ':' . md5(json_encode($query));
    }

    /** One place's answer as grid() saves it; null for none, or one without a single temperature. */
    protected static function data(mixed $json): ?array
    {
        if (!is_array($json) || empty($json['hourly']['time']) || !array_filter($json['hourly']['temperature_2m'] ?? [], fn ($t) => $t !== null)) {
            return null;
        }
        return ['properties' => self::toGridProps($json, Carbon::now('UTC')), 'timeZone' => $json['timezone'] ?? 'UTC', 'periods' => self::toPeriods($json)];
    }

    /**
     * Fetch the forecasts that are due for many points, up to BATCH in a request, into the store
     * grid() reads (for the hourly refresh, so 1,600 resorts finish well within the hour).
     * $points: [lat, lon, elevation in metres or null, how old a saved one may be in seconds or
     * null for any age]. A batch that fails is left to grid(), one place at a time, with its
     * fallbacks. Returns how many forecasts were saved.
     */
    public function prefetch(array $points): int
    {
        $store = $this->keep ? OpenMeteoBudget::store() : Cache::store();
        $due = [];
        foreach ($points as [$lat, $lon, $elevationM, $maxAge]) {
            $query = self::query($lat, $lon, $elevationM);
            $key = self::key($query);
            $saved = $store->get($key);
            if (!$saved || ($maxAge !== null && now()->timestamp - $saved['at'] >= $maxAge)) {
                // Points without a height ask for the model's own, so they go together.
                $due[isset($query['elevation']) ? 'at height' : 'as is'][$key] = $query;
            }
        }
        $count = 0;
        foreach ($due as $queries) {
            foreach (array_chunk($queries, self::BATCH, true) as $chunk) {
                if (OpenMeteoBudget::paused()) {
                    return $count;
                }
                if ($count && !OpenMeteoBudget::paid()) {
                    sleep(self::FREE_PAUSE_SECONDS); // the free plan's 600 a minute
                }
                $query = reset($chunk);
                foreach (['latitude', 'longitude', 'elevation'] as $field) {
                    if (isset($query[$field])) {
                        $query[$field] = implode(',', array_column($chunk, $field));
                    }
                }
                $response = OpenMeteoBudget::ask($query, self::TIMEOUT * 3, $this->cost);
                $json = $response?->successful() ? $response->json() : null;
                // One place comes back by itself, several as a list in the order asked.
                $answers = count($chunk) === 1 ? [$json] : $json;
                if (!is_array($answers) || !array_is_list($answers) || count($answers) !== count($chunk)) {
                    continue;
                }
                foreach (array_keys($chunk) as $i => $key) {
                    if ($data = self::data($answers[$i])) {
                        $store->put($key, ['at' => now()->timestamp, 'data' => $data], OpenMeteoBudget::KEEP_SECONDS);
                        $count++;
                    }
                }
            }
        }
        return $count;
    }

    /**
     * The forecast for a point at an elevation (null: Open-Meteo's own
     * terrain height) as ['ok', 'error', 'data' => ['properties' => NOAA-style
     * gridpoint properties, 'timeZone', 'periods' => NOAA-style /forecast periods,
     * and 'sourceName' when it's the backup's (MetNorwayForecast)]].
     */
    public function grid(float $lat, float $lon, ?float $elevationM = null): array
    {
        $query = self::query($lat, $lon, $elevationM);
        $key = self::key($query);
        $store = $this->keep ? OpenMeteoBudget::store() : Cache::store();
        $saved = $store->get($key);
        $maxAge = $this->maxAge === false ? OpenMeteoBudget::visitorAge() : $this->maxAge;
        if ($saved && ($maxAge === null || now()->timestamp - $saved['at'] < $maxAge)) {
            return ['ok' => true, 'error' => null, 'data' => $saved['data']];
        }

        $response = OpenMeteoBudget::ask($query, self::TIMEOUT, $this->cost);
        $json = $response?->successful() ? $response->json() : null;

        // (An answer without a single temperature is no forecast: it mustn't replace a saved one.)
        if ($data = self::data($json)) {
            $store->put($key, ['at' => now()->timestamp, 'data' => $data], OpenMeteoBudget::KEEP_SECONDS);
            return ['ok' => true, 'error' => null, 'data' => $data];
        }
        $this->degraded = true;
        $age = $saved ? now()->timestamp - $saved['at'] : null;
        if ($saved && $this->staleOk && $age < self::BACKUP_SECONDS) {
            return ['ok' => true, 'error' => null, 'data' => $saved['data']];
        }
        // Down for half a day (or nothing saved): the backup, without snow amounts.
        if (!$saved || $age >= self::BACKUP_SECONDS) {
            $data = $this->backup($lat, $lon, $elevationM ?? ($saved['data']['properties']['elevation']['value'] ?? null), $saved['data']['timeZone'] ?? null);
            if ($data) {
                $this->backups++;
                return ['ok' => true, 'error' => null, 'data' => $data];
            }
        }
        if ($this->staleOk && $saved) {
            return ['ok' => true, 'error' => null, 'data' => $saved['data']];
        }
        return ['ok' => false, 'error' => 'unavailable', 'data' => null];
    }

    /** MET Norway's forecast, saved for half an hour so an outage doesn't ask it on every page view. */
    protected function backup(float $lat, float $lon, ?float $elevationM, ?string $timeZone): ?array
    {
        $timeZone ??= (string) \AlbrightLabs\CanTheyMakeSnow\Models\Resort::isEnabled()->whereNotNull('time_zone')
            ->orderByRaw('ABS(lat - ?) + ABS(lon - ?)', [$lat, $lon])->value('time_zone') ?: 'UTC';
        $key = 'metno:grid:' . md5(json_encode([round($lat, 4), round($lon, 4), $elevationM]));
        if ($data = Cache::get($key)) {
            return $data;
        }
        $data = MetNorwayForecast::grid($lat, $lon, $elevationM, $timeZone);
        if ($data) {
            Cache::put($key, $data, 1800);
        }
        return $data;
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
            // Feels like: the wind chill from its temperature and wind, as in "Should I go?".
            'windChill' => ['uom' => 'wmoUnit:degC', 'values' => self::windChill($h)],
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

    /** Hourly wind chill (°C) as gridpoint values. */
    protected static function windChill(array $h): array
    {
        $values = [];
        foreach ($h['time'] as $i => $t) {
            if (isset($h['temperature_2m'][$i], $h['wind_speed_10m'][$i])) {
                $values[] = ['validTime' => gmdate('Y-m-d\TH:i:s', (int) $t) . '+00:00/PT1H',
                    'value' => round(DayVerdict::windChill((float) $h['temperature_2m'][$i], (float) $h['wind_speed_10m'][$i] / 1.609344), 1)];
            }
        }
        return $values;
    }

    /**
     * Each local day's high, low, snow (cm), most severe weather code and highest chance of
     * precipitation, from the hours. Open-Meteo's own daily fields would take the request past
     * ten; its snow, code and chance are the same as these, and its highs and lows are within
     * about a degree (it reads them between the hours). ['Y-m-d' => [max, min, snow, code, pop]].
     */
    public static function daily(array $json): array
    {
        $h = $json['hourly'] ?? [];
        $offset = (int) ($json['utc_offset_seconds'] ?? 0);
        $days = [];
        foreach ($h['time'] ?? [] as $i => $t) {
            $days[gmdate('Y-m-d', (int) $t + $offset)][] = $i;
        }
        $pick = fn (string $field, array $hours) => array_values(array_filter(array_map(fn ($i) => $h[$field][$i] ?? null, $hours), fn ($v) => $v !== null));
        return array_map(function ($hours) use ($pick) {
            $of = fn (string $field, callable $f) => ($v = $pick($field, $hours)) ? $f($v) : null;
            return [
                'max' => $of('temperature_2m', 'max'), 'min' => $of('temperature_2m', 'min'),
                'snow' => $of('snowfall', fn ($v) => round(array_sum($v), 2)),
                'code' => $of('weather_code', 'max'), 'pop' => $of('precipitation_probability', 'max'),
            ];
        }, $days);
    }

    /**
     * Each day → NOAA-style /forecast periods (a day and its night), for
     * WeatherService::parseOutlook(). Snow is written the way NOAA words it
     * ("New snow accumulation of around 3 inches possible").
     */
    public static function toPeriods(array $json): array
    {
        $periods = [];
        foreach (self::daily($json) as $date => $d) {
            $local = Carbon::parse($date, 'UTC');
            $i = intdiv(count($periods), 2);
            $name = $i === 0 ? 'Today' : $local->format('l');
            $code = $d['code'] === null ? null : (int) $d['code'];
            $snowIn = ($d['snow'] ?? 0) / 2.54;
            $detail = '';
            if ($snowIn >= 0.1) {
                $detail = $snowIn < 1 ? 'New snow accumulation of less than one inch possible.'
                    : 'New snow accumulation of around ' . (int) round($snowIn) . ' inches possible.';
            }
            $pop = $d['pop'] === null ? null : ['unitCode' => 'wmoUnit:percent', 'value' => (int) $d['pop']];
            $periods[] = [
                'name' => $name, 'startTime' => "{$date}T06:00:00", 'isDaytime' => true,
                'temperature' => $d['max'], 'temperatureUnit' => 'C',
                'shortForecast' => self::weatherText($code), 'detailedForecast' => $detail,
                'probabilityOfPrecipitation' => $pop,
            ];
            $periods[] = [
                'name' => ($i === 0 ? 'Tonight' : $local->format('l') . ' Night'), 'startTime' => "{$date}T18:00:00", 'isDaytime' => false,
                'temperature' => $d['min'], 'temperatureUnit' => 'C',
                'shortForecast' => self::weatherText($code), 'detailedForecast' => '',
                'probabilityOfPrecipitation' => null,
            ];
        }
        return $periods;
    }

    /**
     * toPeriods() from today on: a forecast kept past midnight still starts with yesterday, named
     * "Today" when it was fetched.
     */
    public static function fromToday(array $periods, string $today): array
    {
        // Seven days, as the outlook's title says: the days after are the snow outlook's.
        $periods = array_slice(array_values(array_filter($periods, fn ($p) => substr($p['startTime'] ?? '', 0, 10) >= $today)), 0, 14);
        foreach ($periods as $i => $p) {
            if (substr($p['startTime'], 0, 10) === $today) {
                $periods[$i]['name'] = $p['isDaytime'] ? 'Today' : 'Tonight';
            }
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
            in_array($code, [68, 69], true) => ['sleet', null],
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
            in_array($code, [68, 69], true) => 'Rain And Snow',
            in_array($code, [80, 81, 82], true) => 'Rain Showers',
            in_array($code, [85, 86], true) => 'Snow Showers',
            in_array($code, [95, 96, 99], true) => 'Thunderstorms',
            default => '',
        };
    }
}
