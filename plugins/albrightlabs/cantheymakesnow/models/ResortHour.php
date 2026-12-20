<?php namespace AlbrightLabs\CanTheyMakeSnow\Models;

use Carbon\Carbon;
use Model;

/**
 * ResortHour Model: the season's history, one row per resort per hour.
 *
 * Each time a resort's forecast is fetched (a lookup, the alerts run or
 * ctms:refresh-resorts), the current hour and the next few are written,
 * and later fetches overwrite them. So once an hour has passed, its row
 * holds the shortest-range forecast for it: close to what happened, but
 * still NOAA's forecast, not an observation.
 */
class ResortHour extends Model
{
    public $table = 'albrightlabs_cantheymakesnow_resort_hours';

    /**
     * Hours after the current one to write. Every resort is rechecked
     * every hour (RefreshResorts), so this overlaps the next fetch.
     */
    const LOG_AHEAD_HOURS = 3;

    public $dates = ['hour'];

    public $belongsTo = [
        'resort' => Resort::class,
    ];

    /**
     * Write (or overwrite) this result's hours for a resort.
     */
    public static function logFrom(int $resortId, array $result, ?Carbon $now = null): void
    {
        $rows = self::rowsFrom($resortId, $result, $now ?: Carbon::now('UTC'));
        if ($rows) {
            static::upsert($rows, ['resort_id', 'hour'], array_values(array_diff(array_keys($rows[0]), ['resort_id', 'hour'])));
        }
    }

    /**
     * The logged hours before now (the last $hours), for "Should I go?": [unix hour =>
     * tempC (base), snowIn, making (either height cold enough to make snow)].
     */
    public static function recent(int $resortId, Carbon $now, int $hours = 80): array
    {
        $to = $now->copy()->utc()->startOfHour();
        return static::where('resort_id', $resortId)
            ->whereBetween('hour', [$to->copy()->subHours($hours)->toDateTimeString(), $to->copy()->subHour()->toDateTimeString()])
            ->get(['hour', 'base_temp_c', 'snow_in', 'base_wet_bulb', 'summit_wet_bulb'])
            ->mapWithKeys(fn ($r) => [Carbon::parse($r->getRawOriginal('hour'), 'UTC')->timestamp => [
                'tempC' => $r->base_temp_c === null ? null : (float) $r->base_temp_c,
                'snowIn' => $r->snow_in === null ? null : (float) $r->snow_in,
                'making' => collect([$r->base_wet_bulb, $r->summit_wet_bulb])->filter(fn ($wb) => $wb !== null)
                    ->contains(fn ($wb) => (float) $wb < \AlbrightLabs\CanTheyMakeSnow\Classes\WeatherService::SNOWMAKING_THRESHOLD_C),
            ]])->all();
    }

    /**
     * The rows logFrom() writes: the current hour and the next
     * LOG_AHEAD_HOURS, with base and summit wet-bulb, air temperature (°C)
     * and humidity (%), new snow (inches), and the base's wind, gusts (mph)
     * and chance of precipitation (%). Hours missing from the forecast are
     * skipped; anything NOAA leaves out is null.
     */
    public static function rowsFrom(int $resortId, array $result, Carbon $now): array
    {
        $points = function (?array $zone) {
            $byHour = [];
            foreach ($zone['hourly'] ?? [] as $point) {
                $byHour[$point['time']->timestamp] = $point;
            }
            return $byHour;
        };
        $base = $points($result['zones']['base'] ?? ['hourly' => $result['hourly'] ?? []]);
        $summit = $points($result['zones']['summit'] ?? null);
        $extras = $result['hourlyExtras'] ?? [];
        $snow = $result['snow']['hourly'] ?? null;
        $round = fn ($value, int $places) => $value === null ? null : round((float) $value, $places);

        $rows = [];
        $first = $now->copy()->utc()->startOfHour()->timestamp;
        for ($i = 0; $i <= self::LOG_AHEAD_HOURS; $i++) {
            $t = $first + $i * 3600;
            if (!isset($base[$t])) {
                continue;
            }
            $rows[] = [
                'resort_id' => $resortId,
                'hour' => Carbon::createFromTimestampUTC($t)->toDateTimeString(),
                'base_wet_bulb' => $round($base[$t]['wetBulbC'], 2),
                'summit_wet_bulb' => $round($summit[$t]['wetBulbC'] ?? null, 2),
                'snow_in' => $snow === null ? null : $round($snow[$t] ?? 0.0, 2),
                'base_temp_c' => $round($base[$t]['tempC'] ?? null, 2),
                'base_rh' => $round($base[$t]['rh'] ?? null, 2),
                'summit_temp_c' => $round($summit[$t]['tempC'] ?? null, 2),
                'summit_rh' => $round($summit[$t]['rh'] ?? null, 2),
                'wind_mph' => $extras[$t]['windMph'] ?? null,
                'gust_mph' => $extras[$t]['gustMph'] ?? null,
                'precip_pct' => $extras[$t]['precipPct'] ?? null,
            ];
        }
        return $rows;
    }
}
