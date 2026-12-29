<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Whether a resort is open for the season on a day: from its lift feed where it has one (128
 * resorts: lifts turning, its first opening logged in LiftStatus::OPENINGS, lifts marked closed
 * for the season), else from the opening and closing days it publishes (data/seasons.json,
 * kept current by the resort-facts run). The feed wins when it's fresh. No feed and no dates:
 * null, and everything behaves as before.
 *
 * File: {"checked": "Y-m-d", "resorts": {slug: {opens: "Y-m-d" or null, closes: "Y-m-d" or null,
 * source, note, checked, waiting: "Y-m-d"}}}. "waiting" is the day its site said it wasn't open
 * yet and gave no opening day (postponed for lack of snow); it counts for WAITING_DAYS.
 */
class SeasonStatus
{
    /** No lifts for this many days, late in the season (Hemisphere::lateMonth), after opening: closed for the season. */
    const CLOSED_AFTER_DAYS = 7;
    /** How long lifts can run on past the published closing day before they're summer rides. */
    const RUN_ON_DAYS = 28;
    /** How long before its planned opening a hill can really have opened early. */
    const EARLY_DAYS = 21;
    /** Days of feed history before the feed decides the season (a new feed waits). */
    const MIN_FEED_DAYS = 2;
    /** Days of history without a lift turning before a feed alone can say "not open yet". */
    const SURE_FEED_DAYS = 7;
    /** "Not open yet, no date given" is believed for this long, then the hill is marked "check first"; the resort-facts run puts these first. */
    const WAITING_DAYS = 10;

    protected static ?array $data = null;

    public static function all(): array
    {
        if (self::$data === null) {
            $json = json_decode((string) @file_get_contents(dirname(__DIR__) . '/data/seasons.json'), true);
            self::$data = is_array($json) ? $json + ['resorts' => [], 'checked' => null] : ['resorts' => [], 'checked' => null];
        }
        return self::$data;
    }

    /** Tests: use this data instead of the file (null goes back to the file). */
    public static function use(?array $data): void
    {
        self::$data = $data === null ? null : $data + ['resorts' => [], 'checked' => null];
    }

    /** A resort's published opening and closing days, or null; with no closing day here, the end of its lift hours' season. */
    public static function planned(?string $slug): ?array
    {
        $entry = self::recorded($slug);
        $hours = empty($entry['closes']) ? LiftHours::forSlug($slug) : null;
        // Its hours can say when they start, too, unless it's waiting to open.
        if (empty($entry['opens']) && empty($entry['waiting']) && ($from = LiftHours::forSlug($slug)['season']['from'] ?? null)) {
            $entry = ['opens' => $from] + ($entry ?? ['closes' => null, 'source' => LiftHours::forSlug($slug)['source'] ?? null]);
        }
        // (Last winter's end, still on file next autumn, isn't this one's.)
        return !empty($hours['season']['to']) && $hours['season']['to'] > ($entry['opens'] ?? '') ? ['closes' => $hours['season']['to']] + ($entry ?? ['opens' => null, 'source' => $hours['source'] ?? null]) : $entry;
    }

    /** What data/seasons.json itself has, for the resort-facts run. */
    public static function recorded(?string $slug): ?array
    {
        return self::all()['resorts'][$slug ?? ''] ?? null;
    }

    /**
     * What the lift feed says, for on(): ['today' => local Y-m-d, 'openedOn' => this season's
     * first opening or null, 'silent' => its own time has stopped, 'lastOpen' => the last day lifts turned or null, 'allSeason' =>
     * every lift marked closed for the season in the latest report, 'days' => days of history].
     * Null without a feed read lately (not "stale": nothing is read overnight).
     */
    public static function feedFacts(int $resortId, ?array $status, string $timeZone, Carbon $now): ?array
    {
        if (!$status || ($status['liftsTotal'] ?? 0) <= 0) {
            return null;
        }
        // A report from days ago says nothing, except late in the season: many resorts stop updating
        // theirs on closing day, and it keeps that day's time (and even its open lifts) until autumn.
        $silent = !empty($status['old']) ? $status['silentSince'] ?? null : null;
        $late = Hemisphere::lateMonth(LiftStatus::south($now->copy()->setTimezone($timeZone)));
        $month = (int) $now->copy()->setTimezone($timeZone)->month;
        if (!empty($status['old']) && (!$silent || $month < $late || $month > $late + 4)) {
            return null;
        }
        // (In its first month a feed can also just have broken: only one that ended with every lift shut.)
        if ($silent && $month === $late && ($status['liftsOpen'] ?? 0) > 0) {
            return null;
        }
        // A feed only just added has no history yet: it can't say "not open yet" until we've
        // watched it for a couple of days (a resort can be open while its lifts are shut for the night).
        $days = DB::table(LiftAlerts::TABLE)->where('resort_id', $resortId)->count();
        if ($days < self::MIN_FEED_DAYS) {
            return null;
        }
        $local = $now->copy()->setTimezone($timeZone);
        $opened = DB::table(LiftStatus::OPENINGS)->where('resort_id', $resortId)->where('season', LiftStatus::season($local))->value('opened_on');
        $last = DB::table(LiftAlerts::TABLE)->where('resort_id', $resortId)->where('lifts_open_max', '>', 0)->max('date');
        $lifts = $status['lifts'] ?? [];
        if ($silent) {
            // (Its last report counts as the last day they turned; one that never opened this winter stays unknown.)
            $last = $last ? min(Carbon::parse($last)->toDateString(), $silent) : null;
            if (!$last || $last < Hemisphere::seasonStart($local, LiftStatus::south($local))->toDateString()) {
                return null;
            }
        }
        return [
            'silent' => (bool) $silent,
            'today' => $local->toDateString(),
            'days' => $days,
            'openedOn' => $opened ? Carbon::parse($opened)->toDateString() : null,
            'lastOpen' => $last ? Carbon::parse($last)->toDateString() : null,
            'allSeason' => $lifts && !array_filter($lifts, fn ($l) => ($l['s'] ?? null) !== 'season'),
        ];
    }

    /** A resort's dates as they apply on a day: once a new winter has begun (Hemisphere::seasonStart), last winter's say nothing. */
    public static function thisWinter(?array $planned, Carbon $date, bool $south = false): ?array
    {
        $start = Hemisphere::seasonStart($date, $south)->toDateString();
        foreach ($date->format('Y-m-d') >= $start ? ['opens', 'closes', 'waiting'] : [] as $key) {
            if (!empty($planned[$key]) && $planned[$key] < $start) {
                $planned[$key] = null;
            }
        }
        return $planned;
    }

    /** The first day (Y-m-d) lifts turning mean this winter's opening: before it, or weeks before the planned opening, they're sightseeing rides. */
    public static function liftsCountFrom(?string $opens, Carbon $today, bool $south = false): string
    {
        $start = Hemisphere::seasonStart($today, $south)->toDateString();
        return $opens && $opens > $today->toDateString() && $opens >= $start ? max($start, Carbon::parse($opens)->subDays(self::EARLY_DAYS)->toDateString()) : $start;
    }

    /**
     * The season on a day: ['state' => 'open' | 'not-yet' | 'closed', 'opens' => Y-m-d or null,
     * 'basis' => 'feed' | 'planned', 'source' => URL or null, 'text' => what to say when it isn't
     * open], or null when we can't tell. 'check' says why an 'open' isn't sure (an old notice that it hadn't opened). $season: ['planned' => planned(), 'feed' => feedFacts(),
     * 'south' => in the southern hemisphere (basis 'typical' then covers November to May), 'now' =>
     * today there, Y-m-d (the day itself when left out)].
     */
    public static function on(?array $season, Carbon $date): ?array
    {
        $south = !empty($season['south']);
        $planned = self::thisWinter($season['planned'] ?? null, $date, $south);
        $feed = $season['feed'] ?? null;
        $day = $date->format('Y-m-d');
        $opens = $planned['opens'] ?? null;
        $closes = $planned['closes'] ?? null;
        // A feed that has gone quiet doesn't outweigh a published closing day still to come.
        if (!empty($feed['silent']) && $closes && $closes >= $feed['today']) {
            $feed = null;
        }
        $lastWinter = !$opens && !$closes && (!empty($season['planned']['opens']) || !empty($season['planned']['closes']));
        $source = $planned['source'] ?? null;
        $result = function (string $state, string $basis) use ($opens, $source, $day) {
            $text = null;
            if ($state === 'not-yet') {
                $text = $opens && $opens > $day ? 'Not open yet: opens ' . Carbon::parse($opens)->format('M j') . ' (planned)' : 'Not open yet for the season';
            } elseif ($state === 'closed') {
                $text = 'Closed for the season';
            }
            return ['state' => $state, 'opens' => $opens, 'basis' => $basis, 'source' => $basis === 'planned' ? $source : null, 'text' => $text];
        };

        if ($feed) {
            $today = $feed['today'];
            // Its first opening is logged only where we were watching the feed before the season; lifts that
            // have turned since the season began say it too.
            $start = self::liftsCountFrom($opens, Carbon::parse($today), $south);
            $yesterday = Carbon::parse($today)->subDay()->toDateString();
            // Between winters (from July in the north) the start is the next one's: a hill still
            // skiing before its closing day is open, and past it closed.
            if ($closes && $closes < $start && $today < $start && !($opens && $opens > $today)) {
                if ($day > $closes) {
                    return $result('closed', 'planned');
                }
                if ($feed['lastOpen'] >= $yesterday && !$feed['allSeason']) {
                    return $result('open', 'feed');
                }
            }
            $recent = $feed['lastOpen'] && $feed['lastOpen'] >= max($start, $yesterday);
            $openedThisSeason = ($feed['openedOn'] && $feed['openedOn'] >= $start) || ($feed['lastOpen'] && $feed['lastOpen'] >= $start);
            if ($closes && $day > $closes
                && (!($feed['lastOpen'] > $closes) || $day > Carbon::parse($closes)->addDays(self::RUN_ON_DAYS)->toDateString())) {
                return $result('closed', 'planned'); // past its published closing day, and not running on
            }
            if ($recent && !$feed['allSeason']) {
                return $result('open', 'feed');
            }
            if ($openedThisSeason) {
                $quiet = !$feed['lastOpen'] || $feed['lastOpen'] < Carbon::parse($today)->subDays(self::CLOSED_AFTER_DAYS)->toDateString();
                $month = (int) Carbon::parse($today)->month;
                $late = Hemisphere::lateMonth($south);
                if ($feed['allSeason'] || ($quiet && $month >= $late && $month <= $late + 4)) {
                    return $result('closed', 'feed');
                }
                // Opened, and only closed a few days (midweek, weather): still in season.
                return $result('open', 'feed');
            }
            // Not opened yet this season: until the published opening day, if there is one (this season's).
            if ($opens && $day >= $opens && $opens >= Hemisphere::seasonStart(Carbon::parse($today), $south)->toDateString()) {
                return $result('open', 'planned');
            }
            // A new feed's first days can all be days it's shut.
            return !$opens && ($feed['days'] ?? self::SURE_FEED_DAYS) < self::SURE_FEED_DAYS ? null : $result('not-yet', $opens ? 'planned' : 'feed');
        }

        // Postponed with no new date, as of a recent notice (recent today, whichever day ahead is asked about).
        $waiting = $planned['waiting'] ?? null;
        if ($waiting && !($opens && $opens > $waiting) && $day >= $waiting && ($season['now'] ?? $day) <= Carbon::parse($waiting)->addDays(self::WAITING_DAYS)->toDateString()) {
            return ['state' => 'not-yet', 'opens' => null, 'basis' => 'planned', 'source' => $source, 'text' => 'Not open yet: no opening day given as of ' . Carbon::parse($waiting)->format('M j')];
        }
        // An older notice: it may have opened since, or not. Rated, but marked "check first" (DayVerdict::unsure).
        if ($waiting && !($opens && $opens > $waiting) && $day >= $waiting && !($closes && $day > $closes)) {
            // (Past the end of the winter, one that never gave a day is shut like the rest.)
            if ($south ? $date->month < 6 || $date->month > 10 : $date->month > 4 && $date->month < 10) {
                return ['state' => 'closed', 'opens' => null, 'basis' => 'typical', 'source' => null, 'text' => 'Closed for the season'];
            }
            $asOf = Carbon::parse($waiting)->format('M j');
            return ['check' => "May not be open: no opening day given as of {$asOf}", 'text' => "We can't confirm it's open: no opening day given as of {$asOf}. Check with the resort first."] + $result('open', 'planned');
        }
        if ($opens || $closes) {
            if ($opens && $day < $opens) {
                return $result('not-yet', 'planned');
            }
            if ($closes && $day > $closes) {
                return $result('closed', 'planned');
            }
            return $result('open', 'planned');
        }
        // Last winter's dates and none for this one yet: few hills open before mid-November.
        if ($lastWinter && !$south && ($date->month === 10 || ($date->month === 11 && $date->day < 15))) {
            return ['state' => 'not-yet', 'opens' => null, 'basis' => 'typical', 'source' => null, 'text' => 'Not open yet for the season'];
        }
        // Australia and New Zealand with no dates yet: their winter is June to early October,
        // so November to May is safely the off-season. (In the north, summer skiing exists.)
        if (!empty($season['south']) && ($date->month >= 11 || $date->month <= 5)) {
            return ['state' => 'closed', 'opens' => null, 'basis' => 'typical', 'source' => null, 'text' => 'Closed for the season: usually opens in June or July'];
        }
        return null;
    }
}
