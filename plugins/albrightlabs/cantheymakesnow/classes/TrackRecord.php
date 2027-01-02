<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use AlbrightLabs\CanTheyMakeSnow\Console\LogVerdicts;
use AlbrightLabs\CanTheyMakeSnow\Models\Resort;

/**
 * How we did (/how-we-did, and a line or two on resort pages): what we said beside what came of it,
 * from the logs we already keep. Worked out once a day (ctms:track-record) and kept in TABLE.
 *
 * - wind: the morning's wind warnings (LogVerdicts, about 9:45) beside lifts on hold at about 11:45 and 2:45;
 * - snow and making: what each of the three days before said first thing (forecast_snapshots) beside
 *   the day as the hourly log ended up (resort_days: the last forecast before each hour). Forecast
 *   against forecast: how much ours moved, not how much fell;
 * - ratings: the same snapshots' ratings beside the one that stood that morning;
 * - skiers: answers to "Were you there?" (DayVotes) beside that morning's rating.
 *
 * Everything counts resort days (one resort, one day), and one storm is many of them, so every figure
 * also says how many different days it covers. None is given on fewer than MIN_CASES cases or MIN_DAYS days.
 */
class TrackRecord
{
    const TABLE = 'albrightlabs_cantheymakesnow_track_records';
    const MIN_CASES = 30;
    const MIN_DAYS = 5;
    /** Days ahead we compare. */
    const AHEAD = [1, 2, 3];
    /** Hours of a day that must be logged (23: the day the clocks go forward). */
    const FULL_DAY = 23;
    /** "Some new snow" and a big day, in inches. */
    const SNOW_IN = 1.0;
    const BIG_IN = 6.0;
    /** Snowmaking hours this close count as right. */
    const CLOSE_HOURS = 2;
    /** The wet-bulb formula changed on December 7, 2026: snowmaking hours forecast before this can't be compared. */
    const WET_BULB_SINCE = '2026-12-08';
    /** A mountain's own wind record needs this many warned days with a lift report. */
    const WIND_DAYS = 5;
    /**
     * A lift report that shows a hold on this share of the days we didn't warn, from this many of them on, uses the
     * word for something else (a lift that hasn't opened yet, say). Judged on those days alone, or a windy mountain
     * we warn about rightly would go too; and set high, since leaving out a mountain we keep missing would flatter us.
     */
    const ODD_SHARE = 0.8;
    const ODD_DAYS = 5;
    /** When the forecasts' ratings began to be kept (the page says so while there are too few). */
    const RATINGS_SINCE = '2027-01-02';

    // ---- Working it out --------------------------------------------------------------------

    /** Everything the page shows, from the last year of logs. */
    public static function workOut(?Carbon $now = null): array
    {
        $now = ($now ?: Carbon::now('UTC'))->copy()->utc();
        $since = $now->copy()->subYear()->toDateString();
        $ids = Resort::isEnabled()->orderBy('id')->pluck('id')->all();
        $left = [];
        $forecasts = self::forecasts(self::cases($ids, $since, $left));
        return [
            'on' => $now->copy()->setTimezone('America/New_York')->toDateString(),
            'wind' => self::wind(DB::table(LogVerdicts::TABLE)->whereIn('resort_id', $ids ?: [0])->where('date', '>=', $since)->whereNotNull('lifts_total')->orderBy('id')->cursor()),
            ...$forecasts,
            'skiers' => self::skiers(DayVotes::withRatings($since)),
            // Pairs that couldn't be compared, and why (the command prints them).
            'left' => $left,
        ];
    }

    /** Work it out and keep it, one row a day. */
    public static function keep(?Carbon $now = null): array
    {
        $data = self::workOut($now);
        DB::table(self::TABLE)->updateOrInsert(['date' => $data['on']], ['data' => json_encode($data), 'created_at' => Carbon::now('UTC')]);
        return $data;
    }

    /** The newest one kept, or null before the first. */
    public static function latest(): ?array
    {
        $kept = DB::table(self::TABLE)->orderByDesc('date')->value('data');
        return $kept === null ? null : json_decode($kept, true);
    }

    /**
     * Each finished resort day we'd forecast on all three days before, 50 resorts at a time: resort, date, us, and
     * for snow (inches), making (hours) and rating what we said 1, 2 and 3 days ahead and how it ended up
     * ([1 => said, 2 => said, 3 => said, 'last' => last]), or null where that can't be compared. The same days for
     * all three, or the lines couldn't be set side by side: NOAA often has no snow amounts three days out, and
     * resorts joined at different times. $left counts the days left out, by reason.
     */
    public static function cases(array $ids, string $since, array &$left = []): \Generator
    {
        $left = ['part' => 0, 'missing' => 0, 'noSnow' => 0, 'formula' => 0, 'natural' => 0];
        $resorts = Resort::whereIn('id', $ids ?: [0])->get(['id', 'slug', 'state', 'time_zone'])->keyBy('id');
        $natural = array_flip(SnowmakingFacts::naturalSlugs());
        // Hours logged from the backup forecast have no snow amount: that day's total would be too low.
        $blank = [];
        foreach (DB::table(SeasonHistory::TABLE)->whereNull('snow_in')->where('hour', '>=', $since)->orderBy('id')->cursor() as $h) {
            if ($r = $resorts[$h->resort_id] ?? null) {
                $blank[$h->resort_id][Carbon::parse($h->hour, 'UTC')->setTimezone($r->time_zone ?: 'America/New_York')->toDateString()] = true;
            }
        }
        $number = [];
        $dayNumber = function (string $date) use (&$number) {
            return $number[$date] ??= intdiv(strtotime($date . ' UTC'), 86400);
        };
        foreach (array_chunk($ids, 50) as $chunk) {
            $days = $mornings = $said = [];
            foreach (DB::table(SeasonHistory::DAYS_TABLE)->whereIn('resort_id', $chunk)->where('date', '>=', $since)->get(['resort_id', 'date', 'sm_hours', 'snow_in', 'hours_logged']) as $d) {
                $days[$d->resort_id][substr($d->date, 0, 10)] = $d;
            }
            foreach (DB::table(LogVerdicts::TABLE)->whereIn('resort_id', $chunk)->where('date', '>=', $since)->get(['resort_id', 'date', 'rating', 'kinds']) as $m) {
                // (Not a day the resort may not have opened: that rating was never more than "check first".)
                if (self::rated($m->rating) && !array_intersect(DayVerdict::CHECKS, explode(',', (string) $m->kinds))) {
                    $mornings[$m->resort_id][substr($m->date, 0, 10)] = $m->rating;
                }
            }
            foreach (DB::table(ResortHistory::SNAPSHOTS)->whereIn('resort_id', $chunk)->where('issued_on', '>=', $since)->whereColumn('target_date', '>', 'issued_on')->orderBy('id')
                ->select(['resort_id', 'issued_on', 'target_date', 'sm_hours', 'snow_in', 'hours_covered', 'rating'])->cursor() as $s) {
                $ahead = $dayNumber($date = substr($s->target_date, 0, 10)) - $dayNumber(substr($s->issued_on, 0, 10));
                if (in_array($ahead, self::AHEAD, true)) {
                    $said[$s->resort_id][$date][$ahead] = $s;
                }
            }
            foreach ($said as $id => $dates) {
                foreach ($dates as $date => $kept) {
                    $day = $days[$id][$date] ?? null;
                    $morning = $mornings[$id][$date] ?? null;
                    if (!$day && !$morning) {
                        continue; // still ahead
                    }
                    if (count($kept) < count(self::AHEAD)) {
                        $left['missing']++;
                        continue;
                    }
                    $of = fn (string $column, $last) => array_map(fn ($s) => $s->$column, $kept) + ['last' => $last];
                    $snow = $making = $rating = null;
                    if ($day && ($day->hours_logged < self::FULL_DAY || min($of('hours_covered', 24)) < self::FULL_DAY)) {
                        $left['part']++;
                    } elseif ($day) {
                        if (in_array(null, $of('snow_in', 0), true) || isset($blank[$id][$date])) {
                            $left['noSnow']++;
                        } else {
                            $snow = array_map(fn ($in) => round((float) $in, 1), $of('snow_in', $day->snow_in));
                        }
                        if (isset($natural[$resorts[$id]->slug])) {
                            $left['natural']++; // no snow guns: we always say 0 hours there
                        } elseif (min(array_map(fn ($s) => substr($s->issued_on, 0, 10), $kept)) < self::WET_BULB_SINCE) {
                            $left['formula']++;
                        } else {
                            $making = array_map('intval', $of('sm_hours', $day->sm_hours));
                        }
                    }
                    if ($morning && array_filter($kept, fn ($s) => self::rated($s->rating)) === $kept) {
                        $rating = $of('rating', $morning);
                    }
                    if ($snow || $making || $rating) {
                        yield ['resort' => (int) $id, 'date' => (string) $date, 'us' => Resort::countryOf($resorts[$id]->state) === 'US', 'snow' => $snow, 'making' => $making, 'rating' => $rating];
                    }
                }
            }
        }
    }

    /**
     * The figures for snow, snowmaking hours and ratings from cases(), each by days ahead.
     * - snow: 'said' (of the days we said an inch or more, how many still had it at the end), 'fell' (of the
     *   days that had it at the end, how many we'd said), 'big' (said, for BIG_IN), 'cases' and how many were in the 'us';
     * - making: 'mixed' (days with 1 to 23 hours in any of the four forecasts, the last one too: within CLOSE_HOURS?) and 'all' (easy days too);
     * - ratings: 'same', with how many went 'up' and 'down' by that morning.
     */
    public static function forecasts(iterable $cases): array
    {
        $t = [];
        $count = ['cases' => 0, 'us' => 0];
        $up = $down = array_fill_keys(self::AHEAD, 0);
        foreach ($cases as $c) {
            $add = function (string $what, int $ahead, bool $hit) use (&$t, $c) {
                self::add($t[$what][$ahead], $hit, $c['date'], $c['resort']);
            };
            if ($c['snow']) {
                $count['cases']++;
                $count['us'] += $c['us'] ? 1 : 0;
            }
            foreach (self::AHEAD as $a) {
                if ($c['snow']) {
                    [$said, $last] = [$c['snow'][$a], $c['snow']['last']];
                    if ($said >= self::SNOW_IN) {
                        $add('said', $a, $last >= self::SNOW_IN);
                    }
                    if ($last >= self::SNOW_IN) {
                        $add('fell', $a, $said >= self::SNOW_IN);
                    }
                    if ($said >= self::BIG_IN) {
                        $add('big', $a, $last >= self::BIG_IN);
                    }
                }
                if ($c['making']) {
                    $last = $c['making']['last'];
                    $close = abs($c['making'][$a] - $last) <= self::CLOSE_HOURS;
                    $add('all', $a, $close);
                    // (By any of them, not by how the day ended: a day we called mixed that went all one way was no easy one.)
                    if (array_filter($c['making'], fn ($h) => $h >= 1 && $h <= 23)) {
                        $add('mixed', $a, $close);
                    }
                }
                if ($c['rating']) {
                    $moved = DayVerdict::SCORES[$c['rating']['last']] <=> DayVerdict::SCORES[$c['rating'][$a]];
                    $add('same', $a, $moved === 0);
                    $up[$a] += $moved > 0 ? 1 : 0;
                    $down[$a] += $moved < 0 ? 1 : 0;
                }
            }
        }
        $figures = fn (string $what) => array_combine(self::AHEAD, array_map(fn ($a) => self::figure($t[$what][$a] ?? null), self::AHEAD));
        $section = function (array $sets, string $lead, array $more = []) use (&$t) {
            $tallies = array_merge(...array_map(fn ($what) => array_values($t[$what] ?? []), array_keys($sets)));
            return ['ready' => $sets[$lead][1]['pct'] !== null] + self::span(...$tallies) + $sets + $more;
        };
        return [
            'snow' => $section(['said' => $figures('said'), 'fell' => $figures('fell'), 'big' => $figures('big')], 'said', $count),
            'making' => $section(['mixed' => $figures('mixed'), 'all' => $figures('all')], 'mixed'),
            'ratings' => $section(['same' => $figures('same')], 'same', ['up' => $up, 'down' => $down]),
        ];
    }

    /**
     * Wind warnings beside lifts on hold, from verdict_checks rows with a lift report:
     * 'warned' and 'calm' (days we did and didn't warn: was a lift on hold?), 'holds' (of the days with one
     * on hold, how many we'd warned on), 'idle' (days left out) and 'idleWarned' (of those, how many we'd warned on), 'showed' (resorts that have shown a hold),
     * 'odd' (resorts left out because their report uses "hold" for something else: resort, and held of the days
     * we didn't warn) and 'withOdd' (the three figures with those in, so what leaving them out does is plain).
     */
    public static function wind(iterable $rows): array
    {
        $idle = $idleWarned = 0;
        $byResort = [];
        foreach ($rows as $r) {
            $day = self::windDay($r);
            $r = (array) $r;
            if ($day) {
                $byResort[(int) $r['resort_id']][] = $day + ['date' => substr($r['date'], 0, 10)];
            }
            if ($day === false) {
                $idle++;
                $idleWarned += in_array('wind', explode(',', (string) $r['kinds']), true) ? 1 : 0;
            }
        }
        $odd = [];
        foreach ($byResort as $resort => $days) {
            if (self::oddHolds($days)) {
                $quiet = array_filter($days, fn ($d) => !$d['warned']);
                $odd[] = ['resort' => $resort, 'held' => count(array_filter($quiet, fn ($d) => $d['held'])), 'of' => count($quiet)];
            }
        }
        $kept = array_diff_key($byResort, array_flip(array_column($odd, 'resort')));
        $all = self::windFigures($byResort);
        $figures = self::windFigures($kept);
        return ['ready' => $figures['warned']['pct'] !== null && $figures['calm']['pct'] !== null] + $figures + [
            'idle' => $idle,
            'idleWarned' => $idleWarned,
            'showed' => count(array_filter($kept, fn ($days) => (bool) array_filter($days, fn ($d) => $d['held']))),
            'odd' => $odd,
            'withOdd' => array_intersect_key($all, ['warned' => 1, 'calm' => 1, 'holds' => 1]),
        ];
    }

    /** The span and the three figures, from each resort's counted days. */
    protected static function windFigures(array $byResort): array
    {
        $warned = $calm = $holds = null;
        foreach ($byResort as $resort => $days) {
            foreach ($days as $d) {
                $d['warned'] ? self::add($warned, $d['held'], $d['date'], $resort) : self::add($calm, $d['held'], $d['date'], $resort);
                if ($d['held']) {
                    self::add($holds, $d['warned'], $d['date'], $resort);
                }
            }
        }
        return self::span($warned, $calm) + ['warned' => self::figure($warned), 'calm' => self::figure($calm), 'holds' => self::figure($holds)];
    }

    /** The same of a resort's logged days (verdict_checks rows): its holds then teach us no wind limit either (ctms:learn-wind-limits). */
    public static function misusesHolds(iterable $rows): bool
    {
        return self::oddHolds(array_values(array_filter(array_map([self::class, 'windDay'], [...$rows]))));
    }

    /** Whether a resort's counted days (windDay) show its report uses "hold" for something else (ODD_SHARE). */
    protected static function oddHolds(array $days): bool
    {
        $quiet = array_filter($days, fn ($d) => !$d['warned']);
        return count($quiet) >= self::ODD_DAYS && count(array_filter($quiet, fn ($d) => $d['held'])) >= self::ODD_SHARE * count($quiet);
    }

    /**
     * One logged day: whether we'd warned of wind and whether a lift was on hold. Null for a day the resort
     * was closed or had no report, and false for one on which nothing ran and nothing was on hold (shut
     * midweek, not open yet, or shut for wind and marked closed: we can't tell which).
     */
    protected static function windDay($row): array|false|null
    {
        $r = (array) $row;
        if (($r['lifts_total'] ?? 0) <= 0 || !self::rated($r['rating']) || ($r['lifts_open_11'] === null && $r['lifts_open_14'] === null)) {
            return null;
        }
        $held = $r['holds_11'] > 0 || $r['holds_14'] > 0;
        if (!$held && !$r['lifts_open_11'] && !$r['lifts_open_14']) {
            return false;
        }
        return ['warned' => in_array('wind', explode(',', (string) $r['kinds']), true), 'held' => $held];
    }

    /** What skiers said (DayVotes::withRatings rows: resort_id, date, answer, n of them, rating), by that morning's rating: how many said Great or Good. */
    public static function skiers(iterable $rows): array
    {
        $t = $places = ['good' => null, 'fair' => null, 'poor' => null];
        foreach ($rows as $r) {
            if (self::rated($r->rating)) {
                $key = $r->rating === 'powder' ? 'good' : $r->rating;
                for ($i = 0; $i < ($r->n ?? 1); $i++) {
                    self::add($t[$key], in_array($r->answer, ['great', 'good'], true), substr($r->date, 0, 10), (int) $r->resort_id);
                }
                $places[$key][$r->resort_id . ' ' . substr($r->date, 0, 10)] = true;
            }
        }
        // (Thirty answers can come from one hill on one day, or one person: it takes that many different resort days.)
        $figures = [];
        foreach ($t as $key => $tally) {
            $figures[$key] = self::figure($tally);
            if (count($places[$key] ?? []) < self::MIN_CASES) {
                $figures[$key]['pct'] = null;
            }
        }
        return ['ready' => $figures['good']['pct'] !== null] + self::span(...array_values($t)) + $figures;
    }

    protected static function rated(?string $rating): bool
    {
        return (DayVerdict::SCORES[$rating ?? ''] ?? -1) >= 0;
    }

    /** One more case in a tally. */
    protected static function add(?array &$t, bool $hit, string $date, int $resort): void
    {
        $t ??= ['hits' => 0, 'of' => 0, 'dates' => [], 'resorts' => []];
        $t['hits'] += $hit ? 1 : 0;
        $t['of']++;
        $t['dates'][$date] = ($t['dates'][$date] ?? 0) + 1;
        $t['resorts'][$resort] = true;
    }

    /**
     * A tally as a figure: hits, misses, of, days, resorts, and pct, null on too few cases or days.
     * 'busiest' is the day with the most cases: [date, cases].
     */
    protected static function figure(?array $t): array
    {
        $t ??= ['hits' => 0, 'of' => 0, 'dates' => [], 'resorts' => []];
        $days = count($t['dates']);
        return [
            'hits' => $t['hits'], 'misses' => $t['of'] - $t['hits'], 'of' => $t['of'], 'days' => $days, 'resorts' => count($t['resorts']),
            'pct' => $t['of'] >= self::MIN_CASES && $days >= self::MIN_DAYS ? self::percent($t['hits'], $t['of']) : null,
            'busiest' => $days ? [array_search(max($t['dates']), $t['dates'], true), max($t['dates'])] : null,
        ];
    }

    /** Whole percent, never 100 with a miss or 0 with a hit. */
    public static function percent(int $hits, int $of): int
    {
        $pct = (int) round($hits / $of * 100);
        return min($hits < $of ? 99 : 100, max($hits > 0 ? 1 : 0, $pct));
    }

    /** What several tallies cover together: from, to, days, resorts. */
    protected static function span(?array ...$tallies): array
    {
        $dates = $resorts = [];
        foreach (array_filter($tallies) as $t) {
            $dates += $t['dates'];
            $resorts += $t['resorts'];
        }
        ksort($dates);
        return ['from' => array_key_first($dates), 'to' => array_key_last($dates), 'days' => count($dates), 'resorts' => count($resorts)];
    }

    // ---- On a resort's page ----------------------------------------------------------------

    /**
     * Which of the days shown have moved since yesterday's first forecast, in a line, or null. $days: the
     * verdict's (date, name, rating, reasons). Nothing for a day that's closed, or may be, either time.
     */
    public static function moved(string $slug, array $days, ?Carbon $now = null): ?string
    {
        $resort = Resort::where('slug', $slug)->first(['id', 'time_zone']);
        if (!$resort || !$days) {
            return null;
        }
        $yesterday = ($now ?: Carbon::now('UTC'))->copy()->setTimezone($resort->time_zone ?: 'America/New_York')->subDay()->toDateString();
        $before = DB::table(ResortHistory::SNAPSHOTS)->where('resort_id', $resort->id)->where('issued_on', $yesterday)->whereNotNull('rating')
            ->get(['target_date', 'rating'])->mapWithKeys(fn ($s) => [substr($s->target_date, 0, 10) => $s->rating])->all();
        return self::movedText($days, $before);
    }

    /** The line for moved(). $before: yesterday's ratings by date. */
    public static function movedText(array $days, array $before): ?string
    {
        $word = fn (string $rating) => $rating === 'powder' ? 'a powder day' : DayVerdict::RATINGS[$rating];
        $better = $worse = [];
        foreach ($days as $d) {
            $was = $before[$d['date']] ?? null;
            if (!self::rated($was) || !self::rated($d['rating']) || $was === $d['rating'] || array_intersect(DayVerdict::CHECKS, array_column($d['reasons'] ?? [], 'kind'))) {
                continue;
            }
            $move = [$d['name'], $word($was)];
            DayVerdict::SCORES[$d['rating']] > DayVerdict::SCORES[$was] ? $better[] = $move : $worse[] = $move;
        }
        if (count($better) + count($worse) === 1) {
            [$name, $was] = ($better ?: $worse)[0];
            return "{$name} was {$was} in yesterday’s first forecast, so it’s looking " . ($better ? 'better.' : 'worse.');
        }
        $list = fn (array $moves) => self::listed(array_map(fn ($m) => (in_array($m[0], ['Today', 'Tomorrow'], true) ? strtolower($m[0]) : $m[0]) . " (was {$m[1]})", $moves));
        return match (true) {
            $better && $worse => "Better than in yesterday’s first forecast: {$list($better)}. Worse: {$list($worse)}.",
            (bool) $better => "Better than in yesterday’s first forecast: {$list($better)}.",
            (bool) $worse => "Worse than in yesterday’s first forecast: {$list($worse)}.",
            default => null,
        };
    }

    /** "a", "a and b", "a, b and c". */
    protected static function listed(array $items): string
    {
        $last = array_pop($items);
        return $items ? implode(', ', $items) . " and {$last}" : (string) $last;
    }

    /** What a resort's page shows under "Should I go?": the days to ask visitors about, what skiers said, and its wind record. */
    public static function at(string $slug, ?Carbon $now = null): array
    {
        $resort = Resort::where('slug', $slug)->first(['id', 'state', 'time_zone']);
        return $resort ? [
            'ask' => DayVotes::days($resort->id, $resort->time_zone, $now),
            'said' => DayVotes::said($resort->id, $resort->time_zone, $now),
            'wind' => self::windLine($resort->id, $resort->state, $now),
        ] : ['ask' => [], 'said' => null, 'wind' => null];
    }

    /**
     * This season's wind warnings at one mountain, from WIND_DAYS warned days with a lift report on, in a
     * line, or null. Counts only: too few days for a share.
     */
    public static function windLine(int $resortId, ?string $state, ?Carbon $now = null): ?string
    {
        $from = Hemisphere::seasonStart($now ?: Carbon::now('UTC'), Hemisphere::southern($state))->toDateString();
        return self::windText(DB::table(LogVerdicts::TABLE)->where('resort_id', $resortId)->where('date', '>=', $from)->whereNotNull('lifts_total')->orderBy('date')->get());
    }

    /** The line for windLine(), from a resort's logged days, oldest first. */
    public static function windText(iterable $rows): ?string
    {
        $since = null;
        $days = [];
        foreach ($rows as $r) {
            if ($day = self::windDay($r)) {
                $since ??= Carbon::parse(((array) $r)['date'])->format('F j');
                $days[] = $day;
            }
        }
        if (self::oddHolds($days)) {
            return null; // its holds say nothing about wind
        }
        $count = fn (bool $warned, bool $heldOnly) => count(array_filter($days, fn ($d) => $d['warned'] === $warned && ($d['held'] || !$heldOnly)));
        [$warned, $held, $calm, $calmHeld] = [$count(true, false), $count(true, true), $count(false, false), $count(false, true)];
        if ($warned < self::WIND_DAYS) {
            return null;
        }
        $of = fn (int $n, int $all) => match ($n) { 0 => 'none', $all => 'all', default => (string) $n } . ' of ';
        return "Since {$since} we’ve warned of wind here on {$warned} days when lifts ran or were on hold. A lift was on hold on " . $of($held, $warned) . 'them'
            . ($calm >= self::WIND_DAYS ? ', and on ' . $of($calmHeld, $calm) . "the {$calm} days we didn’t warn" : '') . '.';
    }
}
