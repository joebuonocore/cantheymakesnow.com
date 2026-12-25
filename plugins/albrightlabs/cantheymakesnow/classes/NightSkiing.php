<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

use Carbon\Carbon;

/**
 * Night skiing, from data/night-skiing.json: which nights each resort runs lit, lift-served
 * skiing and when it closes, researched from the resorts' own sites with the source for each
 * (checked once a year, with the other resort facts; see open work). Resorts that publish no
 * night skiing have no entry. "Should I go?" rates the evening (4 PM to closing) on those nights.
 *
 * File: {"checked": "Y-m-d", "resorts": {slug: {schedule: [{days: ["wed", ...], close: "21:00"}],
 * extra: [{from, to, days, close}], season: {from, to} or null, source, note}}}
 */
class NightSkiing
{
    const DAYS = ['sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat'];

    protected static ?array $data = null;

    public static function all(): array
    {
        if (self::$data === null) {
            $json = json_decode((string) @file_get_contents(dirname(__DIR__) . '/data/night-skiing.json'), true);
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
     * When a resort's night skiing closes on a date, as ['hour' => 21, 'minute' => 0,
     * 'label' => '9 PM'], or null when it doesn't run that night. Extra dates (holiday weeks)
     * come first, then the regular nights within the season.
     */
    public static function closeOn(?array $entry, Carbon $date): ?array
    {
        if (!$entry) {
            return null;
        }
        $day = self::DAYS[$date->dayOfWeek];
        $ymd = $date->format('Y-m-d');
        foreach ($entry['extra'] ?? [] as $x) {
            if (($x['from'] ?? '') <= $ymd && $ymd <= ($x['to'] ?? '') && in_array($day, $x['days'] ?? self::DAYS, true)) {
                return self::time($x['close'] ?? null);
            }
        }
        $season = $entry['season'] ?? null;
        if ($season && ((!empty($season['from']) && $ymd < $season['from']) || (!empty($season['to']) && $ymd > $season['to']))) {
            return null;
        }
        foreach ($entry['schedule'] ?? [] as $s) {
            if (in_array($day, $s['days'] ?? [], true)) {
                return self::time($s['close'] ?? null);
            }
        }
        return null;
    }

    /** "21:00" → ['hour' => 21, 'minute' => 0, 'label' => '9 PM'], or null for anything before 7 PM (twilight sessions). */
    protected static function time(?string $close): ?array
    {
        if (!$close || !preg_match('/^(\d{1,2}):(\d{2})$/', $close, $m) || (int) $m[1] < 19 || (int) $m[1] > 23) {
            return null;
        }
        $hour = (int) $m[1];
        $minute = (int) $m[2];
        return ['hour' => $hour, 'minute' => $minute, 'label' => ($hour - 12) . ($minute ? ':' . $m[2] : '') . ' PM'];
    }
}
