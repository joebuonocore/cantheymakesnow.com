<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

use Carbon\Carbon;

/**
 * The busiest ski days of the season, for "Should I go?" (DayVerdict): Christmas week
 * everywhere; US Thanksgiving, MLK and Presidents' Day weekends (and the Northeast's
 * February vacation week); the Canadian February long weekend where it's a holiday
 * (Family Day, Heritage Day, Louis Riel Day) and Ontario's March break. A note that
 * lift lines are likely, never a change to the rating. Japan has its own: the New Year
 * holidays, the Coming of Age Day and Vernal Equinox long weekends, National Foundation Day,
 * the Emperor's Birthday, and Lunar New Year week (busy with visitors from across Asia).
 */
class Holidays
{
    const CANADA = ['AB', 'BC', 'MB', 'NB', 'NL', 'NS', 'NT', 'NU', 'ON', 'PE', 'QC', 'SK', 'YT'];
    /** Our Japanese prefecture codes (Resort::PREFECTURE_NAMES). */
    const JAPAN = ['HK', 'AO', 'IW', 'AT', 'YG', 'MG', 'FS', 'NI', 'NA', 'GM', 'TG', 'GF', 'TY'];
    /** Lunar New Year's day; the week around it is busy at Japan's big resorts. */
    const LUNAR_NEW_YEAR = ['2027-02-06', '2028-01-26', '2029-02-13', '2030-02-03', '2031-01-23'];
    /** Japan's Vernal Equinox Day. */
    const VERNAL_EQUINOX = ['2027-03-21', '2028-03-20', '2029-03-20', '2030-03-20', '2031-03-21'];
    /** Provinces with a holiday on the third Monday of February. */
    const FEBRUARY_PROVINCES = ['AB', 'BC', 'MB', 'NB', 'NS', 'ON', 'PE', 'SK'];
    /** States whose schools take the week of Presidents' Day off. */
    const FEBRUARY_WEEK_STATES = ['CT', 'MA', 'ME', 'NH', 'NJ', 'NY', 'RI', 'VT'];

    /** The holiday a date (Y-m-d) falls in for a state or province, or null. */
    public static function on(string $date, ?string $region): ?string
    {
        $d = Carbon::parse($date)->startOfDay();
        $canada = in_array($region, self::CANADA, true);
        $within = fn (Carbon $from, Carbon $to) => $d->betweenIncluded($from, $to);
        if (in_array($region, self::JAPAN, true)) {
            return self::japan($d, $within);
        }

        if (($d->month === 12 && $d->day >= 24) || ($d->month === 1 && $d->day === 1)) {
            return 'Christmas week';
        }
        if ($d->month === 11 && !$canada) {
            $thanksgiving = self::nth($d->year, 11, Carbon::THURSDAY, 4);
            if ($within($thanksgiving, $thanksgiving->copy()->addDays(3))) {
                return 'Thanksgiving weekend';
            }
        }
        if ($d->month === 1 && !$canada) {
            $mlk = self::nth($d->year, 1, Carbon::MONDAY, 3);
            if ($within($mlk->copy()->subDays(2), $mlk)) {
                return 'MLK weekend';
            }
        }
        if ($d->month === 2 || ($d->month === 3 && $d->day <= 3)) {
            $monday = self::nth($d->year, 2, Carbon::MONDAY, 3);
            if (!$canada && in_array($region, self::FEBRUARY_WEEK_STATES, true) && $within($monday->copy()->subDays(2), $monday->copy()->addDays(6))) {
                return 'Presidents’ week';
            }
            if (!$canada && $within($monday->copy()->subDays(2), $monday)) {
                return 'Presidents’ Day weekend';
            }
            if (in_array($region, self::FEBRUARY_PROVINCES, true) && $within($monday->copy()->subDays(2), $monday)) {
                return $region === 'MB' ? 'Louis Riel Day weekend' : ($region === 'NS' ? 'Heritage Day weekend' : ($region === 'PE' ? 'Islander Day weekend' : 'Family Day weekend'));
            }
        }
        if ($d->month === 3 && $region === 'ON') {
            $monday = self::nth($d->year, 3, Carbon::MONDAY, 3);
            if ($within($monday->copy()->subDays(2), $monday->copy()->addDays(6))) {
                return 'March break';
            }
        }
        return null;
    }

    protected static function japan(Carbon $d, callable $within): ?string
    {
        if (($d->month === 12 && $d->day >= 26) || ($d->month === 1 && $d->day <= 3)) {
            return 'New Year holidays';
        }
        foreach (self::LUNAR_NEW_YEAR as $day) {
            $lny = Carbon::parse($day);
            if ($within($lny->copy()->subDay(), $lny->copy()->addDays(6))) {
                return 'Lunar New Year';
            }
        }
        if ($d->month === 1) {
            $comingOfAge = self::nth($d->year, 1, Carbon::MONDAY, 2);
            if ($within($comingOfAge->copy()->subDays(2), $comingOfAge)) {
                return 'Coming of Age Day weekend';
            }
        }
        if ($d->month === 2 && in_array($d->day, [11, 23], true)) {
            return $d->day === 11 ? 'National Foundation Day' : 'the Emperor’s Birthday';
        }
        if ($d->month === 3) {
            // The vernal equinox holiday, and the weekend it joins (a Sunday holiday moves to Monday).
            foreach (self::VERNAL_EQUINOX as $day) {
                $e = Carbon::parse($day);
                [$from, $to] = match (true) {
                    $e->isSunday(), $e->isMonday() => [$e->copy()->previous(Carbon::SATURDAY), $e->isSunday() ? $e->copy()->addDay() : $e],
                    $e->isSaturday() => [$e, $e->copy()->addDay()],
                    $e->isFriday() => [$e, $e->copy()->addDays(2)],
                    default => [$e, $e],
                };
                if ($within($from, $to)) {
                    return 'Vernal Equinox weekend';
                }
            }
        }
        return null;
    }

    /** The nth weekday of a month (Carbon::MONDAY etc.). */
    protected static function nth(int $year, int $month, int $weekday, int $n): Carbon
    {
        $d = Carbon::create($year, $month, 1)->startOfDay();
        while ($d->dayOfWeek !== $weekday) {
            $d->addDay();
        }
        return $d->addWeeks($n - 1);
    }
}
