<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

use Carbon\Carbon;
use Illuminate\Support\Facades\Http;

/**
 * The backup outside the US: MET Norway's Locationforecast (free, worldwide, api.met.no),
 * reshaped like OpenMeteoForecast::grid(). Only asked when Open-Meteo fails and there's no
 * saved forecast younger than OpenMeteoForecast::BACKUP_SECONDS.
 *
 * Outside the Nordics it gives no snowfall amount, gusts or chance of precipitation, so those
 * are left out (shown as missing, never as 0). Hourly for the first days, then every 6 hours.
 *
 * Terms (api.met.no/doc/TermsOfService): identify the site in the User-Agent, at most 4
 * decimals, under 20 requests a second, credit "Data from MET Norway" (NLOD and CC BY 4.0).
 */
class MetNorwayForecast
{
    const URL = 'https://api.met.no/weatherapi/locationforecast/2.0/complete';
    const NAME = 'MET Norway';
    const TIMEOUT = 10;

    /** The forecast for a point, or null when it can't be had. $timeZone: the place's, which MET Norway doesn't give. */
    public static function grid(float $lat, float $lon, ?float $elevationM, string $timeZone): ?array
    {
        $query = ['lat' => round($lat, 4), 'lon' => round($lon, 4)] + ($elevationM === null ? [] : ['altitude' => (int) round($elevationM)]);
        try {
            $response = Http::withHeaders(['User-Agent' => NoaaClient::USER_AGENT])->timeout(self::TIMEOUT)->get(self::URL, $query);
            $json = $response->successful() ? $response->json() : null;
        } catch (\Throwable $e) {
            return null;
        }
        $series = is_array($json) ? ($json['properties']['timeseries'] ?? null) : null;
        if (!$series || !is_array($series)) {
            return null;
        }
        $elevation = $elevationM ?? (isset($json['geometry']['coordinates'][2]) ? (float) $json['geometry']['coordinates'][2] : null);
        $hourly = self::hourly($series);
        return [
            'properties' => OpenMeteoForecast::toGridProps(['hourly' => $hourly, 'elevation' => $elevation], Carbon::now('UTC')),
            'timeZone' => $timeZone,
            'periods' => OpenMeteoForecast::toPeriods(['hourly' => $hourly, 'utc_offset_seconds' => Carbon::now($timeZone)->getOffset()]),
            'sourceName' => self::NAME,
        ];
    }

    /**
     * MET Norway's time steps as Open-Meteo's hourly arrays (its field names and units), each
     * 6-hour step filling its hours. Fields it doesn't have are absent.
     */
    public static function hourly(array $series): array
    {
        $out = ['time' => [], 'temperature_2m' => [], 'relative_humidity_2m' => [], 'cloud_cover' => [], 'wind_speed_10m' => [], 'weather_code' => []];
        $count = count($series);
        foreach ($series as $i => $step) {
            $at = strtotime($step['time'] ?? '');
            $now = $step['data']['instant']['details'] ?? [];
            if (!$at || !isset($now['air_temperature'], $now['relative_humidity'])) {
                continue;
            }
            // As many days as Open-Meteo's.
            if ($out['time'] && $at >= $out['time'][0] + OpenMeteoForecast::DAYS * 86400) {
                break;
            }
            $next = $i + 1 < $count ? (int) strtotime($series[$i + 1]['time'] ?? '') : 0;
            $hours = $next > $at ? min(6, max(1, intdiv($next - $at, 3600))) : 1;
            $symbol = $step['data']['next_1_hours']['summary']['symbol_code'] ?? $step['data']['next_6_hours']['summary']['symbol_code'] ?? null;
            for ($h = 0; $h < $hours; $h++) {
                $out['time'][] = $at + $h * 3600;
                $out['temperature_2m'][] = (float) $now['air_temperature'];
                $out['relative_humidity_2m'][] = (float) $now['relative_humidity'];
                $out['cloud_cover'][] = isset($now['cloud_area_fraction']) ? (float) $now['cloud_area_fraction'] : null;
                $out['wind_speed_10m'][] = isset($now['wind_speed']) ? (float) $now['wind_speed'] * 3.6 : null;
                $out['weather_code'][] = self::weatherCode($symbol);
            }
        }
        return $out;
    }

    /** MET Norway's symbol ("lightsnowshowers_day", "heavyrainandthunder") as the nearest WMO weather code. */
    public static function weatherCode(?string $symbol): ?int
    {
        $s = strtolower(preg_replace('/_.*$/', '', (string) $symbol));
        $level = str_starts_with($s, 'light') ? 0 : (str_starts_with($s, 'heavy') ? 2 : 1);
        return match (true) {
            $s === '' => null,
            str_contains($s, 'thunder') => 95,
            str_contains($s, 'sleet') => $level === 2 ? 69 : 68,
            str_contains($s, 'snowshowers') => $level === 2 ? 86 : 85,
            str_contains($s, 'snow') => [71, 73, 75][$level],
            str_contains($s, 'rainshowers') => [80, 81, 82][$level],
            str_contains($s, 'rain') => [61, 63, 65][$level],
            $s === 'fog' => 45,
            $s === 'cloudy' => 3,
            $s === 'partlycloudy' => 2,
            $s === 'fair' => 1,
            $s === 'clearsky' => 0,
            default => null,
        };
    }
}
