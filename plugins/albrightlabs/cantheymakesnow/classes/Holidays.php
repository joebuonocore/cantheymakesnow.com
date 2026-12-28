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
 * Australia and New Zealand: the King's Birthday weekend, Matariki and school holidays.
 */
class Holidays
{
    const CANADA = ['AB', 'BC', 'MB', 'NB', 'NL', 'NS', 'NT', 'NU', 'ON', 'PE', 'QC', 'SK', 'YT'];
    /** Lunar New Year's day; the week around it is busy at Japan's big resorts. */
    const LUNAR_NEW_YEAR = ['2027-02-06', '2028-01-26', '2029-02-13', '2030-02-03', '2031-01-23'];
    /** Japan's Vernal Equinox Day. */
    const VERNAL_EQUINOX = ['2027-03-21', '2028-03-20', '2029-03-20', '2030-03-20', '2031-03-21'];
    /**
     * School holidays during the southern ski season (winter and spring breaks), from the
     * education departments: NSW (education.nsw.gov.au), Victoria (vic.gov.au, from term dates),
     * Tasmania (education.tas.gov.au) and New Zealand (education.govt.nz). Checked 2026-12-26.
     */
    const SOUTHERN_SCHOOL_HOLIDAYS = [
        'NW' => [['2027-07-05', '2027-07-16'], ['2027-09-27', '2027-10-08'], ['2028-07-10', '2028-07-21'], ['2028-10-03', '2028-10-13']],
        'VC' => [['2027-06-26', '2027-07-11'], ['2027-09-18', '2027-10-03'], ['2028-07-01', '2028-07-16'], ['2028-09-23', '2028-10-08']],
        'TS' => [['2027-07-03', '2027-07-18'], ['2027-09-25', '2027-10-10'], ['2028-07-08', '2028-07-23'], ['2028-09-30', '2028-10-15']],
        'NZ' => [['2027-07-03', '2027-07-18'], ['2027-09-25', '2027-10-10'], ['2028-07-08', '2028-07-23'], ['2028-09-30', '2028-10-15']],
    ];
    /** New Zealand's Matariki public holiday (a Friday; Te Kāhui o Matariki Public Holiday Act 2022). */
    const MATARIKI = ['2027-06-25', '2028-07-14', '2029-07-06', '2030-06-21', '2031-07-11'];
    /**
     * Europe's February school holidays, the busiest weeks in the Alps, first day to last across a
     * country's zones: Austria's states in turn (oesterreich.gv.at), France's three zones (arrêté of
     * October 2025), the Swiss cantons (TCS's list), and in Italy Carnival and the visitors from the
     * others and from Britain (half-term, Feb 13 to 21, 2027). Add each winter's when they're out.
     */
    const EUROPE_FEBRUARY = [
        'AT' => [['2027-01-30', '2027-02-21']], 'CH' => [['2027-02-06', '2027-02-28']],
        'FR' => [['2027-02-06', '2027-03-07']], 'IT' => [['2027-02-06', '2027-02-21']],
    ];
    /** Easter Sundays. */
    const EASTER = ['2027-03-28', '2028-04-16', '2029-04-01', '2030-04-21', '2031-04-13'];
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
        $country = \AlbrightLabs\CanTheyMakeSnow\Models\Resort::countryOf($region);
        if ($country === 'JP') {
            return self::japan($d, $within);
        }
        if ($country === 'AU' || $country === 'NZ') {
            return self::southern($d, $within, $country, $region);
        }
        if (in_array($country, Europe::COUNTRIES, true)) {
            return self::europe($d, $within, $country);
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

    /**
     * Australia and New Zealand: the King's Birthday long weekend that opens most seasons (the
     * second Monday of June in Australia, the first in New Zealand), Matariki in New Zealand,
     * and the winter and spring school holidays.
     */
    protected static function southern(Carbon $d, callable $within, string $country, ?string $region): ?string
    {
        if ($d->month === 6) {
            $kings = self::nth($d->year, 6, Carbon::MONDAY, $country === 'NZ' ? 1 : 2);
            if ($within($kings->copy()->subDays(2), $kings)) {
                return 'King’s Birthday weekend';
            }
        }
        if ($country === 'NZ') {
            foreach (self::MATARIKI as $day) {
                $friday = Carbon::parse($day);
                if ($within($friday, $friday->copy()->addDays(2))) {
                    return 'Matariki weekend';
                }
            }
        }
        foreach (self::SOUTHERN_SCHOOL_HOLIDAYS[$country === 'NZ' ? 'NZ' : (string) $region] ?? [] as [$from, $to]) {
            if ($within(Carbon::parse($from), Carbon::parse($to))) {
                return 'school holidays';
            }
        }
        return null;
    }

    /**
     * Austria, Switzerland, France and Italy: Christmas to New Year (to Epiphany in Austria and
     * Italy, and from France's school break), the February school holidays, Easter weekend, and
     * the December 8 holiday that starts the season in Austria and Italy.
     */
    protected static function europe(Carbon $d, callable $within, string $country): ?string
    {
        $epiphany = in_array($country, ['AT', 'IT'], true);
        if (($d->month === 12 && $d->day >= ($country === 'FR' ? 20 : 24)) || ($d->month === 1 && $d->day <= ($epiphany ? 6 : 3))) {
            return 'Christmas and New Year';
        }
        if ($epiphany && $d->month === 12 && $d->day === 8) {
            return 'the December 8 holiday';
        }
        foreach (self::EUROPE_FEBRUARY[$country] as [$from, $to]) {
            if ($within(Carbon::parse($from), Carbon::parse($to))) {
                return 'February school holidays';
            }
        }
        foreach (self::EASTER as $day) {
            $sunday = Carbon::parse($day);
            if ($within($sunday->copy()->subDays(2), $sunday->copy()->addDay())) {
                return 'Easter weekend';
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
