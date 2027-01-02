<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

use Carbon\Carbon;

/**
 * Data for the embeddable widget (/embed/{slug}.json, drawn by embed.js),
 * from what's stored on the resort: no NOAA calls. Text comes ready to show
 * in both unit systems so the widget doesn't repeat the formatting rules.
 */
class Embed
{
    /**
     * $resort: name, state, url, tier, wetBulbC, snow48In, smHours,
     * smNextStart (Carbon), timeZone and checkedAt (Carbon); and for My resorts: facts (its row in
     * ResortLists::facts()), lifts (LiftStatus::openBySlug()) and passes (passes() below).
     * Other sites read this file: add keys, never change or remove one.
     */
    public static function data(array $resort, Carbon $now): array
    {
        $checkedAt = $resort['checkedAt'] ?? null;
        $fresh = $checkedAt && $now->timestamp - $checkedAt->timestamp <= SnowBoard::FRESH_HOURS * 3600;
        $wetBulb = $resort['wetBulbC'] ?? null;
        $snow = $resort['snow48In'] ?? null;
        $both = fn (callable $format) => ['f' => $format('f'), 'c' => $format('c')];
        $natural = SnowmakingFacts::natural($resort['slug'] ?? null);
        $hours = $natural ? null : ($resort['smHours'] ?? null);

        return [
            'slug' => $resort['slug'] ?? null,
            // Where it is, for sorting saved resorts by distance.
            'lat' => isset($resort['lat']) ? round((float) $resort['lat'], 3) : null,
            'lon' => isset($resort['lon']) ? round((float) $resort['lon'], 3) : null,
            'snow48In' => $fresh && $snow !== null ? (float) $snow : null,
            'name' => $resort['name'],
            'state' => $resort['state'],
            // Shown beside the name: the code, or a Japanese prefecture's name.
            'stateLabel' => $resort['stateLabel'] ?? $resort['state'],
            'url' => $resort['url'],
            // Outside the US Open-Meteo, whose forecast always has snow amounts, or its backup, whose never does.
            'source' => \AlbrightLabs\CanTheyMakeSnow\Models\Resort::countryOf($resort['state']) === 'US' ? 'NOAA' : ($fresh && $snow === null ? MetNorwayForecast::NAME : 'Open-Meteo'),
            'fresh' => (bool) $fresh,
            'checkedAt' => $checkedAt ? $checkedAt->copy()->utc()->toIso8601String() : null,
            // Never yes where there are no snow guns.
            'answer' => in_array($resort['tier'] ?? null, ['ideal', 'great', 'marginal'], true) && !$natural ? 'yes' : 'no',
            'natural' => $natural,
            'tier' => $natural ? null : ($resort['tier'] ?? null),
            'wetBulb' => $wetBulb === null ? null : $both(fn ($u) => Units::temp((float) $wetBulb, $u)),
            'snow48' => $snow === null ? null : $both(fn ($u) => Units::snow((float) $snow, $u)),
            'snowmakingHours48' => $hours === null ? null : (int) $hours,
            'snowmakingStarts' => $hours ? SnowBoard::startLabel($resort['smNextStart'] ?? null, $resort['timeZone'] ?? null, $now, $resort['tier'] ?? null) : null,
            'daily' => $fresh ? array_map(fn ($day) => [
                'date' => $day['date'],
                'label' => $day['label'],
                'smHours' => $natural ? 0 : $day['smHours'],
                'snow' => ($day['snowIn'] ?? null) === null ? null : $both(fn ($u) => Units::snow((float) $day['snowIn'], $u)),
                'snowIn' => $day['snowIn'],
            ], $resort['daily'] ?? []) : [],
            // "Should I go?": the first day still ahead (rating and first reason) and every day's rating.
            'verdict' => $fresh ? self::verdict($resort['verdict'] ?? null, self::dateThere($resort, $now)) : null,
            // Open today, in the lists' own words, and the lifts' hours (yesterday's facts say nothing about today).
            'today' => ($resort['facts']['date'] ?? null) === self::dateThere($resort, $now)
                ? ['word' => $resort['facts']['word'], 'kind' => $resort['facts']['kind'], 'hours' => $resort['facts']['hours']] : null,
            // Lifts open now, where a live report says: {open, total}.
            'lifts' => $resort['lifts'] ?? null,
            // The season passes good here, by product id, for the browser to pick the visitor's own from.
            'passes' => (object) ($resort['passes'] ?? []),
        ];
    }

    /** Today's date at the resort. */
    protected static function dateThere(array $resort, Carbon $now): string
    {
        return $now->copy()->setTimezone($resort['timeZone'] ?: 'America/New_York')->toDateString();
    }

    /**
     * The season passes good at a resort: [product id => name, days ("5 days", "Unlimited" or null), unstated (its
     * website doesn't say whether it has blackout dates), and the next seven days it's no use there: blackedOut and
     * notValid (a midweek pass's weekend), each a list of dates].
     */
    public static function passes(string $slug, string $today, ?Carbon $now = null): array
    {
        $end = Carbon::parse($today)->addDays(6)->toDateString();
        $out = [];
        foreach (Passes::forResort($slug, $now) as $entry) {
            foreach ($entry['products'] as ['product' => $product, 'access' => $access]) {
                $blacked = [];
                foreach ($access['blackouts'] as [$from, $to]) {
                    for ($d = Carbon::parse(max($from, $today)); $d->toDateString() <= min($to, $end); $d->addDay()) {
                        $blacked[] = $d->toDateString();
                    }
                }
                $out[$product['id']] = ['name' => $product['name'], 'days' => $access['daysLabel'], 'unstated' => $access['unstated'], 'blackedOut' => $blacked,
                    'notValid' => array_values(array_diff(Passes::offDates($access, $today, $end), $blacked))];
            }
        }
        return $out;
    }

    /**
     * A resort's stored verdict (DayVerdict::stored) as of $today in its time zone: days already
     * past dropped, and each day named from today ("Today", "Tomorrow", "Saturday"), so a rating
     * stored last night doesn't say "Tomorrow" this morning. Null when no day is left.
     */
    public static function verdict(?array $stored, string $today): ?array
    {
        if (!$stored || empty($stored['date'])) {
            return null;
        }
        // Verdicts stored before the seven days were kept: the headline only.
        $days = $stored['days'] ?? [['date' => $stored['date'], 'rating' => $stored['rating'], 'score' => DayVerdict::SCORES[$stored['rating']] ?? 0, 'early' => false, 'reason' => $stored['reason'] ?? null]];
        $days = array_values(array_filter($days, fn ($d) => $d['date'] >= $today));
        if (!$days) {
            return null;
        }
        $days = array_map(fn ($d) => $d + [
            'name' => DayVerdict::dayName($d['date'], $today),
            'short' => Carbon::parse($d['date'])->format('D'),
            'ratingLabel' => DayVerdict::RATINGS[$d['rating']] ?? $d['rating'],
            'check' => DayVerdict::unsure($d),
        ], $days);
        $first = $days[0];
        return [
            'date' => $first['date'],
            'name' => $first['name'],
            'rating' => $first['rating'],
            'ratingLabel' => $first['ratingLabel'],
            'reason' => $first['reason'],
            'days' => $days,
        ];
    }
}
