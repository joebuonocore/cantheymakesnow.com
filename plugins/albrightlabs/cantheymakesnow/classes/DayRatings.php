<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use AlbrightLabs\CanTheyMakeSnow\Models\Resort;

/**
 * Every resort's "Should I go?" rating for the days ahead, and where it is, from what's stored
 * (Resort::conditionsFrom): no forecast is fetched. Lists, boards, Compare and "nearby" all read
 * this, so they can't disagree. Kept five minutes.
 */
class DayRatings
{
    const KEY = 'day-ratings-1'; // (A new number whenever the rows change shape.)

    /** By slug: name, state, lat, lon, zone, and days: [date => [rating, score, early, check, new snow in inches or null]]. Only resorts checked in the last few hours. */
    public static function all(): array
    {
        if (app()->runningUnitTests()) {
            return self::work();
        }
        return Cache::flexible(self::KEY, [300, 3600], fn () => self::work(), ['seconds' => 60]); // (The lock runs out, should a worker be stopped half-way.)
    }

    protected static function work(): array
    {
        $out = [];
        $rows = Resort::isEnabled()->toBase()->where('last_checked_at', '>=', Carbon::now()->subHours(SnowBoard::FRESH_HOURS))->whereNotNull('last_verdict')
            ->get(['slug', 'name', 'state', 'lat', 'lon', 'time_zone', 'last_verdict']);
        foreach ($rows as $r) {
            $days = [];
            foreach (json_decode((string) $r->last_verdict, true)['days'] ?? [] as $d) {
                $days[$d['date']] = [$d['rating'], (int) ($d['score'] ?? DayVerdict::SCORES[$d['rating']] ?? 0), !empty($d['early']), DayVerdict::unsure($d), $d['new'] ?? null];
            }
            if ($days) {
                $out[$r->slug] = ['name' => $r->name, 'state' => $r->state, 'lat' => (float) $r->lat, 'lon' => (float) $r->lon, 'zone' => $r->time_zone ?: 'America/New_York', 'days' => $days];
            }
        }
        return $out;
    }

    /**
     * A resort's days from its own today on, as the rating pill takes them: date, short ("Sat"), name ("Today",
     * "Saturday"), rating, label ("Good"), score, early, check, new. Empty when it has none.
     */
    public static function days(string $slug, ?Carbon $now = null, ?array $all = null): array
    {
        $row = ($all ?? self::all())[$slug] ?? null;
        if (!$row) {
            return [];
        }
        $today = ($now ?? Carbon::now('UTC'))->copy()->setTimezone($row['zone'])->toDateString();
        $out = [];
        foreach ($row['days'] as $date => [$rating, $score, $early, $check, $new]) {
            if ($date >= $today) {
                $out[] = ['date' => $date, 'short' => Carbon::parse($date)->format('D'), 'name' => DayVerdict::dayName($date, $today), 'rating' => $rating,
                    'label' => DayVerdict::RATINGS[$rating] ?? $rating, 'score' => $score, 'early' => $early, 'check' => $check, 'new' => $new];
            }
        }
        return $out;
    }

    /** The first day still ahead (today until its lifts are done), or null. */
    public static function next(string $slug, ?Carbon $now = null, ?array $all = null): ?array
    {
        return self::days($slug, $now, $all)[0] ?? null;
    }
}
