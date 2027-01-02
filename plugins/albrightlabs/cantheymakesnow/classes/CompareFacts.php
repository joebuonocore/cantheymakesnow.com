<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use AlbrightLabs\CanTheyMakeSnow\Models\Resort;

/**
 * What /compare says besides the weather: each resort's mountain, whether it's open, and how to get there, a column
 * each, from the same sources as its own page and the lists (ResortLists, SeasonFacts, ResortHub, SkiCulture), and the
 * sentence that names the best day of the week. What we don't know is null, and reads "Not known".
 */
class CompareFacts
{
    /** Getting there, in a few words, by GettingThere's train ('' for a bus or shuttle only). */
    const WAYS = ['resort' => 'Train to the resort', 'near' => 'Train, then a bus or shuttle', 'taxi' => 'Train, then a taxi', '' => 'Bus or shuttle'];

    /** How long a resort's column is kept, in seconds: it comes from a dozen places, and a popular resort is in many comparisons. */
    const KEEP_SECONDS = 300;
    const CACHE = 'compare-facts-1:'; // (A new number whenever the columns change shape.)

    /** Each resort's facts (see describe()), by slug, in this order. Unknown slugs are left out. */
    public static function forSlugs(array $slugs, ?Carbon $now = null): array
    {
        $out = [];
        $listed = null;
        foreach ($slugs as $slug) {
            $make = function () use ($slug, $now, &$listed) {
                $listed ??= ResortLists::facts(); // (read once, and only when a column isn't kept)
                return self::work($slug, $listed[$slug] ?? [], $now ?: Carbon::now('UTC'));
            };
            $out[$slug] = app()->runningUnitTests() ? $make() : Cache::remember(self::CACHE . $slug, self::KEEP_SECONDS, $make);
        }
        return self::sameRatings(array_filter($out));
    }

    /** One resort's column from scratch. $row: its ResortLists::facts() row. */
    protected static function work(string $slug, array $row, Carbon $now): ?array
    {
        $r = Resort::isEnabled()->where('slug', $slug)->first(['id', 'slug', 'name', 'state', 'time_zone', 'lat', 'lon', 'base_elev_ft', 'summit_elev_ft', 'ids', 'profile']);
        if (!$r) {
            return null;
        }
        $zone = $r->time_zone ?: 'America/New_York';
        // Its report and its usual hours are only worth reading for what the list's row doesn't already say.
        $usual = empty($row['hours']);
        $status = $usual || ($row['kind'] ?? null) === 'running' ? LiftStatus::forResort($r->id, $zone, $now) : null;
        return self::describe([
            'baseFt' => $r->base_elev_ft, 'summitFt' => $r->summit_elev_ft, 'date' => $now->copy()->setTimezone($zone)->toDateString(),
            'listed' => $row, 'status' => $status, 'hours' => $usual ? SeasonFacts::today($r, $status, $now)['hours'] : null,
            'profile' => ResortHub::profileFor((array) $r->ids, (array) $r->profile, LiftCensus::forResort($r->id, $slug), ResortHub::overrides($slug), Europe::has($r->state)),
            'snowmaking' => SnowmakingFacts::forSlug($slug),
        ]) + [
            // For the rows the browser fills in: where it is, and the passes that cover it.
            'lat' => (float) $r->lat, 'lon' => (float) $r->lon, 'passes' => self::passes($slug, $now),
        ];
    }

    /**
     * The passes that cover a resort, for "Your pass" (compare.js), by product: name, days ("5 days"), ranges still to come (blacked out, or with
     * a third value the days of the week it isn't valid, as SnowReport::passAccess() has them) and unstated (its site doesn't say whether there are any).
     */
    protected static function passes(string $slug, Carbon $now): array
    {
        $today = Passes::today($now);
        $last = Carbon::parse($today)->addDays(DayVerdict::DAYS + 1)->toDateString();
        $out = [];
        foreach (Passes::forResort($slug, $now) as $entry) {
            foreach ($entry['products'] as ['product' => $product, 'access' => $a]) {
                $out[$product['id']] = ['name' => $product['name'], 'days' => $a['daysLabel'], 'unstated' => $a['unstated'], 'ranges' => [
                    ...array_values(array_filter($a['blackouts'], fn ($r) => $r[1] >= $today && $r[0] <= $last)),
                    ...array_map(fn ($d) => [$d, $d, 1], Passes::offDates($a, $today, $last))]];
            }
        }
        return $out;
    }

    /**
     * One resort's column. $in: baseFt, summitFt, date (today there), listed (its ResortLists::facts() row), status
     * (LiftStatus::forResort()), hours (LiftHours::summary()), profile (ResortHub::profileFor()), snowmaking (SnowmakingFacts::forSlug()).
     * Returns: date; word and kind (partials/open-word.htm); open: "61 of 155 trails" and at: "9:40 AM", from a live
     * report; hours and hoursNote; vertical and summit (feet); trails ('total', or 'miles' of runs in the Alps) and split
     * (rows by difficulty); lifts ('total', 'types'); night; snowmaking; way and wayText; lot; uphill.
     */
    public static function describe(array $in): array
    {
        $r = ($in['listed'] ?? []) + ['word' => null, 'kind' => null, 'hours' => null, 'night' => null, 'noNight' => false, 'train' => null, 'way' => null, 'lot' => null, 'skin' => null];
        $s = $in['status'] ?? null;
        $live = $r['kind'] === 'running' && SeasonFacts::running($s);
        [$hours, $note] = self::hours($r, $in['hours'] ?? null);
        $base = (int) ($in['baseFt'] ?? 0);
        $summit = (int) ($in['summitFt'] ?? 0);
        $trails = $in['profile']['trails'] ?? null;
        $lifts = $in['profile']['lifts'] ?? null;
        return [
            'date' => $in['date'] ?? null, 'word' => $r['word'], 'kind' => $r['kind'],
            'open' => $live && !empty($s['trailsTotal']) ? "{$s['trailsOpen']} of {$s['trailsTotal']} trails" : null,
            'at' => $live ? $s['at'] : null,
            'hours' => $hours, 'hoursNote' => $note,
            'vertical' => $base > 0 && $summit > $base ? $summit - $base : null, 'summit' => $summit ?: null,
            'trails' => $trails ? ['total' => $trails['byLength'] ? null : $trails['total'], 'miles' => $trails['miles']] : null,
            'split' => $trails['byRating'] ?? [], 'byLength' => $trails['byLength'] ?? false,
            'lifts' => $lifts ? ['total' => $lifts['total'], 'types' => self::liftTypes($lifts['byType'] ?? [])] : null,
            'night' => $r['night'] ?: ($r['noNight'] ? 'None' : null),
            'snowmaking' => $in['snowmaking'] ?? null,
            'way' => $r['way'] ? self::WAYS[$r['train'] ?? ''] ?? self::WAYS[''] : null, 'wayText' => $r['way'],
            'lot' => $r['lot'] ? SkiCulture::overnight($r['lot'])['answer'] : null,
            'uphill' => $r['skin'] ? SkiCulture::uphill($r['skin'])['answer'] : null,
        ];
    }

    /** Today's hours and a note: ["8 AM to 4 PM", null], ["Closed today", "Usually 9 AM to 4 PM"], [null, "Once it opens: 9 AM to 4 PM daily"]. */
    protected static function hours(array $listed, ?array $hours): array
    {
        $now = $hours['now'] ?? null;
        $now = $now && !str_starts_with($now, 'Open') ? $now : null; // ("Open today", without its times)
        $usual = $hours['text'] ?? null;
        if ($listed['hours'] || $now) {
            return [$listed['hours'] ?: preg_replace('/(?<=[AP]M) today$/', '', (string) $now), $listed['kind'] === 'shut' && $usual ? "Usually {$usual}" : null];
        }
        return match ($listed['kind']) {
            'shut' => ['Closed today', $usual ? "Usually {$usual}" : null],
            'not-yet', 'closed' => ['None today', $usual],
            default => [null, $usual],
        };
    }

    /** "2 gondolas, 9 chairlifts, 5 surface lifts" (a number never at the end of a line): chairs of every size together. */
    protected static function liftTypes(array $types): ?string
    {
        $words = [];
        foreach ($types as $t) {
            $kind = match (true) {
                $t['key'] === 'chair' => 'chairlift',
                in_array($t['key'], ['tram', 'gondola', 'funicular', 'other'], true) => $t['n'] === 1 ? $t['label'] : preg_replace('/s$/', '', $t['label']),
                default => 'surface lift',
            };
            $words[$kind] = ($words[$kind] ?? 0) + $t['n'];
        }
        return implode(', ', array_map(fn ($k, $n) => "{$n}\u{00A0}{$k}" . ($n === 1 ? '' : 's'), array_keys($words), $words)) ?: null;
    }

    /** The same rows of difficulty in every column that rates its trails the same way, so they read across: none mapped is 0. */
    protected static function sameRatings(array $facts): array
    {
        foreach ([false => ResortHub::RATINGS, true => ResortHub::ALPINE_RATINGS] as $alpine => $ratings) {
            $mine = array_filter($facts, fn ($f) => $f['split'] && $f['byLength'] === (bool) $alpine);
            $keys = array_merge([], ...array_map(fn ($f) => array_column($f['split'], 'key'), array_values($mine)));
            foreach (array_keys($mine) as $slug) {
                $has = array_column($facts[$slug]['split'], null, 'key');
                $rows = [];
                foreach ($ratings + ['unrated' => ['No difficulty on the map', '–']] as $key => [$label, $symbol]) {
                    if (in_array($key, $keys, true)) {
                        $rows[] = $has[$key] ?? ['key' => $key, 'label' => $label, 'symbol' => $symbol, 'n' => 0, 'share' => 0, 'miles' => 0];
                    }
                }
                $facts[$slug]['split'] = $rows;
            }
        }
        return $facts;
    }

    /**
     * The week's best day in a sentence, from SnowBoard::compareDays() and the rows it was made of: ['lead' => "Best day:
     * Saturday at Stowe, rated Good.", 'more' => what else to know or null, 'date' and 'slugs' of the best (null and [] for
     * none)]. Ranked as everywhere (SnowBoard::dayRank); a day that may not be open never wins, but is named when it
     * would have. Null when none of them has a rating.
     */
    public static function bestDay(array $days, array $rows): ?array
    {
        $names = array_column($rows, 'name', 'slug');
        $today = array_unique(array_column($rows, 'today'));
        $cells = [];
        foreach ($days as $day) {
            foreach ($day['cells'] as $slug => $cell) {
                if ($cell && $cell['rating']) {
                    $cells[] = ['date' => $day['date'], 'slug' => $slug, 'rank' => SnowBoard::dayRank($cell)] + $cell;
                }
            }
        }
        if (!$cells) {
            return null;
        }
        // "today" only when it's the same day at all of them; a week from now, with its date.
        $name = function (string $date) use ($today) {
            $word = count($today) === 1 ? DayVerdict::dayName($date, reset($today)) : Carbon::parse($date)->format('l');
            $week = Carbon::parse(min($today))->addDays(7)->toDateString();
            return in_array($word, ['Today', 'Tomorrow'], true) ? lcfirst($word) : $word . ($date >= $week ? Carbon::parse($date)->format(', M j') : '');
        };
        $rated = fn (string $rating) => $rating === 'powder' ? 'Powder' : DayVerdict::RATINGS[$rating];
        $top = function (array $from) {
            $best = null;
            foreach ($from as $c) {
                $best = $c['score'] > 0 && (!$best || $c['rank'] > $best['rank']) ? $c : $best;
            }
            return $best;
        };
        // Every resort as good as $c that day.
        $with = fn (array $from, array $c) => array_values(array_filter($from, fn ($x) => $x['date'] === $c['date'] && $x['rank'] == $c['rank']));
        $at = fn (array $same) => $name($same[0]['date']) . ' at ' . ResortHub::listWords(array_map(fn ($c) => $names[$c['slug']], $same), 'or');

        $sure = array_values(array_filter($cells, fn ($c) => !$c['check']));
        $unsure = array_values(array_filter($cells, fn ($c) => $c['check']));
        $best = $top($sure);
        $maybe = $top($unsure);
        $more = [];
        $same = $best ? $with($sure, $best) : [];
        if ($best) {
            $all = ['', '', 'both ', 'all '][min(3, count($same))];
            $drier = array_filter($sure, fn ($c) => $c['rank'][0] == $best['rank'][0] && $c['rank'][1] < $best['rank'][1]);
            $word = $best['rating'] === 'powder' && count($same) === 1 ? 'a powder day' : "{$all}rated " . $rated($best['rating']);
            // What sets it apart from others with the same rating, when that's its snow.
            $word .= $drier ? ', with the most new snow of the ' . str_replace('Powder', 'powder', $rated($best['rating'])) . ' days' : '';
            $higher = $maybe && $maybe['rank'] > $best['rank'];
            $lead = $best['rating'] !== 'fair' ? 'Best day: ' . $at($same) . ", {$word}."
                : ($higher ? 'Best day we can be sure of: ' : 'No day here is rated Good. The best is ') . $at($same) . ", {$word}.";
            if ($best['early']) {
                $more[] = "That's an early look, so it can change.";
            }
            $later = array_values(array_filter($sure, fn ($c) => $c['date'] !== $best['date'] && $c['rank'] == $best['rank']));
            if ($dates = array_values(array_unique(array_column($later, 'date')))) {
                $more[] = ucfirst(match (true) {
                    count($dates) === 1 => $at($later) . ' is',
                    count($dates) > 3 => ([4 => 'four', 5 => 'five'][count($dates)] ?? 'six') . ' more days are',
                    default => ResortHub::listWords(array_map($name, $dates)) . ' are',
                }) . ' rated the same.';
            }
            if ($higher) {
                $more[] = ucfirst($at($with($unsure, $maybe))) . ' is rated ' . $rated($maybe['rating']) . ($maybe['rank'][0] > $best['rank'][0] ? '' : ', with more new snow') . ', but it may not be open: check first.';
            }
        } elseif ($maybe) {
            $same = $with($unsure, $maybe);
            $lead = 'Best day, if it\'s open: ' . $at($same) . ', rated ' . $rated($maybe['rating']) . '. Check first.';
        } elseif (array_filter($cells, fn ($c) => $c['rating'] === 'poor')) {
            $lead = 'No good day in the week ahead: nothing here is rated better than Poor.';
        } else {
            $shut = array_values(array_unique(array_column($cells, 'slug')));
            $lead = ResortHub::listWords(array_map(fn ($s) => $names[$s], $shut)) . (count($shut) === 1 ? " isn't" : " aren't") . ' due to be open in the week ahead.';
        }
        $missing = array_diff(array_keys($names), array_column($cells, 'slug'));
        if ($missing) {
            $more[] = ResortHub::listWords(array_map(fn ($s) => $names[$s], array_values($missing))) . (count($missing) === 1 ? ' has' : ' have') . " no rating right now, so we can't say for " . (count($missing) === 1 ? 'it.' : 'them.');
        }
        return ['lead' => $lead, 'more' => $more ? implode(' ', $more) : null, 'date' => ($best ?? $maybe)['date'] ?? null, 'slugs' => array_column($same, 'slug')];
    }
}
