<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

use Carbon\Carbon;

/**
 * What's true at a resort today, there: open for the season or not and how we know (SeasonStatus),
 * its lifts' hours, its nights and how to get there without a car. The one place that works this
 * out, so a resort's page, its state's page and the lists (ResortLists) always agree.
 */
class SeasonFacts
{
    /**
     * $resort: a Resort, or anything with id, slug, state and time_zone. $status: LiftStatus::forResort(),
     * or null. $timeZone: the forecast's, for a resort without its own. Returns:
     *  date: today there (Y-m-d); season: what SeasonStatus::on() takes ('planned', 'feed', 'south');
     *  on: its answer for today, or null; state: 'open', 'not-yet' or 'closed' for the hours' words
     *  (an old notice counts as 'not-yet': its hours read "Once it opens"; no word at all as 'open');
     *  hours, night, transport: LiftHours::, NightSkiing:: and GettingThere::summary(); entry: its
     *  LiftHours entry; status: $status.
     */
    public static function today(object $resort, ?array $status = null, ?Carbon $now = null, ?string $timeZone = null): array
    {
        $now = ($now ?? Carbon::now('UTC'))->copy();
        $timeZone = $timeZone ?: ($resort->time_zone ?: 'America/New_York');
        $here = $now->copy()->setTimezone($resort->time_zone ?: $timeZone);
        $season = ['planned' => SeasonStatus::planned($resort->slug), 'feed' => SeasonStatus::feedFacts($resort->id, $status, $timeZone, $now), 'south' => Hemisphere::southern($resort->state)];
        $on = SeasonStatus::on($season + ['now' => $here->toDateString()], $here->copy()->startOfDay());
        // (No word that it has opened: its hours read "Once it opens", not "today". Not so in May, when it's no word that it has closed.)
        $state = !empty($on['check']) && empty($on['ending']) ? 'not-yet' : ($on['state'] ?? 'open');
        $entry = LiftHours::forSlug($resort->slug);
        $nights = NightSkiing::forSlug($resort->slug);
        $recorded = SeasonStatus::recorded($resort->slug);
        $hours = LiftHours::summary($entry, $here, $state, $resort->state, $recorded['opens'] ?? null, $recorded['closes'] ?? null);
        // Its lift feed shows it running after all.
        if (self::running($status) && preg_match('/^(Closed|May open)/', (string) ($hours['now'] ?? ''))) {
            $hours['now'] = null;
        }
        $night = NightSkiing::summary($nights, $here, $state, $entry, $resort->state);
        if (($hours['now'] ?? null) === 'Closed today' && NightSkiing::closeFor($nights, $entry, $here, $resort->state)) {
            $hours['now'] = 'Evening only today';
        }
        // Regular nights can't start before the hill does.
        if ($night && !preg_match('/^(Off for now|Not started)/', (string) $night['text']) && !empty($nights['season']['from']) && ($opens = $season['planned']['opens'] ?? null) && $opens > $nights['season']['from'] && $opens < ($nights['season']['to'] ?? '9')) {
            $night['season'] = LiftHours::seasonText(['from' => $opens] + $nights['season']);
        }
        // Opened, and closed again for now.
        if (str_starts_with((string) ($on['text'] ?? ''), 'Closed for now') || str_contains((string) ($on['check'] ?? ''), 'reopening')) {
            foreach ([&$hours, &$night] as &$fact) {
                if ($fact) {
                    $fact['text'] = str_replace('Once it opens', 'Once it reopens', (string) $fact['text']);
                }
            }
            unset($fact);
        }
        // Put off with no new day: the planned dates beside it would say otherwise.
        if ($state === 'not-yet' && empty($on['opens'])) {
            foreach ([&$hours, &$night] as &$fact) {
                if ($fact) {
                    $fact['season'] = null;
                }
            }
            unset($fact);
        }
        return ['date' => $here->toDateString(), 'season' => $season, 'on' => $on, 'state' => $state, 'hours' => $hours, 'night' => $night,
            'transport' => GettingThere::summary($resort->slug), 'entry' => $entry, 'status' => $status, 'region' => $resort->state];
    }

    /** Whether its own lift report, from today and not stale, shows lifts turning. */
    public static function running(?array $status): bool
    {
        return $status && empty($status['stale']) && !empty($status['today']) && ($status['liftsOpen'] ?? 0) > 0;
    }

    /**
     * Open today, in a word: 'running' (lifts turning now, by its own report), 'idle' (open for the season, and
     * its report shows none running in its hours), 'open' (open for the season), 'maybe' (a holiday on a day it's
     * usually shut), 'shut' (open for the season, not today), 'unsure' (an old notice that it hadn't opened, or
     * nothing that says it has), 'not-yet', 'closed', or null when we have nothing to go on.
     */
    public static function open(array $facts): ?string
    {
        $on = $facts['on'];
        if (self::running($facts['status']) && self::lifts($facts)) {
            return 'running';
        }
        if (!$on) {
            return null;
        }
        if (!empty($on['check'])) {
            return 'unsure';
        }
        if ($on['state'] !== 'open') {
            return $on['state'];
        }
        $day = Carbon::parse($facts['date']);
        // A closing day alone doesn't say it has opened, until deep in the winter.
        $south = !empty($facts['season']['south']);
        if ($on['basis'] === 'planned' && !self::dates($facts)['opens'] && ($south ? $day->month < 8 : $day->month > 7 || $day->month < 2)) {
            return 'unsure';
        }
        if (LiftHours::mayOpen($facts['entry'], $day, $facts['region'])) {
            return 'maybe';
        }
        // (An evening hill is open on a night it runs.)
        if (LiftHours::runsOn($facts['entry'], $day, $facts['region']) === false && !self::eveningOnly($facts)) {
            return 'shut';
        }
        return self::idle($facts) ? 'idle' : 'open';
    }

    /** Whether lifts turning today are skiing: out of season, or weeks before its planned opening, they're sightseeing rides. */
    protected static function lifts(array $facts): bool
    {
        $on = $facts['on'];
        return !$on || $on['state'] === 'open'
            || ($on['state'] === 'not-yet' && $facts['date'] >= SeasonStatus::liftsCountFrom($facts['season']['planned']['opens'] ?? null, Carbon::parse($facts['date']), !empty($facts['season']['south'])));
    }

    /** Its own report from today, taken while its lifts should be running, shows none that are: wind, weather or a day off. */
    protected static function idle(array $facts): bool
    {
        $s = $facts['status'];
        if (!$s || !empty($s['stale']) || empty($s['today']) || ($s['liftsTotal'] ?? 0) <= 0 || ($s['liftsOpen'] ?? 0) > 0 || $facts['on']['basis'] !== 'feed' || self::eveningOnly($facts)) {
            return false;
        }
        $today = LiftHours::on($facts['entry'], Carbon::parse($facts['date']));
        [$from, $to] = $today ? [$today['open'][0] * 60 + $today['open'][1] + 30, $today['close'][0] * 60 + $today['close'][1]] : [600, 900];
        $at = Carbon::parse($facts['date'] . ' ' . $s['at']);
        $at = $at->hour * 60 + $at->minute;
        return $at >= $from && $at < ($to < $from ? $to + 1440 : $to);
    }

    public static function eveningOnly(array $facts): bool
    {
        return ($facts['hours']['now'] ?? null) === 'Evening only today';
    }

    /**
     * This winter's opening and closing days: ['opens' => Y-m-d or null, 'closes' => ..., 'say' => how each is
     * known: ['opens' => 'published', 'tentative' (its page's own word) or 'hours' (the first or last day of
     * its posted lift hours), 'closes' => ...]].
     */
    public static function dates(array $facts): array
    {
        $planned = SeasonStatus::thisWinter($facts['season']['planned'], Carbon::parse($facts['date']), !empty($facts['season']['south']));
        $say = fn (string $k) => ($planned[$k . 'From'] ?? null) === 'hours' ? 'hours' : (in_array($k, $planned['tentative'] ?? [], true) ? 'tentative' : 'published');
        $off = !empty($planned['off']);
        $waiting = !empty($planned['waiting']) && $planned['waiting'] <= $facts['date'];
        return ['opens' => $off || $waiting ? null : ($planned['opens'] ?? null), 'closes' => $off ? null : $planned['closes'] ?? null,
            'say' => ['opens' => $say('opens'), 'closes' => $say('closes')]];
    }
}
