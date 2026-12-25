<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

use Carbon\Carbon;

/**
 * "Should I go?": the next seven ski days, each rated Powder day, Good, Fair or Poor
 * with up to three plain reasons, and today's facts for the strip above them. Resort
 * pages show the first three; the cards, planners, emails and alerts use all seven.
 * Days past NOAA's snow amounts (about three days) are an early look: their snow comes
 * from the weather models' outlook, as a range, and they're never a Powder day.
 *
 * Lift hours are 9 AM to 4 PM local. New snow for a day counts from 4 PM the day
 * before to 2 PM; snowmaking from 6 PM the night before to 8 AM. After 2 PM the
 * first day is tomorrow. Hours already past come from the hourly log (the
 * shortest-range forecast for each hour); the rest from the forecast. Gusts are
 * the summit's where it has its own forecast, else the base's.
 *
 * Every reason carries its text in both unit systems ('f' and 'c').
 */
class DayVerdict
{
    const POWDER_IN = 6.0;
    const SOME_SNOW_IN = 1.0;
    const WIND_POSSIBLE_MPH = 35;
    const WIND_LIKELY_MPH = 45;
    const WIND_CLOSED_MPH = 60;
    const RAIN_LIKELY_PCT = 40;
    const RAIN_CHANCE_PCT = 30;
    const OPEN_HOUR = 9;
    const CLOSE_HOUR = 16;
    const SWITCH_HOUR = 14;
    const THAW_C = 1.0;
    const HARD_FREEZE_C = -2.0;
    const MILD_C = 7.0;
    const STALE_HIGH_C = 3.0;
    const BITTER_C = -18.0;
    const MAKING_HOURS = 4;
    const FEW_LIFTS = 0.25;

    const RATINGS = ['powder' => 'Powder day', 'good' => 'Good', 'fair' => 'Fair', 'poor' => 'Poor'];
    /** For ranking days and resorts: higher is better. */
    const SCORES = ['powder' => 3, 'good' => 2, 'fair' => 1, 'poor' => 0];
    const DAYS = 7;

    /**
     * $in keys:
     *  timeZone, now (Carbon),
     *  base, summit: hourly points (time, tempC, wetBulbC, snow) from the forecast,
     *  extras, summitExtras: [unix hour => windMph, gustMph, precipPct, precipType],
     *  snowIn: [unix hour => inches] (forecast),
     *  past: [unix hour => tempC, snowIn, making] (the log, hours before now),
     *  status: LiftStatus::forResort() or null,
     *  outlook: the stored model outlook, [date => low, high, median, agree] (optional).
     * Returns ['days' => [date, label, name, rating, ratingLabel, score, early, reasons],
     * 'today' => facts, 'notes' => outlook notes, 'summary' => best day] or null when
     * there's no forecast to go on.
     */
    public static function build(array $in): ?array
    {
        $tz = $in['timeZone'] ?? 'America/New_York';
        $now = $in['now']->copy()->utc();
        $nowHour = $now->copy()->startOfHour()->timestamp;
        $hours = self::hours($in, $nowHour);
        if (!$hours) {
            return null;
        }
        $snowUntil = ($in['snowIn'] ?? []) ? max(array_keys($in['snowIn'])) : null;
        $summitGusts = !empty($in['summitExtras']);

        $local = $now->copy()->setTimezone($tz);
        $first = $local->copy()->startOfDay();
        if ($local->hour >= self::SWITCH_HOUR) {
            $first->addDay();
        }
        $today = $local->format('Y-m-d');

        // Every day of the week ahead (for the outlook's notes); the first seven from $first are the verdict.
        $days = [];
        $notes = [];
        for ($i = 0; $i < 8; $i++) {
            $date = $local->copy()->startOfDay()->addDays($i);
            $key = $date->format('Y-m-d');
            $day = self::day($date, $hours, $tz, $nowHour, $snowUntil, $summitGusts, $key === $today ? ($in['status'] ?? null) : null, $local, $in['outlook'][$key] ?? null);
            if ($day === null) {
                continue;
            }
            // Wind, rain and ice, for that day's line in the 7-day outlook.
            $notes[$key] = array_values(array_filter($day['reasons'], fn ($r) => in_array($r['kind'], ['rain', 'wind', 'ice'], true)));
            if ($date->lt($first) || count($days) >= self::DAYS) {
                continue;
            }
            $label = $key === $today ? 'Today' : ($date->isSameDay($local->copy()->addDay()) ? 'Tomorrow' : $date->format('l'));
            $day['reasons'] = array_slice($day['reasons'], 0, 3);
            $days[] = $day + ['date' => $key, 'name' => $label, 'label' => $date->format('D, M j')];
        }
        if (!$days) {
            return null;
        }
        return [
            'days' => $days,
            'today' => self::today($in, $hours, $tz, $nowHour, $local, $summitGusts),
            'notes' => array_filter($notes),
            'summary' => self::summary($days),
        ];
    }

    /**
     * The best of the days (the earliest, on a tie) in a line: "Best day: Saturday. 6″ of
     * new snow". Null when every day is Poor.
     */
    public static function summary(array $days): ?array
    {
        $best = null;
        foreach ($days as $day) {
            if ($best === null || $day['score'] > $best['score']) {
                $best = $day;
            }
        }
        if (!$best || $best['score'] === 0) {
            return null;
        }
        $when = in_array($best['name'], ['Today', 'Tomorrow'], true) ? strtolower($best['name']) : $best['name'];
        $why = $best['reasons'][0] ?? null;
        $line = fn ($u) => 'Best day: ' . $when . ($best['rating'] === 'powder' ? ', a powder day' : '') . ($why && $why['kind'] !== 'calm' ? '. ' . $why[$u] : '');
        return ['date' => $best['date'], 'rating' => $best['rating'], 'f' => $line('f'), 'c' => $line('c')];
    }

    /** The first day's rating and first reason, for the home page and the embed JSON. */
    public static function headline(?array $verdict): ?array
    {
        $day = $verdict['days'][0] ?? null;
        return $day ? ['date' => $day['date'], 'name' => $day['name'], 'rating' => $day['rating'], 'ratingLabel' => $day['ratingLabel'], 'reason' => $day['reasons'][0] ?? null] : null;
    }

    /**
     * What a resort keeps (Resort::conditionsFrom): the headline, as before, plus every day's
     * date, rating, score, early flag and first reason, for the cards, planners, emails and alerts.
     */
    public static function stored(?array $verdict): ?array
    {
        $head = self::headline($verdict);
        if (!$head) {
            return null;
        }
        return $head + ['days' => array_map(fn ($d) => [
            'date' => $d['date'],
            'rating' => $d['rating'],
            'score' => $d['score'],
            'early' => $d['early'],
            'reason' => $d['reasons'][0] ?? null,
            // Every reason's kind (wind, rain, ice, snow...), for checking the ratings (LogVerdicts).
            'kinds' => array_values(array_unique(array_column($d['reasons'], 'kind'))),
        ], $verdict['days'])];
    }

    /** "Today", "Tomorrow" or the weekday, for a date as seen on $today (both Y-m-d). */
    public static function dayName(string $date, string $today): string
    {
        $d = Carbon::parse($date);
        $t = Carbon::parse($today);
        return $d->isSameDay($t) ? 'Today' : ($d->isSameDay($t->copy()->addDay()) ? 'Tomorrow' : $d->format('l'));
    }

    /** One map of hours: forecast from now on, the log before. */
    protected static function hours(array $in, int $nowHour): array
    {
        $hours = [];
        foreach ($in['past'] ?? [] as $t => $row) {
            if ($t < $nowHour) {
                $hours[$t] = ['tempC' => $row['tempC'] ?? null, 'making' => (bool) ($row['making'] ?? false), 'snowIn' => $row['snowIn'] ?? null, 'gust' => null, 'pct' => null, 'type' => null];
            }
        }
        $summit = [];
        foreach ($in['summit'] ?? [] as $point) {
            $summit[$point['time']->timestamp] = $point;
        }
        foreach ($in['base'] ?? [] as $point) {
            $t = $point['time']->timestamp;
            if ($t < $nowHour) {
                continue;
            }
            $extra = $in['extras'][$t] ?? [];
            $top = $in['summitExtras'][$t] ?? null;
            $hours[$t] = [
                'tempC' => $point['tempC'] ?? null,
                'making' => (bool) ($point['snow'] ?? false) || (bool) ($summit[$t]['snow'] ?? false),
                'snowIn' => $in['snowIn'][$t] ?? null,
                'gust' => $top['gustMph'] ?? ($extra['gustMph'] ?? null),
                'pct' => $extra['precipPct'] ?? null,
                'type' => $extra['precipType'] ?? null,
            ];
        }
        ksort($hours);
        return $hours;
    }

    /** Hours from $from to $to (local times on $date's calendar), as rows. */
    protected static function between(array $hours, Carbon $from, Carbon $to): array
    {
        $rows = [];
        for ($t = $from->copy()->utc()->timestamp; $t < $to->copy()->utc()->timestamp; $t += 3600) {
            if (isset($hours[$t])) {
                $rows[$t] = $hours[$t];
            }
        }
        return $rows;
    }

    protected static function at(Carbon $date, int $hour, string $tz): Carbon
    {
        return Carbon::create($date->year, $date->month, $date->day, $hour, 0, 0, $tz);
    }

    /** New snow from 4 PM the day before to 2 PM, or null when the forecast doesn't reach. */
    protected static function newSnow(array $hours, Carbon $date, string $tz, int $nowHour, ?int $snowUntil): ?float
    {
        $from = self::at($date->copy()->subDay(), 16, $tz);
        $to = self::at($date, 14, $tz);
        $end = $to->copy()->utc()->timestamp - 3600;
        if ($end >= $nowHour && ($snowUntil === null || $snowUntil < $end)) {
            return null;
        }
        $rows = self::between($hours, $from, $to);
        return round(array_sum(array_map(fn ($h) => (float) ($h['snowIn'] ?? 0), $rows)), 1);
    }

    protected static function day(Carbon $date, array $hours, string $tz, int $nowHour, ?int $snowUntil, bool $summitGusts, ?array $status, Carbon $local, ?array $model = null): ?array
    {
        $lift = self::between($hours, self::at($date, self::OPEN_HOUR, $tz), self::at($date, self::CLOSE_HOUR, $tz));
        if (!$lift || max(array_keys($lift)) < $nowHour) {
            return null;
        }
        $poor = $fair = $good = [];
        $powder = null;
        $kind = 'snow';
        $both = function (callable $text) use (&$kind) {
            return ['kind' => $kind, 'f' => $text('f'), 'c' => $text('c')];
        };
        $up = $summitGusts ? ' up top' : '';

        // New snow. Past NOAA's snow amounts, the models' outlook (a range; never a Powder day).
        $snow = self::newSnow($hours, $date, $tz, $nowHour, $snowUntil);
        $early = $snow === null;
        if ($snow !== null && $snow >= self::POWDER_IN) {
            $powder = $both(fn ($u) => Units::snow($snow, $u) . ' of new snow');
        } elseif ($snow !== null && $snow >= self::SOME_SNOW_IN) {
            $good[] = $both(fn ($u) => Units::snow($snow, $u) . ' of new snow');
        } elseif ($early && $model && ($model['median'] ?? 0) >= self::SOME_SNOW_IN) {
            $good[] = $both(fn ($u) => (!empty($model['agree']) ? 'Snow likely: ' : 'Snow possible: ') . Units::snowRange((float) $model['low'], (float) $model['high'], $u) . ' (weather models)');
        }
        $snowish = $snow ?? ($model['median'] ?? null);

        // Rain (or freezing rain, or a mix) at the base during lift hours.
        $kind = 'rain';
        $wet = array_filter($lift, fn ($h) => in_array($h['type'], ['rain', 'freezing', 'mixed'], true) && $h['pct'] !== null);
        $likely = array_filter($wet, fn ($h) => $h['pct'] >= self::RAIN_LIKELY_PCT);
        $what = array_filter($wet, fn ($h) => $h['type'] === 'freezing') ? 'Freezing rain' : (array_filter($wet, fn ($h) => $h['type'] === 'rain') ? 'Rain' : 'Mixed rain and snow');
        if (count($likely) >= 2) {
            $poor[] = $both(fn () => $what . ' likely at the base');
        } elseif ($wet && max(array_column($wet, 'pct')) >= self::RAIN_CHANCE_PCT) {
            $pct = max(array_column($wet, 'pct'));
            $fair[] = $both(fn () => 'A chance of ' . strtolower($what) . ' (' . $pct . '%)');
        }

        // Wind holds.
        $kind = 'wind';
        $gusts = array_filter(array_column($lift, 'gust'), fn ($g) => $g !== null);
        $gust = $gusts ? max($gusts) : null;
        if ($gust !== null && $gust >= self::WIND_CLOSED_MPH && $summitGusts) {
            // Summit gusts this strong close the upper mountain; lower lifts often still run.
            $fair[] = $both(fn ($u) => 'Gusts to ' . Units::speed($gust, $u) . ' up top: upper lifts likely closed');
        } elseif ($gust !== null && $gust >= self::WIND_CLOSED_MPH) {
            $poor[] = $both(fn ($u) => 'Gusts to ' . Units::speed($gust, $u) . ': most lifts likely on hold');
        } elseif ($gust !== null && $gust >= self::WIND_LIKELY_MPH) {
            $fair[] = $both(fn ($u) => 'Gusts to ' . Units::speed($gust, $u) . $up . ': wind holds likely');
        } elseif ($gust !== null && $gust >= self::WIND_POSSIBLE_MPH) {
            $fair[] = $both(fn ($u) => 'Gusts to ' . Units::speed($gust, $u) . $up . ': some lifts may hold');
        }

        // Lifts open today, from the resort's feed (only once lifts should be turning).
        $kind = 'lifts';
        if ($status && empty($status['stale']) && !empty($status['today']) && ($status['liftsTotal'] ?? 0) > 0
            && $local->hour >= self::OPEN_HOUR - 1 && $local->hour < self::CLOSE_HOUR) {
            $open = (int) $status['liftsOpen'];
            $total = (int) $status['liftsTotal'];
            $text = $open === 0 ? 'No lifts open today' : ($open < $total * self::FEW_LIFTS ? "Only {$open} of {$total} lifts open" : "{$open} of {$total} lifts open");
            if ($local->hour >= self::OPEN_HOUR + 1 && $open < $total * self::FEW_LIFTS) {
                $poor[] = $both(fn () => $text);
            } else {
                $good[] = $both(fn () => $text);
            }
        }

        // Snowmaking the night before.
        $kind = 'making';
        $night = self::between($hours, self::at($date->copy()->subDay(), 18, $tz), self::at($date, 8, $tz));
        $making = count(array_filter($night, fn ($h) => $h['making']));
        if ($making >= self::MAKING_HOURS) {
            $good[] = $both(fn () => $making >= count($night) ? 'Cold enough to make snow all night' : "Cold enough to make snow for {$making} h overnight");
        }

        // Ice: a thaw the day before, then a hard freeze, and little new snow on top.
        $kind = 'ice';
        $before = self::between($hours, self::at($date->copy()->subDay(), 9, $tz), self::at($date->copy()->subDay(), 17, $tz));
        $nightTemps = array_filter(array_column(self::between($hours, self::at($date->copy()->subDay(), 18, $tz), self::at($date, 9, $tz)), 'tempC'), fn ($c) => $c !== null);
        $beforeTemps = array_filter(array_column($before, 'tempC'), fn ($c) => $c !== null);
        if ($beforeTemps && $nightTemps && max($beforeTemps) > self::THAW_C && min($nightTemps) <= self::HARD_FREEZE_C && ($snowish === null || $snowish < 2)) {
            $fair[] = $both(fn () => 'Firm and icy early: a thaw, then a hard freeze');
        }

        // Temperature during lift hours.
        $kind = 'temp';
        $temps = array_filter(array_column($lift, 'tempC'), fn ($c) => $c !== null);
        $high = $temps ? max($temps) : null;
        if ($high !== null && $high >= self::MILD_C) {
            $fair[] = $both(fn ($u) => 'Soft, wet snow by afternoon (high of ' . Units::temp($high, $u) . ')');
        } elseif ($high !== null && $high <= self::BITTER_C) {
            $fair[] = $both(fn ($u) => 'Bitter cold (high of ' . Units::temp($high, $u) . ')');
        }

        // No new snow or snowmaking for three nights, and above freezing: worn, hard-packed.
        $kind = 'stale';
        $span = self::between($hours, self::at($date->copy()->subDays(3), 18, $tz), self::at($date, 8, $tz));
        if (!$early && count($span) >= 48 && $high !== null && $high > self::STALE_HIGH_C
            && !array_filter($span, fn ($h) => $h['making'])
            && array_sum(array_map(fn ($h) => (float) ($h['snowIn'] ?? 0), $span)) < self::SOME_SNOW_IN) {
            $fair[] = $both(fn () => 'No new snow or snowmaking in 3 days');
        }

        $rating = $poor ? 'poor' : ($powder ? 'powder' : ($fair ? 'fair' : 'good'));
        $reasons = array_merge($poor, $powder ? [$powder] : [], $fair, $good);
        if (!$reasons) {
            $kind = 'calm';
            $reasons[] = $both(fn () => 'No rain, ice or strong wind in the forecast');
        }
        return ['rating' => $rating, 'ratingLabel' => self::RATINGS[$rating], 'score' => self::SCORES[$rating], 'early' => $early, 'reasons' => $reasons];
    }

    /** Today's facts: temperature now, new snow since yesterday afternoon, gusts, lifts open. */
    protected static function today(array $in, array $hours, string $tz, int $nowHour, Carbon $local, bool $summitGusts): array
    {
        $facts = [];
        $both = fn (callable $text) => ['f' => $text('f'), 'c' => $text('c')];
        $current = $hours[$nowHour] ?? null;
        if ($current && $current['tempC'] !== null) {
            $facts[] = ['label' => 'Now at the base', 'value' => $both(fn ($u) => Units::temp($current['tempC'], $u))];
        }
        $since = self::at($local->copy()->subDay(), 16, $tz);
        $fallen = array_filter($hours, fn ($h, $t) => $t >= $since->copy()->utc()->timestamp && $t < $nowHour, ARRAY_FILTER_USE_BOTH);
        if ($fallen) {
            $inches = round(array_sum(array_map(fn ($h) => (float) ($h['snowIn'] ?? 0), $fallen)), 1);
            $facts[] = ['label' => 'New snow since 4 PM yesterday', 'value' => $both(fn ($u) => Units::snow($inches, $u))];
        }
        $next = array_filter($hours, fn ($h, $t) => $t >= $nowHour && $t < $nowHour + 6 * 3600 && $h['gust'] !== null, ARRAY_FILTER_USE_BOTH);
        if ($next) {
            $gust = max(array_column($next, 'gust'));
            $facts[] = ['label' => 'Gusts' . ($summitGusts ? ' up top' : '') . ', next 6 h', 'value' => $both(fn ($u) => Units::speed($gust, $u))];
        }
        $status = $in['status'] ?? null;
        // Only while lifts are turning: after closing, feeds report everything closed.
        if ($status && empty($status['stale']) && !empty($status['today']) && ($status['liftsTotal'] ?? 0) > 0
            && $local->hour >= self::OPEN_HOUR - 1 && $local->hour < self::CLOSE_HOUR) {
            $facts[] = ['label' => 'Lifts open, ' . $status['at'], 'value' => $both(fn () => $status['liftsOpen'] . ' of ' . $status['liftsTotal'])];
        }
        return $facts;
    }
}
