<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use AlbrightLabs\CanTheyMakeSnow\Console\LogVerdicts;
use AlbrightLabs\CanTheyMakeSnow\Models\Resort;

/**
 * "Were you at Camelback today?" Great, Good, OK or Poor, in one tap: a check on the day's rating that no
 * forecast can give. Asked from 2 PM at the resort on a day we rated and it was open, and all the next day.
 * Kept: how many gave each answer for a resort and a day. Not one by one, nor when or in what order (beside our
 * server's logs that could say who): the browser remembers it has answered (ctms.went), and Throttle stops floods. Answers never change a rating.
 */
class DayVotes
{
    const TABLE = 'albrightlabs_cantheymakesnow_day_votes';
    const ANSWERS = ['great' => 'Great', 'good' => 'Good', 'ok' => 'OK', 'poor' => 'Poor'];
    /** Asked from this hour there; at hills that only open in the evening, later. */
    const FROM_HOUR = 14;
    const EVENING_FROM_HOUR = 19;
    /** Shown from this many answers on, for this many days. */
    const MIN_SHOWN = 5;
    const SHOW_DAYS = 3;

    /**
     * The days a resort's visitors can be asked about, oldest first: date, and unix times from (asking starts),
     * turn (midnight, when "today" becomes "yesterday") and to (the midnight after). The same for everyone and
     * true however old the page is: the browser picks by its clock.
     */
    public static function days(int $resortId, ?string $timeZone, ?Carbon $now = null): array
    {
        $tz = $timeZone ?: 'America/New_York';
        $today = ($now ?: Carbon::now('UTC'))->copy()->setTimezone($tz)->startOfDay();
        $rows = DB::table(LogVerdicts::TABLE)->where('resort_id', $resortId)->whereIn('date', [$today->copy()->subDay()->toDateString(), $today->toDateString()])->orderBy('date')->get();
        $out = [];
        foreach ($rows as $row) {
            if (self::wasOpen($row)) {
                $day = Carbon::parse(substr($row->date, 0, 10), $tz);
                $evening = in_array('evening', explode(',', (string) $row->kinds), true);
                $out[] = ['date' => $day->toDateString(), 'from' => $day->copy()->setTime($evening ? self::EVENING_FROM_HOUR : self::FROM_HOUR, 0)->timestamp,
                    'turn' => $day->copy()->addDay()->timestamp, 'to' => $day->copy()->addDays(2)->timestamp];
            }
        }
        return $out;
    }

    /**
     * Whether a logged day was rated and, as far as we know, open: not Closed, not one its lift report shows
     * with nothing running (an evening hill's comes before it opens), and where we'd only said "check first",
     * one whose report shows lifts running.
     */
    public static function wasOpen(object $row): bool
    {
        if (!isset(DayVerdict::SCORES[$row->rating]) || $row->rating === 'closed') {
            return false;
        }
        if ((int) $row->lifts_open_11 > 0 || (int) $row->lifts_open_14 > 0) {
            return true;
        }
        $kinds = explode(',', (string) $row->kinds);
        $reported = $row->lifts_open_11 !== null || $row->lifts_open_14 !== null;
        return !($reported && !in_array('evening', $kinds, true)) && !array_intersect(DayVerdict::CHECKS, $kinds);
    }

    /** Why an answer can't be right ('resort', 'answer' or 'day'), or null. */
    public static function refused(mixed $slug, mixed $date, mixed $answer, ?Carbon $now = null): ?string
    {
        if (!is_string($answer) || !isset(self::ANSWERS[$answer])) {
            return 'answer';
        }
        if (!$resort = self::resort($slug)) {
            return 'resort';
        }
        $now = $now ?: Carbon::now('UTC');
        $day = is_string($date) ? collect(self::days($resort->id, $resort->time_zone, $now))->firstWhere('date', $date) : null;
        return $day && $now->timestamp >= $day['from'] && $now->timestamp < $day['to'] ? null : 'day';
    }

    /** Keep an answer that refused() has passed. Returns what skiers have said about that day by now (text()). */
    public static function keep(string $slug, string $date, string $answer, ?Carbon $now = null): ?string
    {
        $id = self::resort($slug)->id;
        DB::table(self::TABLE)->upsert([['resort_id' => $id, 'date' => $date, 'answer' => $answer, 'n' => 1]], ['resort_id', 'date', 'answer'], ['n' => DB::raw('n + 1')]);
        return self::text($date, DB::table(self::TABLE)->where('resort_id', $id)->where('date', $date)->pluck('n', 'answer')->map(fn ($n) => (int) $n)->all());
    }

    protected static function resort(mixed $slug): ?Resort
    {
        return is_string($slug) && preg_match('/^[a-z0-9-]{1,80}$/', $slug) ? Resort::isEnabled()->where('slug', $slug)->first(['id', 'time_zone']) : null;
    }

    /** What skiers said about a resort's latest day with enough answers: [date, text], or null. */
    public static function said(int $resortId, ?string $timeZone, ?Carbon $now = null): ?array
    {
        $from = ($now ?: Carbon::now('UTC'))->copy()->setTimezone($timeZone ?: 'America/New_York')->subDays(self::SHOW_DAYS - 1)->toDateString();
        $days = [];
        foreach (DB::table(self::TABLE)->where('resort_id', $resortId)->where('date', '>=', $from)->get(['date', 'answer', 'n']) as $r) {
            $days[substr($r->date, 0, 10)][$r->answer] = (int) $r->n;
        }
        krsort($days);
        foreach ($days as $date => $counts) {
            if ($text = self::text($date, $counts)) {
                return ['date' => $date, 'text' => $text];
            }
        }
        return null;
    }

    /** "12 answers for Friday, January 1: mostly Good (2 Great, 8 Good, 2 OK)." Null on fewer than MIN_SHOWN. */
    public static function text(string $date, array $counts): ?string
    {
        $counts = array_filter(array_replace(array_fill_keys(array_keys(self::ANSWERS), 0), array_intersect_key($counts, self::ANSWERS)));
        $n = array_sum($counts);
        if ($n < self::MIN_SHOWN) {
            return null;
        }
        $top = array_search(max($counts), $counts, true);
        $word = match (true) { $counts[$top] === $n => self::ANSWERS[$top], $counts[$top] * 2 > $n => 'mostly ' . self::ANSWERS[$top], default => 'mixed' };
        $split = count($counts) > 1 ? ' (' . implode(', ', array_map(fn ($a, $c) => "{$c} " . self::ANSWERS[$a], array_keys($counts), $counts)) . ')' : '';
        return "{$n} answers for " . Carbon::parse($date)->format('l, F j') . ": {$word}{$split}."; // (Taps, not people: one connection can give a few.)
    }

    /** The counts since a date beside the rating that stood that morning (TrackRecord::skiers). */
    public static function withRatings(string $since): \Illuminate\Support\LazyCollection
    {
        return DB::table(self::TABLE . ' as v')->join(LogVerdicts::TABLE . ' as c', fn ($j) => $j->on('c.resort_id', '=', 'v.resort_id')->on('c.date', '=', 'v.date'))
            ->where('v.date', '>=', $since)->orderBy('v.date')->orderBy('v.resort_id')->select(['v.resort_id', 'v.date', 'v.answer', 'v.n', 'c.rating'])->cursor();
    }
}
