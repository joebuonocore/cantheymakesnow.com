<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

use Carbon\Carbon;

/**
 * "Should I go?": the next seven ski days, each rated Powder day, Good, Fair or Poor
 * with up to three plain reasons, and today's facts for the strip above them. Resort
 * pages show the first three; the cards, planners, emails and alerts use all seven.
 * Days past NOAA's snow amounts (about three days) are an early look: their snow comes
 * from the weather models' outlook, as a range, and they're never a Powder day.
 *
 * Lift hours are the resort's own (LiftHours), else 9 AM to 4 PM local; an 8:30 open counts
 * from 8 and a 3:30 close through 3. New snow for a day counts from 4 PM the day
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
    /** The resort's own hours bound the day: from 8 AM at the earliest to 5 PM at the latest. */
    const EARLIEST_HOUR = 8;
    const LATEST_CLOSE_HOUR = 17;
    /** Opening this late (an afternoon-and-evening day): rate the usual 9 to 4. */
    const LATE_OPEN_HOUR = 13;
    const SWITCH_HOUR = 14;
    const THAW_C = 1.0;
    const HARD_FREEZE_C = -2.0;
    const MILD_C = 7.0;
    const STALE_HIGH_C = 3.0;
    const BITTER_C = -18.0;
    const MAKING_HOURS = 4;
    const FEW_LIFTS = 0.25;
    /** Under this share of trails open (the resort's feed), never a Powder day. */
    const FEW_TRAILS = 0.30;
    /** Snow-to-water ratios: light, dry snow at or above, heavy, wet at or below. */
    const LIGHT_RATIO = 13;
    const HEAVY_RATIO = 8;
    /** Wind chill this cold or colder on the lifts (−25 °F): frostbite in about 30 minutes. */
    const CHILL_C = -31.7;
    /** Visibility under this many metres for 3+ lift hours: fog. */
    const FOG_M = 1000;
    /** A typical lapse rate, for the summit's temperature when it has no forecast of its own. */
    const LAPSE_C_PER_KM = 6.5;

    const RATINGS = ['powder' => 'Powder day', 'good' => 'Good', 'fair' => 'Fair', 'poor' => 'Poor', 'closed' => 'Closed'];
    /** For ranking days and resorts: higher is better. */
    /** Closed (outside the resort's season) scores below Poor; lists leave those days out. */
    const SCORES = ['powder' => 3, 'good' => 2, 'fair' => 1, 'poor' => 0, 'closed' => -1];
    const DAYS = 7;

    /**
     * $in keys:
     *  timeZone, now (Carbon),
     *  base, summit: hourly points (time, tempC, wetBulbC, snow) from the forecast,
     *  extras, summitExtras: [unix hour => windMph, gustMph, precipPct, precipType],
     *  snowIn: [unix hour => inches] (forecast),
     *  past: [unix hour => tempC, snowIn, making] (the log, hours before now),
     *  status: LiftStatus::forResort() or null,
     *  outlook: the stored model outlook, [date => low, high, median, agree] (optional),
     *  more: [unix hour => skyPct, visibilityM, qpfMm, snowLevelM] (WeatherService::hourlyMore, optional),
     *  baseFt, summitFt: the resort's elevations; state: its state or province (holidays);
     *  night: NightSkiing::forSlug(); windLimit: its learned wind limit (mph, WindLimits) or null;
     *  trails: ['open', 'total'] from its feed (the most open today or yesterday), or null;
     *  liftHours: LiftHours::forSlug() (its published lift hours), or null;
     *  season: ['planned' => SeasonStatus::planned(), 'feed' => SeasonStatus::feedFacts()], or null.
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
        $ctx = [
            'baseFt' => $in['baseFt'] ?? null,
            'summitFt' => $in['summitFt'] ?? null,
            'state' => $in['state'] ?? null,
            'night' => $in['night'] ?? null,
            'windLimit' => $in['windLimit'] ?? null,
            'trails' => $in['trails'] ?? null,
            'liftHours' => $in['liftHours'] ?? null,
            'season' => $in['season'] ?? null,
            'summitZone' => !empty($in['summit']),
        ];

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
            $day = self::day($date, $hours, $tz, $nowHour, $snowUntil, $summitGusts, $key === $today ? ($in['status'] ?? null) : null, $local, $in['outlook'][$key] ?? null, $ctx);
            if ($day === null) {
                continue;
            }
            // Wind, rain and ice, for that day's line in the 7-day outlook.
            $notes[$key] = array_values(array_filter($day['reasons'], fn ($r) => in_array($r['kind'], ['rain', 'wind', 'ice', 'fog'], true)));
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
            'today' => self::today($in, $hours, $tz, $nowHour, $local, $summitGusts, self::liftWindow($ctx, $local)),
            // Today, when the resort isn't open for the season (the band says so on top).
            'season' => ($season = SeasonStatus::on($ctx['season'], $local->copy()->startOfDay())) && $season['state'] !== 'open' ? $season : null,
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
        if (!$best || $best['score'] <= 0) {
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
            // The day's strongest lift-hour gust, for learning each mountain's wind limit (LogVerdicts).
            'gust' => $d['gust'] ?? null,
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
        $blank = ['tempC' => null, 'making' => false, 'snowIn' => null, 'gust' => null, 'wind' => null, 'pct' => null, 'type' => null,
            'sky' => null, 'vis' => null, 'qpf' => null, 'snowLevel' => null, 'summitTempC' => null, 'summitWind' => null, 'summitType' => null];
        $hours = [];
        foreach ($in['past'] ?? [] as $t => $row) {
            if ($t < $nowHour) {
                $hours[$t] = ['tempC' => $row['tempC'] ?? null, 'making' => (bool) ($row['making'] ?? false), 'snowIn' => $row['snowIn'] ?? null] + $blank;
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
            $more = $in['more'][$t] ?? [];
            $hours[$t] = [
                'tempC' => $point['tempC'] ?? null,
                'making' => (bool) ($point['snow'] ?? false) || (bool) ($summit[$t]['snow'] ?? false),
                'snowIn' => $in['snowIn'][$t] ?? null,
                'gust' => $top['gustMph'] ?? ($extra['gustMph'] ?? null),
                'wind' => $extra['windMph'] ?? null,
                'pct' => $extra['precipPct'] ?? null,
                'type' => $extra['precipType'] ?? null,
                'sky' => $more['skyPct'] ?? null,
                'vis' => $more['visibilityM'] ?? null,
                'qpf' => $more['qpfMm'] ?? null,
                'snowLevel' => $more['snowLevelM'] ?? null,
                'summitTempC' => $summit[$t]['tempC'] ?? null,
                'summitWind' => $top['windMph'] ?? null,
                'summitType' => $top['precipType'] ?? null,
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

    protected static function day(Carbon $date, array $hours, string $tz, int $nowHour, ?int $snowUntil, bool $summitGusts, ?array $status, Carbon $local, ?array $model = null, array $ctx = []): ?array
    {
        [$openHour, $closeHour] = self::liftWindow($ctx, $date);
        $lift = self::between($hours, self::at($date, $openHour, $tz), self::at($date, $closeHour, $tz));
        if (!$lift || max(array_keys($lift)) < $nowHour) {
            return null;
        }
        // Outside the resort's season: closed, whatever the weather.
        $season = SeasonStatus::on($ctx['season'] ?? null, $date);
        if ($season && $season['state'] !== 'open') {
            return [
                'rating' => 'closed', 'ratingLabel' => self::RATINGS['closed'], 'score' => self::SCORES['closed'],
                'early' => self::newSnow($hours, $date, $tz, $nowHour, $snowUntil) === null,
                'reasons' => [['kind' => 'season', 'f' => $season['text'], 'c' => $season['text']]],
                'crowds' => null, 'gust' => null, 'hours' => [], 'night' => null,
            ];
        }
        $poor = $fair = $good = $info = [];
        $powder = $cappedSnow = null;
        $kind = 'snow';
        $both = function (callable $text) use (&$kind) {
            return ['kind' => $kind, 'f' => $text('f'), 'c' => $text('c')];
        };
        $up = $summitGusts ? ' up top' : '';
        $hourOf = fn (int $t) => (int) Carbon::createFromTimestampUTC($t)->setTimezone($tz)->hour;
        [$windSome, $windLikely, $windClosed] = self::windLimits($ctx['windLimit'] ?? null);
        $skies = array_values(array_filter(array_column($lift, 'sky'), fn ($v) => $v !== null));
        $sky = count($skies) >= 5 ? array_sum($skies) / count($skies) : null;

        // New snow: how much, how light, and when it falls. Past NOAA's snow amounts, the
        // models' outlook (a range; never a Powder day).
        $snow = self::newSnow($hours, $date, $tz, $nowHour, $snowUntil);
        $early = $snow === null;
        $overnight = 0.0;
        if ($snow !== null && $snow >= self::SOME_SNOW_IN) {
            $window = self::between($hours, self::at($date->copy()->subDay(), 16, $tz), self::at($date, 14, $tz));
            $overnight = self::sumSnow(self::between($hours, self::at($date->copy()->subDay(), 16, $tz), self::at($date, $openHour, $tz))) / $snow;
            $daytime = self::sumSnow(self::between($hours, self::at($date, $openHour, $tz), self::at($date, 14, $tz))) / $snow;
            $ratio = self::snowRatio($window);
            $quality = $ratio === null ? 'new' : ($ratio >= self::LIGHT_RATIO ? 'light, dry' : ($ratio <= self::HEAVY_RATIO ? 'heavy, wet' : 'new'));
            $when = $overnight >= 0.7 ? ' overnight' : ($daytime >= 0.6 ? ', falling during the day' : '');
            $text = $both(fn ($u) => Units::snow($snow, $u) . " of {$quality} snow{$when}");
            if ($snow >= self::POWDER_IN && $quality !== 'heavy, wet') {
                $powder = $text;
            } else {
                $good[] = $text;
            }
        } elseif ($early && $model && ($model['median'] ?? 0) >= self::SOME_SNOW_IN) {
            $good[] = $both(fn ($u) => (!empty($model['agree']) ? 'Snow likely: ' : 'Snow possible: ') . Units::snowRange((float) $model['low'], (float) $model['high'], $u) . ' (weather models)');
        }
        $snowish = $snow ?? ($model['median'] ?? null);

        // Sun after a storm.
        $kind = 'sky';
        if ($snow !== null && $snow >= 2 && $overnight >= 0.7 && $sky !== null && $sky <= 30) {
            $good[] = $both(fn () => 'Bluebird: sun after fresh snow');
        }

        // Rain (or freezing rain, or a mix) at the base during lift hours: only in the
        // afternoon, only low down, or all the way up.
        $kind = 'rain';
        $wet = array_filter($lift, fn ($h) => in_array($h['type'], ['rain', 'freezing', 'mixed'], true) && $h['pct'] !== null);
        $likely = array_filter($wet, fn ($h) => $h['pct'] >= self::RAIN_LIKELY_PCT);
        $what = array_filter($wet, fn ($h) => $h['type'] === 'freezing') ? 'Freezing rain' : (array_filter($wet, fn ($h) => $h['type'] === 'rain') ? 'Rain' : 'Mixed rain and snow');
        if (count($likely) >= 2) {
            $first = $hourOf(min(array_keys($likely)));
            $above = array_values(array_filter(array_map(fn ($h) => self::snowAbove($h, $ctx), $likely), fn ($a) => $a !== null));
            $snowTop = $above && count(array_filter($above)) * 2 > count($above);
            if ($first >= 12) {
                $fair[] = $both(fn () => $what . ' from ' . self::clock($first) . ': ski the morning');
            } elseif ($snowTop) {
                $fair[] = $both(fn () => $what . ' at the base, snow up top');
            } elseif ($above) {
                $poor[] = $both(fn () => $what . ' likely, even up top');
            } else {
                $poor[] = $both(fn () => $what . ' likely at the base');
            }
        } elseif ($wet && max(array_column($wet, 'pct')) >= self::RAIN_CHANCE_PCT) {
            $pct = max(array_column($wet, 'pct'));
            $fair[] = $both(fn () => 'A chance of ' . strtolower($what) . ' (' . $pct . '%)');
        }

        // Wind holds, at the mountain's own limit once we've learned it.
        $kind = 'wind';
        $gusts = array_filter(array_column($lift, 'gust', null), fn ($g) => $g !== null);
        $gustsByHour = array_filter(array_map(fn ($h) => $h['gust'], $lift), fn ($g) => $g !== null);
        $gust = $gusts ? max($gusts) : null;
        $windy = array_keys(array_filter($gustsByHour, fn ($g) => $g >= $windSome));
        $from = $windy && $hourOf(min($windy)) >= 12 ? ' from ' . self::clock($hourOf(min($windy))) : '';
        if ($gust !== null && $gust >= $windClosed && $summitGusts) {
            // Summit gusts this strong close the upper mountain; lower lifts often still run.
            $fair[] = $both(fn ($u) => 'Gusts to ' . Units::speed($gust, $u) . ' up top' . $from . ': upper lifts likely closed');
        } elseif ($gust !== null && $gust >= $windClosed) {
            $poor[] = $both(fn ($u) => 'Gusts to ' . Units::speed($gust, $u) . $from . ': most lifts likely on hold');
        } elseif ($gust !== null && $gust >= $windLikely) {
            $fair[] = $both(fn ($u) => 'Gusts to ' . Units::speed($gust, $u) . $up . $from . ': wind holds likely');
        } elseif ($gust !== null && $gust >= $windSome) {
            $fair[] = $both(fn ($u) => 'Gusts to ' . Units::speed($gust, $u) . $up . $from . ': some lifts may hold');
        }

        // Lifts open today, from the resort's feed (only once lifts should be turning).
        $kind = 'lifts';
        if ($status && empty($status['stale']) && !empty($status['today']) && ($status['liftsTotal'] ?? 0) > 0
            && $local->hour >= $openHour - 1 && $local->hour < $closeHour) {
            $open = (int) $status['liftsOpen'];
            $total = (int) $status['liftsTotal'];
            $text = $open === 0 ? 'No lifts open today' : ($open < $total * self::FEW_LIFTS ? "Only {$open} of {$total} lifts open" : "{$open} of {$total} lifts open");
            if ($local->hour >= $openHour + 1 && $open < $total * self::FEW_LIFTS) {
                $poor[] = $both(fn () => $text);
            } else {
                $good[] = $both(fn () => $text);
            }
        }

        // Little terrain open (early season): never a Powder day (said only when it stops one).
        $trails = $ctx['trails'] ?? null;
        $capped = $trails && ($trails['total'] ?? 0) > 0 && ($trails['open'] ?? 0) > 0 && $trails['open'] < $trails['total'] * self::FEW_TRAILS;

        // Snowmaking the night before.
        $kind = 'making';
        $night = self::between($hours, self::at($date->copy()->subDay(), 18, $tz), self::at($date, 8, $tz));
        $making = count(array_filter($night, fn ($h) => $h['making']));
        if ($making >= self::MAKING_HOURS) {
            $good[] = $both(fn () => $making >= count($night) ? 'Cold enough to make snow all night' : "Cold enough to make snow for {$making} h overnight");
        }

        // Ice: a thaw the day before, then a hard freeze, and little new snow on top; when it
        // softens, and in spring with sun, corn snow by late morning.
        $kind = 'ice';
        $before = self::between($hours, self::at($date->copy()->subDay(), 9, $tz), self::at($date->copy()->subDay(), 17, $tz));
        $nightTemps = array_filter(array_column(self::between($hours, self::at($date->copy()->subDay(), 18, $tz), self::at($date, 9, $tz)), 'tempC'), fn ($c) => $c !== null);
        $beforeTemps = array_filter(array_column($before, 'tempC'), fn ($c) => $c !== null);
        if ($beforeTemps && $nightTemps && max($beforeTemps) > self::THAW_C && min($nightTemps) <= self::HARD_FREEZE_C && ($snowish === null || $snowish < 2)) {
            $soft = null;
            foreach ($lift as $t => $h) {
                if ($h['tempC'] !== null && $h['tempC'] >= 0.5) {
                    $soft = $hourOf($t);
                    break;
                }
            }
            if ($soft !== null && $soft <= $openHour) {
                // Above freezing from the first chair: it won't stay firm for long.
            } elseif ($soft !== null && $soft <= 13 && Hemisphere::isSpring($date, Hemisphere::southern($ctx['state'] ?? null)) && $sky !== null && $sky <= 50) {
                $kind = 'spring';
                $good[] = $both(fn () => 'Spring snow: firm early, soft by ' . self::clock($soft));
            } elseif ($soft !== null && $soft <= 14) {
                $fair[] = $both(fn () => 'Firm and icy early, softening by ' . self::clock($soft));
            } else {
                $fair[] = $both(fn () => 'Firm and icy early: a thaw, then a hard freeze');
            }
        }

        // Temperature and wind chill during lift hours.
        $kind = 'temp';
        $temps = array_filter(array_column($lift, 'tempC'), fn ($c) => $c !== null);
        $high = $temps ? max($temps) : null;
        $chill = self::chillLow($lift, !empty($ctx['summitZone']));
        if ($high !== null && $high >= self::MILD_C) {
            $fair[] = $both(fn ($u) => 'Soft, wet snow by afternoon (high of ' . Units::temp($high, $u) . ')');
        } elseif ($chill !== null && $chill <= self::CHILL_C) {
            $fair[] = $both(fn ($u) => 'Wind chill to ' . Units::temp($chill, $u) . ' on the lifts');
        } elseif ($high !== null && $high <= self::BITTER_C) {
            $fair[] = $both(fn ($u) => 'Bitter cold (high of ' . Units::temp($high, $u) . ')');
        }

        // Fog.
        $kind = 'fog';
        if (count(array_filter($lift, fn ($h) => $h['vis'] !== null && $h['vis'] < self::FOG_M)) >= 3) {
            $fair[] = $both(fn () => 'Fog likely: poor visibility');
        }

        // No new snow or snowmaking for three nights, and above freezing: worn, hard-packed.
        $kind = 'stale';
        $span = self::between($hours, self::at($date->copy()->subDays(3), 18, $tz), self::at($date, 8, $tz));
        if (!$early && count($span) >= 48 && $high !== null && $high > self::STALE_HIGH_C
            && !array_filter($span, fn ($h) => $h['making'])
            && array_sum(array_map(fn ($h) => (float) ($h['snowIn'] ?? 0), $span)) < self::SOME_SNOW_IN) {
            $fair[] = $both(fn () => 'No new snow or snowmaking in 3 days');
        }

        if ($capped && $powder) {
            $cappedSnow = $powder;
            $powder = null;
            $kind = 'terrain';
            $info[] = $both(fn () => "Only {$trails['open']} of {$trails['total']} trails open");
        }
        $rating = $poor ? 'poor' : ($powder ? 'powder' : ($fair ? 'fair' : 'good'));

        // Holiday crowds: a line of its own, never a reason or a change to the rating.
        $kind = 'crowds';
        $holiday = Holidays::on($date->format('Y-m-d'), $ctx['state'] ?? null);
        $crowds = $holiday ? $both(fn () => $rating === 'powder' ? "Holiday powder day ({$holiday}): get there early" : "Holiday crowds likely ({$holiday})") : null;

        $main = array_merge($poor, $powder ? [$powder] : [], $cappedSnow ? [$cappedSnow] : [], $fair);
        if (!$main && !$good) {
            $kind = 'calm';
            $main[] = $both(fn () => 'No rain, ice or strong wind in the forecast');
        }
        $reasons = array_merge($main, $info, $good);
        return [
            'rating' => $rating, 'ratingLabel' => self::RATINGS[$rating], 'score' => self::SCORES[$rating], 'early' => $early, 'reasons' => $reasons,
            'crowds' => $crowds,
            'gust' => $gust !== null ? (int) $gust : null,
            'hours' => self::strip($lift, $tz, $windSome),
            'night' => self::night($date, $hours, $tz, $nowHour, $ctx, $windSome, $windClosed, $closeHour),
        ];
    }

    /**
     * A day's lift window as [first hour, the hour after the last]: the resort's published
     * hours (8:30 to 3:30 is 8 to 16), no earlier than 8 and no later than 5 PM (many publish
     * one span that runs into night skiing; the evening is rated as night skiing). Resorts
     * that only open in the afternoon that day, or publish nothing, get 9 to 16.
     */
    public static function liftWindow(array $ctx, Carbon $date): array
    {
        $hours = LiftHours::on($ctx['liftHours'] ?? null, $date);
        if (!$hours || $hours['open'][0] >= self::LATE_OPEN_HOUR) {
            return [self::OPEN_HOUR, self::CLOSE_HOUR];
        }
        $open = max(self::EARLIEST_HOUR, $hours['open'][0]);
        $close = min(self::LATEST_CLOSE_HOUR, $hours['close'][0] + ($hours['close'][1] > 0 ? 1 : 0));
        return $close - $open >= 3 ? [$open, $close] : [self::OPEN_HOUR, self::CLOSE_HOUR];
    }

    /** "Some lifts may hold", "wind holds likely" and "on hold" gusts (mph): the learned limit, or 35 / 45 / 60. */
    public static function windLimits(?int $limit): array
    {
        if ($limit === null) {
            return [self::WIND_POSSIBLE_MPH, self::WIND_LIKELY_MPH, self::WIND_CLOSED_MPH];
        }
        return [$limit - 10, $limit, max(self::WIND_CLOSED_MPH, $limit + 10)];
    }

    /** Snow up top in a wet hour: the snow level, the summit's own forecast, or the lapse rate; null when we can't tell. */
    protected static function snowAbove(array $h, array $ctx): ?bool
    {
        $baseFt = $ctx['baseFt'] ?? null;
        $summitFt = $ctx['summitFt'] ?? null;
        if ($h['snowLevel'] !== null && $summitFt) {
            return $h['snowLevel'] <= $summitFt * 0.3048 - 150;
        }
        if ($h['summitType'] !== null) {
            return $h['summitType'] === 'snow';
        }
        if ($h['summitTempC'] !== null) {
            return $h['summitTempC'] <= 0.5;
        }
        if ($h['tempC'] !== null && $baseFt && $summitFt && $summitFt > $baseFt) {
            return $h['tempC'] - self::LAPSE_C_PER_KM * (($summitFt - $baseFt) * 0.3048 / 1000) <= 0.5;
        }
        return null;
    }

    protected static function sumSnow(array $rows): float
    {
        return array_sum(array_map(fn ($h) => (float) ($h['snowIn'] ?? 0), $rows));
    }

    /** Snow to water over the hours it snows (US forecasts; Open-Meteo's ratio is fixed), or null with too little to go on. */
    protected static function snowRatio(array $rows): ?float
    {
        $snowMm = $water = 0.0;
        $unknown = 0.0;
        foreach ($rows as $h) {
            $in = (float) ($h['snowIn'] ?? 0);
            if ($in <= 0) {
                continue;
            }
            if ($h['qpf'] === null) {
                $unknown += $in;
                continue;
            }
            $snowMm += $in * 25.4;
            $water += (float) $h['qpf'];
        }
        if ($water < 2 || $snowMm / 25.4 < $unknown) {
            return null;
        }
        return $snowMm / $water;
    }

    /** The coldest wind chill (°C) over the hours: the summit's temperature and wind where it has its own forecast. */
    protected static function chillLow(array $rows, bool $summitZone): ?float
    {
        $low = null;
        foreach ($rows as $h) {
            [$c, $mph] = $summitZone && $h['summitTempC'] !== null && $h['summitWind'] !== null ? [$h['summitTempC'], $h['summitWind']] : [$h['tempC'], $h['wind']];
            if ($c === null || $mph === null) {
                continue;
            }
            $chill = self::windChill((float) $c, (float) $mph);
            $low = $low === null ? $chill : min($low, $chill);
        }
        return $low;
    }

    /** The NWS wind chill (°C) for a temperature (°C) and sustained wind (mph); the air temperature above 50 °F or under 3 mph. */
    public static function windChill(float $c, float $mph): float
    {
        $f = $c * 9 / 5 + 32;
        if ($f > 50 || $mph < 3) {
            return $c;
        }
        $v = pow($mph, 0.16);
        return (35.74 + 0.6215 * $f - 35.75 * $v + 0.4275 * $f * $v - 32) * 5 / 9;
    }

    /** "11 AM", "noon", "2 PM". */
    protected static function clock(int $hour): string
    {
        return $hour === 12 ? 'noon' : ($hour > 12 ? ($hour - 12) . ' PM' : $hour . ' AM');
    }

    /** Lift hours one by one for the resort page's strip: what the hour looks like, the temperature and gusts. */
    protected static function strip(array $lift, string $tz, int $windSome): array
    {
        $out = [];
        foreach ($lift as $t => $h) {
            $hour = (int) Carbon::createFromTimestampUTC($t)->setTimezone($tz)->hour;
            $wetType = in_array($h['type'], ['rain', 'freezing', 'mixed'], true) && ($h['pct'] ?? 0) >= self::RAIN_LIKELY_PCT ? $h['type'] : null;
            $look = match (true) {
                $wetType !== null => $wetType,
                ($h['snowIn'] ?? 0) >= 0.1 || ($h['type'] === 'snow' && ($h['pct'] ?? 0) >= self::RAIN_LIKELY_PCT) => 'snow',
                $h['gust'] !== null && $h['gust'] >= $windSome => 'wind',
                $h['vis'] !== null && $h['vis'] < self::FOG_M => 'fog',
                $h['sky'] !== null && $h['sky'] <= 30 => 'sun',
                $h['sky'] !== null && $h['sky'] < 70 => 'partly',
                default => 'cloud',
            };
            $out[] = [
                'hour' => $hour,
                'label' => $hour === 12 ? '12' : (string) ($hour > 12 ? $hour - 12 : $hour),
                'look' => $look,
                'temp' => $h['tempC'] !== null ? ['f' => Units::temp($h['tempC'], 'f'), 'c' => Units::temp($h['tempC'], 'c')] : null,
                'gust' => $h['gust'] !== null ? ['f' => Units::speed($h['gust'], 'f'), 'c' => Units::speed($h['gust'], 'c')] : null,
            ];
        }
        return $out;
    }

    /** The evening (the day's lift close to night closing) on a night the resort runs night skiing, rated the same way without the morning's snow. */
    protected static function night(Carbon $date, array $hours, string $tz, int $nowHour, array $ctx, int $windSome, int $windClosed, int $dayClose = self::CLOSE_HOUR): ?array
    {
        $close = NightSkiing::closeOn($ctx['night'] ?? null, $date);
        if (!$close) {
            return null;
        }
        $end = self::at($date, $close['hour'], $tz)->addMinutes($close['minute']);
        $eve = self::between($hours, self::at($date, $dayClose, $tz), $end);
        if (!$eve || max(array_keys($eve)) < $nowHour) {
            return null;
        }
        $poor = $fair = $good = [];
        $both = fn (string $kind, callable $text) => ['kind' => $kind, 'f' => $text('f'), 'c' => $text('c')];
        if (count(array_filter($eve, fn ($h) => in_array($h['type'], ['rain', 'freezing', 'mixed'], true) && ($h['pct'] ?? 0) >= self::RAIN_LIKELY_PCT)) >= 2) {
            $poor[] = $both('rain', fn () => 'Rain likely this evening');
        }
        $gusts = array_filter(array_column($eve, 'gust'), fn ($g) => $g !== null);
        $gust = $gusts ? max($gusts) : null;
        if ($gust !== null && $gust >= $windClosed) {
            $poor[] = $both('wind', fn ($u) => 'Gusts to ' . Units::speed($gust, $u) . ': lifts likely on hold');
        } elseif ($gust !== null && $gust >= $windSome) {
            $fair[] = $both('wind', fn ($u) => 'Gusts to ' . Units::speed($gust, $u));
        }
        $chill = self::chillLow($eve, false);
        if ($chill !== null && $chill <= self::CHILL_C) {
            $fair[] = $both('temp', fn ($u) => 'Wind chill to ' . Units::temp($chill, $u));
        }
        $fresh = round(self::sumSnow($eve), 1);
        if ($fresh >= self::SOME_SNOW_IN) {
            $good[] = $both('snow', fn ($u) => Units::snow($fresh, $u) . ' of new snow this evening');
        }
        $rating = $poor ? 'poor' : ($fair ? 'fair' : 'good');
        $reasons = array_merge($poor, $fair, $good) ?: [$both('calm', fn () => 'No rain or strong wind this evening')];
        return ['close' => $close['label'], 'rating' => $rating, 'ratingLabel' => self::RATINGS[$rating], 'reasons' => array_slice($reasons, 0, 2)];
    }


    /** Today's facts: temperature now, new snow since yesterday afternoon, gusts, lifts open. */
    protected static function today(array $in, array $hours, string $tz, int $nowHour, Carbon $local, bool $summitGusts, array $window = [self::OPEN_HOUR, self::CLOSE_HOUR]): array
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
            && $local->hour >= $window[0] - 1 && $local->hour < $window[1]) {
            $facts[] = ['label' => 'Lifts open, ' . $status['at'], 'value' => $both(fn () => $status['liftsOpen'] . ' of ' . $status['liftsTotal'])];
        }
        return $facts;
    }
}
