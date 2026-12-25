<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

use Carbon\Carbon;

/**
 * The busiest ski days of the season, for "Should I go?" (DayVerdict): Christmas week
 * everywhere; US Thanksgiving, MLK and Presidents' Day weekends (and the Northeast's
 * February vacation week); the Canadian February long weekend where it's a holiday
 * (Family Day, Heritage Day, Louis Riel Day) and Ontario's March break. A note that
 * lift lines are likely, never a change to the rating.
 */
class Holidays
{
    const CANADA = ['AB', 'BC', 'MB', 'NB', 'NL', 'NS', 'NT', 'NU', 'ON', 'PE', 'QC', 'SK', 'YT'];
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
