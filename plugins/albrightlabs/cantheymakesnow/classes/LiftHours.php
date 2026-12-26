<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

use Carbon\Carbon;

/**
 * Each resort's regular lift hours, from data/lift-hours.json: when the lifts open and close
 * on weekdays and, where they differ, on weekends, with the season when published. Researched
 * from the resorts' own sites with the source for each (checked once a year, with night
 * skiing; see open work). Resorts that publish nothing have no entry, and "Should I go?"
 * assumes 9 AM to 4 PM for them.
 *
 * File: {"checked": "Y-m-d", "resorts": {slug: {weekday: {open: "09:00", close: "16:00"} or null,
 * weekend: {open, close} or null, season: {from, to} or null, periods: [{from, to, weekday,
 * weekend}] (dated hours: a holiday week, early or late season; these come first), source, note}}}
 */
class LiftHours
{
    protected static ?array $data = null;

    public static function all(): array
    {
        if (self::$data === null) {
            $json = json_decode((string) @file_get_contents(dirname(__DIR__) . '/data/lift-hours.json'), true);
            self::$data = is_array($json) ? $json + ['resorts' => [], 'checked' => null] : ['resorts' => [], 'checked' => null];
        }
        return self::$data;
    }

    /** Tests: use this data instead of the file (null goes back to the file). */
    public static function use(?array $data): void
    {
        self::$data = $data === null ? null : $data + ['resorts' => [], 'checked' => null];
    }

    /** A resort's entry, or null. */
    public static function forSlug(?string $slug): ?array
    {
        return self::all()['resorts'][$slug ?? ''] ?? null;
    }

    /**
     * A day's lift hours as ['open' => [hour, minute], 'close' => [hour, minute]]: the weekend
     * hours on Saturdays and Sundays where they differ. Null without an entry, outside the
     * published season, or for times that don't make sense.
     */
    public static function on(?array $entry, Carbon $date): ?array
    {
        if (!$entry) {
            return null;
        }
        $ymd = $date->format('Y-m-d');
        // Dated hours first (a holiday week, early or late season), then the regular ones.
        foreach ($entry['periods'] ?? [] as $period) {
            if (($period['from'] ?? '') <= $ymd && $ymd <= ($period['to'] ?? '')) {
                $entry = $period + ['season' => null];
                break;
            }
        }
        $season = $entry['season'] ?? null;
        if ($season && ((!empty($season['from']) && $ymd < $season['from']) || (!empty($season['to']) && $ymd > $season['to']))) {
            return null;
        }
        $times = $date->isWeekend() && !empty($entry['weekend']) ? $entry['weekend'] : ($entry['weekday'] ?? null);
        $open = self::time($times['open'] ?? null);
        $close = self::time($times['close'] ?? null);
        if (!$open || !$close || $open[0] < 5 || $close[0] > 23 || $open[0] * 60 + $open[1] >= $close[0] * 60 + $close[1]) {
            return null;
        }
        return ['open' => $open, 'close' => $close];
    }

    /** "8:30 AM", "4 PM". */
    public static function label(array $time): string
    {
        [$h, $m] = $time;
        $suffix = $h >= 12 ? 'PM' : 'AM';
        $h12 = $h % 12 === 0 ? 12 : $h % 12;
        return $h12 . ($m ? ':' . str_pad((string) $m, 2, '0', STR_PAD_LEFT) : '') . ' ' . $suffix;
    }

    /**
     * What a resort page says: "8:30 AM to 4 PM" and, where weekends differ, "weekends 8 AM to
     * 4 PM"; the season and the source. Null without an entry.
     */
    public static function summary(?array $entry, ?Carbon $today = null): ?array
    {
        if (!$entry) {
            return null;
        }
        $span = function ($t) {
            $open = self::time($t['open'] ?? null);
            $close = self::time($t['close'] ?? null);
            return $open && $close ? self::label($open) . ' to ' . self::label($close) : null;
        };
        $hours = function (array $e) use ($span) {
            $weekday = $span($e['weekday'] ?? []);
            $weekend = !empty($e['weekend']) ? $span($e['weekend']) : null;
            if (!$weekday) {
                return $weekend ? "{$weekend} weekends" : null;
            }
            return $weekend && $weekend !== $weekday ? "{$weekday} weekdays, {$weekend} weekends" : $weekday;
        };
        // The dated hours that apply now or come next (past ones are left out).
        $ymd = ($today ?? Carbon::now())->format('Y-m-d');
        $period = collect($entry['periods'] ?? [])->filter(fn ($p) => ($p['to'] ?? '') >= $ymd && $hours($p))->sortBy('from')->first();
        $periodText = $period ? $hours($period) . ', ' . self::seasonText(['from' => $period['from'], 'to' => $period['to']]) : null;
        $regular = $hours($entry);
        if (!$regular && !$periodText) {
            return null;
        }
        return [
            'text' => $regular ?? $periodText,
            'season' => $regular ? self::seasonText($entry['season'] ?? null) : null,
            'period' => $regular ? $periodText : null,
            'source' => $entry['source'] ?? null,
        ];
    }

    /** "Nov 27 to Apr 11", or null. */
    public static function seasonText(?array $season): ?string
    {
        if (empty($season['from']) || empty($season['to'])) {
            return null;
        }
        return Carbon::parse($season['from'])->format('M j') . ' to ' . Carbon::parse($season['to'])->format('M j');
    }

    /** "09:00" → [9, 0], or null. */
    protected static function time(?string $t): ?array
    {
        return $t && preg_match('/^(\d{1,2}):(\d{2})$/', $t, $m) ? [(int) $m[1], (int) $m[2]] : null;
    }
}
