<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use AlbrightLabs\CanTheyMakeSnow\Models\ResortHour;

/**
 * Everything a resort forecast adds to the history, in one call (page
 * lookups, ctms:refresh-resorts and the alerts run all use it):
 * - the hourly log (ResortHour), later hours overwriting earlier forecasts;
 * - the nearest station's latest reading, a measurement to set beside them;
 * - the day's first 7-day outlook, kept as issued, so forecasts can later
 *   be compared with what the hourly log recorded.
 */
class ResortHistory
{
    const OBSERVATIONS = 'albrightlabs_cantheymakesnow_resort_observations';
    const SNAPSHOTS = 'albrightlabs_cantheymakesnow_forecast_snapshots';
    const LOOKUP_DAYS = 'albrightlabs_cantheymakesnow_resort_lookup_days';

    /**
     * Crawlers and link previews: not counted as people viewing a resort.
     */
    const BOT_PATTERN = '/bot|crawl|spider|slurp|preview|fetch|scan|monitor|curl|wget|python|headless|lighthouse/i';

    public static function record(int $resortId, array $result, ?Carbon $now = null): void
    {
        $now = $now ?: Carbon::now('UTC');
        self::retryOnDeadlock(fn () => ResortHour::logFrom($resortId, $result, $now));

        if ($row = self::observationRow($resortId, $result)) {
            self::retryOnDeadlock(fn () => DB::table(self::OBSERVATIONS)->upsert([$row + ['created_at' => $now, 'updated_at' => $now]], ['resort_id', 'observed_at'], ['updated_at']));
        }
        if ($rows = self::snapshotRows($resortId, $result, $now)) {
            self::retryOnDeadlock(fn () => DB::table(self::SNAPSHOTS)->insertOrIgnore(array_map(fn ($r) => $r + ['created_at' => $now], $rows)));
        }
    }

    /**
     * The refresh, the priority pass and visitors' lookups can write the same
     * resort's hours at once; MySQL then picks one write to abort (deadlock,
     * SQLSTATE 40001). Run it again, up to three times, a moment later.
     */
    public static function retryOnDeadlock(callable $write): void
    {
        retry(3, $write, fn (int $attempt) => 100 * $attempt + random_int(0, 100), function ($e) {
            return $e instanceof \Illuminate\Database\QueryException
                && ($e->getCode() === '40001' || str_contains($e->getMessage(), 'Deadlock found'));
        });
    }

    /**
     * One page view of a resort on its local date, unless the visitor is a crawler.
     */
    public static function countLookup(int $resortId, ?string $timeZone, ?string $userAgent, ?Carbon $now = null): void
    {
        if (self::isBot($userAgent)) {
            return;
        }
        $date = ($now ?: Carbon::now('UTC'))->copy()->setTimezone($timeZone ?: 'America/New_York')->toDateString();
        DB::table(self::LOOKUP_DAYS)->upsert(
            [['resort_id' => $resortId, 'date' => $date, 'lookups' => 1]],
            ['resort_id', 'date'],
            ['lookups' => DB::raw('lookups + 1')]
        );
    }

    public static function isBot(?string $userAgent): bool
    {
        return !$userAgent || preg_match(self::BOT_PATTERN, $userAgent) === 1;
    }

    /**
     * The station reading in a result, as a row, or null without one.
     */
    public static function observationRow(int $resortId, array $result): ?array
    {
        $o = $result['observation'] ?? null;
        if (!$o || empty($o['time'])) {
            return null;
        }
        $whole = fn ($v) => $v === null ? null : (int) round((float) $v);
        return [
            'resort_id' => $resortId,
            'observed_at' => $o['time']->copy()->utc()->toDateTimeString(),
            'station_id' => $o['stationId'] ?? null,
            'station_name' => isset($o['stationName']) ? mb_substr($o['stationName'], 0, 255) : null,
            'temp_c' => isset($o['tempC']) ? round((float) $o['tempC'], 2) : null,
            'rh' => isset($o['rh']) ? round((float) $o['rh'], 2) : null,
            'wind_mph' => $whole($o['windMph'] ?? null),
            'gust_mph' => $whole($o['gustMph'] ?? null),
            'text' => isset($o['text']) ? mb_substr($o['text'], 0, 255) : null,
        ];
    }

    /**
     * The result's day-by-day outlook as snapshot rows, issued on the
     * resort's local date. Stored with insertOrIgnore, so each day keeps
     * its first forecast.
     */
    public static function snapshotRows(int $resortId, array $result, Carbon $now): array
    {
        $issued = $now->copy()->setTimezone($result['timeZone'] ?? 'America/New_York')->toDateString();
        // "Should I go?" for each of those days, where the resort has one.
        $rated = array_column($result['resort']['verdict']['days'] ?? [], null, 'date');
        return array_map(fn ($d) => [
            'resort_id' => $resortId,
            'issued_on' => $issued,
            'target_date' => $d['date'],
            'sm_hours' => (int) $d['smHours'],
            'great_hours' => (int) $d['greatHours'],
            'coldest_wb' => $d['coldestWb'],
            'snow_in' => $d['snowIn'],
            'high_c' => $d['highC'],
            'low_c' => $d['lowC'],
            'hours_covered' => (int) $d['hoursCovered'],
            'rating' => $rated[$d['date']]['rating'] ?? null,
            'score' => $rated[$d['date']]['score'] ?? null,
        ], $result['daily'] ?? []);
    }
}
