<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Whether a resort is open for the season on a day: from its lift feed where it has one (74
 * resorts: lifts turning, its first opening logged in LiftStatus::OPENINGS, lifts marked closed
 * for the season), else from the opening and closing days it publishes (data/seasons.json,
 * kept current by the resort-facts run). The feed wins when it's fresh. No feed and no dates:
 * null, and everything behaves as before.
 *
 * File: {"checked": "Y-m-d", "resorts": {slug: {opens: "Y-m-d" or null, closes: "Y-m-d" or null,
 * source, note, checked}}}
 */
class SeasonStatus
{
    /** No lifts for this many days, from March on, after opening: closed for the season. */
    const CLOSED_AFTER_DAYS = 7;
    /** Days of feed history before the feed decides the season (a new feed waits). */
    const MIN_FEED_DAYS = 2;
    const LATE_SEASON_MONTH = 3;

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

    /** A resort's published opening and closing days, or null. */
    public static function planned(?string $slug): ?array
    {
        return self::all()['resorts'][$slug ?? ''] ?? null;
    }

    /**
     * What the lift feed says, for on(): ['today' => local Y-m-d, 'openedOn' => this season's
     * first opening or null, 'lastOpen' => the last day lifts turned or null, 'allSeason' =>
     * every lift marked closed for the season in the latest report]. Null without a live feed.
     */
    public static function feedFacts(int $resortId, ?array $status, string $timeZone, Carbon $now): ?array
    {
        if (!$status || !empty($status['stale']) || ($status['liftsTotal'] ?? 0) <= 0) {
            return null;
        }
        // A feed only just added has no history yet: it can't say "not open yet" until we've
        // watched it for a couple of days (a resort can be open while its lifts are shut for the night).
        if (DB::table(LiftAlerts::TABLE)->where('resort_id', $resortId)->count() < self::MIN_FEED_DAYS) {
            return null;
        }
        $local = $now->copy()->setTimezone($timeZone);
        $opened = DB::table(LiftStatus::OPENINGS)->where('resort_id', $resortId)->where('season', LiftStatus::season($local))->value('opened_on');
        $last = DB::table(LiftAlerts::TABLE)->where('resort_id', $resortId)->where('lifts_open_max', '>', 0)->max('date');
        $lifts = $status['lifts'] ?? [];
        return [
            'today' => $local->toDateString(),
            'openedOn' => $opened ? Carbon::parse($opened)->toDateString() : null,
            'lastOpen' => $last ? Carbon::parse($last)->toDateString() : null,
            'allSeason' => $lifts && !array_filter($lifts, fn ($l) => ($l['s'] ?? null) !== 'season'),
        ];
    }

    /**
     * The season on a day: ['state' => 'open' | 'not-yet' | 'closed', 'opens' => Y-m-d or null,
     * 'basis' => 'feed' | 'planned', 'source' => URL or null, 'text' => what to say when it isn't
     * open], or null when we can't tell. $season: ['planned' => planned(), 'feed' => feedFacts(),
     * 'south' => in the southern hemisphere (basis 'typical' then covers November to May)].
     */
    public static function on(?array $season, Carbon $date): ?array
    {
        $planned = $season['planned'] ?? null;
        $feed = $season['feed'] ?? null;
        $day = $date->format('Y-m-d');
        $opens = $planned['opens'] ?? null;
        $closes = $planned['closes'] ?? null;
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
            $recent = $feed['lastOpen'] && $feed['lastOpen'] >= Carbon::parse($today)->subDay()->toDateString();
            $openedThisSeason = (bool) $feed['openedOn'];
            if ($recent && !$feed['allSeason']) {
                // Running now: open, until a published closing day.
                return $closes && $day > $closes ? $result('closed', 'planned') : $result('open', 'feed');
            }
            if ($openedThisSeason) {
                $quiet = !$feed['lastOpen'] || $feed['lastOpen'] < Carbon::parse($today)->subDays(self::CLOSED_AFTER_DAYS)->toDateString();
                if ($feed['allSeason'] || ($quiet && (int) Carbon::parse($today)->month >= self::LATE_SEASON_MONTH && (int) Carbon::parse($today)->month <= 7)) {
                    return $result('closed', 'feed');
                }
                // Opened, and only closed a few days (midweek, weather): still in season.
                return $result('open', 'feed');
            }
            // Not opened yet this season: until the published opening day, if there is one.
            if ($opens && $day >= $opens) {
                return $result('open', 'planned');
            }
            return $result('not-yet', $opens ? 'planned' : 'feed');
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
        // Australia and New Zealand with no dates yet: their winter is June to early October,
        // so November to May is safely the off-season. (In the north, summer skiing exists.)
        if (!empty($season['south']) && ($date->month >= 11 || $date->month <= 5)) {
            return ['state' => 'closed', 'opens' => null, 'basis' => 'typical', 'source' => null, 'text' => 'Closed for the season: usually opens in June'];
        }
        return null;
    }
}
