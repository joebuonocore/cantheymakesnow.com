<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

use Carbon\Carbon;
use AlbrightLabs\CanTheyMakeSnow\Models\Resort;

/**
 * Northern or southern winter. North America and Japan ski from about November to April;
 * Australia and New Zealand (Resort::SOUTHERN) from about June to early October. The season
 * logs, stats and pages count from each hemisphere's own start: October 1 in the north, April 1
 * in the south (so the early-season snowmaking is in).
 */
class Hemisphere
{
    /** The months the season pages and logs cover. */
    const NORTH_MONTHS = [10, 11, 12, 1, 2, 3, 4, 5];
    const SOUTH_MONTHS = [4, 5, 6, 7, 8, 9, 10, 11];

    /** Corn snow season: warm spring days on a frozen base (DayVerdict's softening rule). */
    const NORTH_SPRING = [3, 6];
    const SOUTH_SPRING = [9, 12];

    /** Lifts quiet for a week from this month on, after opening, means the season's over (SeasonStatus). */
    const NORTH_LATE_MONTH = 3;
    const SOUTH_LATE_MONTH = 9;

    public static function southern(?string $state): bool
    {
        return in_array(Resort::countryOf($state), Resort::SOUTHERN, true);
    }

    /** Every southern state or region code. */
    public static function southernCodes(): array
    {
        return array_merge(...array_map(fn ($c) => Resort::countryCodes($c), Resort::SOUTHERN));
    }

    /** True when every code is southern (a southern country's lists). */
    public static function allSouthern(string|array|null $codes): bool
    {
        $codes = array_filter((array) $codes);
        return $codes && !array_diff($codes, self::southernCodes());
    }

    /**
     * When this season's logs start: October 1 in the north (this year from July on, else last
     * year); April 1 in the south (next year's once December comes, when the season's over).
     */
    public static function seasonStart(Carbon $now, bool $south = false): Carbon
    {
        if ($south) {
            return Carbon::create($now->month === 12 ? $now->year + 1 : $now->year, 4, 1, 0, 0, 0, 'UTC');
        }
        return Carbon::create($now->month >= 7 ? $now->year : $now->year - 1, 10, 1, 0, 0, 0, 'UTC');
    }

    /** "2026-27" in the north, "2027" in the south (the year its winter falls in). */
    public static function seasonLabel(Carbon $now, bool $south = false): string
    {
        if ($south) {
            return (string) ($now->month === 12 ? $now->year + 1 : $now->year);
        }
        $start = $now->month >= 7 ? $now->year : $now->year - 1;
        return $start . '-' . substr((string) ($start + 1), 2);
    }

    public static function months(bool $south): array
    {
        return $south ? self::SOUTH_MONTHS : self::NORTH_MONTHS;
    }

    public static function isSpring(Carbon $date, bool $south): bool
    {
        [$from, $to] = $south ? self::SOUTH_SPRING : self::NORTH_SPRING;
        return $date->month >= $from && $date->month <= $to;
    }

    public static function lateMonth(bool $south): int
    {
        return $south ? self::SOUTH_LATE_MONTH : self::NORTH_LATE_MONTH;
    }
}
