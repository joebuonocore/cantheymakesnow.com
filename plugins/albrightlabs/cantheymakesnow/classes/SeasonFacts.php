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
        // (No word that it has opened: its hours read "Once it opens", not "today".)
        $state = !empty($on['check']) ? 'not-yet' : ($on['state'] ?? 'open');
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
     * Open today, in a word: 'running' (lifts turning now, by its own report), 'open' (open for the season),
     * 'maybe' (a holiday on a day it's usually shut), 'shut' (open for the season, not today), 'unsure' (an old
     * notice that it hadn't opened), 'not-yet', 'closed', or null when we have nothing to go on.
     */
    public static function open(array $facts): ?string
    {
        if (self::running($facts['status'])) {
            return 'running';
        }
        $on = $facts['on'];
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
        if (LiftHours::mayOpen($facts['entry'], $day, $facts['region'])) {
            return 'maybe';
        }
        // (An evening hill is open on a night it runs.)
        return LiftHours::runsOn($facts['entry'], $day, $facts['region']) === false && ($facts['hours']['now'] ?? null) !== 'Evening only today' ? 'shut' : 'open';
    }

    /** This winter's published opening and closing days: ['opens' => Y-m-d or null, 'closes' => ...]. */
    public static function dates(array $facts): array
    {
        $planned = SeasonStatus::thisWinter($facts['season']['planned'], Carbon::parse($facts['date']), !empty($facts['season']['south']));
        return ['opens' => !empty($planned['waiting']) ? null : ($planned['opens'] ?? null), 'closes' => $planned['closes'] ?? null];
    }
}
