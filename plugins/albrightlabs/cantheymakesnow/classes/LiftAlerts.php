<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Lift and terrain alerts (R6). ctms:refresh-status logs, per resort and
 * local day, every lift and trail seen open (record()). An alert is due when
 * today, compared with the previous LOOKBACK_DAYS logged days:
 *
 * - lifts are running and none were (opening, or reopening after a spell);
 * - a lift is running that didn't run on any of them; or
 * - at least MIN_NEW_TRAILS trails are open that weren't.
 *
 * It needs MIN_HISTORY earlier logged days, so the days right after tracking
 * starts (or a feed comes back) don't flag everything as new.
 */
class LiftAlerts
{
    const TABLE = 'albrightlabs_cantheymakesnow_resort_status_days';
    const LOOKBACK_DAYS = 7;
    const MIN_HISTORY = 3;
    const MIN_NEW_TRAILS = 3;
    /** Alerts go out late morning at the resort, after the morning report. */
    const SEND_FROM_HOUR = 9;
    const SEND_UNTIL_HOUR = 13;

    /**
     * The most trails a resort's feed had open today or yesterday (its local days), out of
     * its total, for "Should I go?" (few trails open: never a Powder day). Null without a
     * live feed or a logged day.
     */
    public static function trailsLately(int $resortId, ?array $status, string $timeZone, Carbon $now): ?array
    {
        if (!$status || !empty($status['stale']) || ($status['trailsTotal'] ?? 0) <= 0) {
            return null;
        }
        $today = $now->copy()->setTimezone($timeZone);
        $open = DB::table(self::TABLE)->where('resort_id', $resortId)
            ->whereIn('date', [$today->toDateString(), $today->copy()->subDay()->toDateString()])
            ->max('trails_open_max');
        return $open === null ? null : ['open' => (int) $open, 'total' => (int) $status['trailsTotal']];
    }

    /** Add what's open now to the resort's log for its local day. */
    public static function record(int $resortId, string $date, array $lifts, array $trails, Carbon $now): void
    {
        $open = fn (array $items) => array_values(array_unique(array_map(fn ($i) => $i['n'], array_filter($items, fn ($i) => ($i['s'] ?? '') === 'open' && ($i['n'] ?? '') !== '')))) ;
        $row = DB::table(self::TABLE)->where('resort_id', $resortId)->where('date', $date)->first();
        $liftNames = $open($lifts);
        $trailNames = $open($trails);
        $merge = fn (?string $json, array $names) => array_values(array_unique(array_merge(json_decode((string) $json, true) ?: [], $names)));
        $values = [
            'open_lifts' => json_encode($row ? $merge($row->open_lifts, $liftNames) : $liftNames),
            'open_trails' => json_encode($row ? $merge($row->open_trails, $trailNames) : $trailNames),
            'lifts_open_max' => max($row->lifts_open_max ?? 0, count($liftNames)),
            'trails_open_max' => max($row->trails_open_max ?? 0, count($trailNames)),
            'updated_at' => $now,
        ];
        if ($row) {
            DB::table(self::TABLE)->where('id', $row->id)->update($values);
        } else {
            DB::table(self::TABLE)->insert($values + ['resort_id' => $resortId, 'date' => $date, 'created_at' => $now]);
        }
    }

    /** What's newly open at a resort today, or null (see compare()). */
    public static function newlyOpen(int $resortId, string $today): ?array
    {
        $rows = DB::table(self::TABLE)->where('resort_id', $resortId)
            ->whereBetween('date', [Carbon::parse($today)->subDays(self::LOOKBACK_DAYS)->toDateString(), $today])
            ->orderBy('date')->get();
        $day = fn ($r) => ['date' => (string) $r->date, 'lifts' => json_decode((string) $r->open_lifts, true) ?: [], 'trails' => json_decode((string) $r->open_trails, true) ?: []];
        $todayRow = $rows->firstWhere('date', $today);
        if (!$todayRow) {
            return null;
        }
        return self::compare($day($todayRow), $rows->filter(fn ($r) => (string) $r->date < $today)->map($day)->values()->all());
    }

    /**
     * Today's open lifts and trails against earlier days' ([date, lifts,
     * trails]). Returns ['opening' => bool, 'closedDays' => int, 'lifts' =>
     * new lift names, 'trails' => new trail names] or null.
     */
    public static function compare(array $today, array $earlier): ?array
    {
        if (count($earlier) < self::MIN_HISTORY || !$today['lifts'] && !$today['trails']) {
            return null;
        }
        $seenLifts = array_unique(array_merge(...array_map(fn ($d) => $d['lifts'], $earlier)));
        $seenTrails = array_unique(array_merge(...array_map(fn ($d) => $d['trails'], $earlier)));
        $opening = $today['lifts'] && !$seenLifts;
        $newLifts = array_values(array_diff($today['lifts'], $seenLifts));
        $newTrails = array_values(array_diff($today['trails'], $seenTrails));
        if (!$opening && !$newLifts && count($newTrails) < self::MIN_NEW_TRAILS) {
            return null;
        }
        return [
            'opening' => $opening,
            'closedDays' => count($earlier),
            'lifts' => $opening ? $today['lifts'] : $newLifts,
            'trails' => count($newTrails) >= self::MIN_NEW_TRAILS || $opening ? $newTrails : [],
        ];
    }

    /** Email lines for an alert ("Lifts are running again today…", "Newly open today: …"). */
    public static function lines(array $alert): array
    {
        $list = fn (array $names, int $max) => implode(', ', array_slice($names, 0, $max)) . (count($names) > $max ? ' and ' . (count($names) - $max) . ' more' : '');
        $lines = [];
        if ($alert['opening']) {
            $lines[] = 'Lifts are running again today, the first time in at least ' . $alert['closedDays'] . ' days: ' . $list($alert['lifts'], 6) . '.';
        } elseif ($alert['lifts']) {
            $lines[] = (count($alert['lifts']) === 1 ? 'Newly open lift today: ' : 'Newly open lifts today: ') . $list($alert['lifts'], 6) . '.';
        }
        if ($alert['trails']) {
            $lines[] = count($alert['trails']) . ' newly open ' . (count($alert['trails']) === 1 ? 'trail' : 'trails') . ' today, including ' . $list($alert['trails'], 5) . '.';
        }
        return $lines;
    }

    /** Whether it's the time of day lift alerts go out at the resort. */
    public static function inWindow(Carbon $now, string $timeZone): bool
    {
        $hour = $now->copy()->setTimezone($timeZone)->hour;
        return $hour >= self::SEND_FROM_HOUR && $hour < self::SEND_UNTIL_HOUR;
    }
}
