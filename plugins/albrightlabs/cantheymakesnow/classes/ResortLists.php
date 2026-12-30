<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use AlbrightLabs\CanTheyMakeSnow\Models\Resort;

/**
 * "Which resorts...": open now, night skiing, by train, most snowmaking. Every resort's season
 * facts at once (SeasonFacts, SnowmakingFacts), for the four list pages (/open-now and the like,
 * a version per part of the world at its own address, as the weekly pages have) and for the
 * answers and columns on state and region pages. Only what we know: a resort we can't confirm
 * is counted as that, never as closed.
 */
class ResortLists
{
    /** The pages: path => name (in links) and the parts of the world with enough to list (a test counts them). */
    const TOPICS = [
        'open-now' => ['name' => 'Ski resorts open now', 'places' => ['NA', 'EU', 'JP', 'ANZ']],
        'night-skiing' => ['name' => 'Night skiing', 'places' => ['NA', 'EU', 'JP']],
        'ski-by-train' => ['name' => 'Ski by train or bus', 'places' => ['NA', 'EU', 'JP', 'ANZ']],
        'most-snowmaking' => ['name' => 'Most snowmaking', 'places' => ['NA']], // (one page for everywhere)
    ];

    /** The parts of the world (SeasonWeek::COUNTRIES' paths): in words. */
    const PLACES = [
        'NA' => ['name' => 'US and Canada', 'title' => 'the US and Canada', 'where' => 'the US and Canada'],
        'EU' => ['name' => 'Alps and Pyrenees', 'title' => 'the Alps and Pyrenees', 'where' => 'Austria, Switzerland, France and Italy'],
        'JP' => ['name' => 'Japan', 'title' => 'Japan', 'where' => 'Japan'],
        'ANZ' => ['name' => 'Australia and New Zealand', 'title' => 'Australia and New Zealand', 'where' => 'Australia and New Zealand'],
    ];

    /** How far ahead "opening soon" looks. */
    const SOON_DAYS = 14;
    const CACHE = 'resort-facts';
    /** Tests: facts worked out once for several pages (null works them out each time). */
    public static ?array $kept = null;

    /**
     * Every enabled resort, by slug: name, state, url; kind (SeasonFacts::open()), basis and word ("Yes",
     * "Should be", "Opens Jan 9"); hours ("9 AM to 4 PM" today); opens, closes (Y-m-d); night (which nights),
     * nights (their season); train ('resort', 'near' or null), way (how to get there); pct, cover and guns
     * (snowmaking), none (makes no snow). Worked out for everyone every ten minutes.
     */
    public static function facts(): array
    {
        if (app()->runningUnitTests()) {
            return self::$kept ?? self::work();
        }
        return Cache::flexible(self::CACHE, [600, 7200], fn () => self::work(), ['seconds' => 60]);
    }

    /** Works them out ahead of visitors (Plugin's schedule). */
    public static function warm(): void
    {
        Cache::forget(self::CACHE);
        self::facts();
    }

    protected static function work(?Carbon $now = null): array
    {
        $now = $now ?? Carbon::now('UTC');
        // Most resorts have no lift report: ask only for those that do.
        $reports = array_flip(DB::table(LiftStatus::TABLE)->whereNotNull('lifts_total')->pluck('resort_id')->all());
        // The best known first, for lists cut short.
        $rank = array_flip(Resort::isEnabled()->popular()->pluck('slug')->all());
        $rows = [];
        foreach (Resort::isEnabled()->orderBy('name')->get(['id', 'slug', 'name', 'state', 'time_zone']) as $r) {
            $status = isset($reports[$r->id]) ? LiftStatus::forResort($r->id, $r->time_zone ?: 'America/New_York', $now) : null;
            $f = SeasonFacts::today($r, $status, $now);
            $kind = SeasonFacts::open($f);
            $dates = SeasonFacts::dates($f);
            $today = in_array($kind, ['running', 'open', 'maybe'], true) ? LiftHours::on($f['entry'], Carbon::parse($f['date'])) : null;
            $snow = SnowmakingFacts::forSlug($r->slug);
            $rows[$r->slug] = [
                'slug' => $r->slug, 'name' => $r->name, 'state' => $r->state, 'url' => Resort::urlFor($r->slug), 'date' => $f['date'], 'rank' => $rank[$r->slug] ?? 9999,
                'kind' => $kind, 'basis' => $f['on']['basis'] ?? null, 'word' => self::word($kind, $f),
                'hours' => $today ? LiftHours::label($today['open']) . ' to ' . LiftHours::label($today['close']) : null,
                'opens' => $dates['opens'], 'closes' => $dates['closes'],
                'night' => $f['night'] && $f['night']['now'] !== 'Over for this season' ? ucfirst(preg_replace('/^(Once it opens|In season): /', '', (string) $f['night']['text'])) : null,
                'nights' => $f['night']['season'] ?? null,
                'noNight' => !$f['night'] && isset(NightSkiing::all()['none'][$r->slug]),
                'train' => $f['transport'] ? GettingThere::train($r->slug) : null,
                'way' => $f['transport'] ? rtrim($f['transport']['text'], '.') . '.' . ($f['transport']['total'] ? ' ' . rtrim($f['transport']['total'], '.') . '.' : '') : null,
                'pct' => $snow['pct'] ?? null, 'cover' => $snow['coverage'] ?? null, 'whole' => $snow['whole'] ?? false, 'guns' => $snow['guns'] ?? null, 'none' => $snow['none'] ?? false,
            ];
        }
        return $rows;
    }

    /** "14 of 22 lifts", "Yes", "Should be", "Opens Jan 9": the "Open today" column. Null when we can't say. */
    protected static function word(?string $kind, array $facts): ?string
    {
        return match ($kind) {
            'running' => "{$facts['status']['liftsOpen']} of {$facts['status']['liftsTotal']} lifts",
            'open' => $facts['on']['basis'] === 'feed' ? 'Yes' : 'Should be',
            'maybe' => 'Check first',
            'shut' => 'Not today',
            'unsure' => 'Not confirmed',
            'not-yet' => !empty($facts['on']['opens']) && $facts['on']['opens'] > $facts['date'] ? 'Opens ' . Carbon::parse($facts['on']['opens'])->format('M j') : 'Not yet',
            'closed' => 'Closed',
            default => null,
        };
    }

    /** The rows of these states, by name. */
    public static function in(array $codes): array
    {
        return array_values(array_filter(self::facts(), fn ($r) => in_array($r['state'], $codes, true)));
    }

    /** Open for the season today, surely or by its dates (a hill shut on Tuesdays counts). */
    public static function isOpen(array $r): bool
    {
        return in_array($r['kind'], ['running', 'open', 'maybe', 'shut'], true);
    }

    /** The address of a topic's page for a part of the world. */
    public static function url(string $topic, string $country = 'NA'): string
    {
        $path = SeasonWeek::COUNTRIES[$country]['path'];
        return rtrim(url('/'), '/') . '/' . $topic . ($path ? '/' . $path : '');
    }

    /** Which parts of the world a topic has a page for now. */
    public static function countries(string $topic): array
    {
        return array_values(array_filter(array_keys(self::PLACES), fn ($c) => self::has($topic, $c)));
    }

    public static function has(string $topic, string $country): bool
    {
        // (The southern winter's "open now" is a page from May to October.)
        return in_array($country, self::TOPICS[$topic]['places'] ?? [], true)
            && ($topic !== 'open-now' || $country !== 'ANZ' || in_array(Carbon::now('Australia/Sydney')->month, [5, 6, 7, 8, 9, 10], true));
    }

    /** The part of the world a state is in. */
    public static function placeOf(?string $state): string
    {
        return ['US' => 'NA', 'CA' => 'NA', 'JP' => 'JP', 'AU' => 'ANZ', 'NZ' => 'ANZ'][Resort::countryOf($state)] ?? 'EU';
    }

    /** A link to a topic's page for a resort's part of the world: ['name', 'url'], or null without one. */
    public static function link(string $topic, ?string $state, string $name): ?array
    {
        $country = $topic === 'most-snowmaking' ? 'NA' : self::placeOf($state);
        return self::has($topic, $country) ? ['name' => $name, 'url' => self::url($topic, $country)] : null;
    }

    /** Every page there is now, for the sitemap: [url => name]. */
    public static function pages(): array
    {
        $pages = [];
        foreach (self::TOPICS as $topic => $t) {
            foreach (self::countries($topic) as $c) {
                $pages[self::url($topic, $c)] = $t['name'] . ($c === 'NA' ? '' : ': ' . self::PLACES[$c]['name']);
            }
        }
        return $pages;
    }

    /** The rows a topic lists for a part of the world. */
    protected static function rows(string $topic, string $country): array
    {
        $all = self::in($topic === 'most-snowmaking' ? Resort::countryCodes('ALL') : Resort::countryCodes($country));
        return array_values(array_filter($all, fn ($r) => match ($topic) {
            'open-now' => true,
            'night-skiing' => (bool) $r['night'],
            'ski-by-train' => (bool) $r['way'],
            'most-snowmaking' => $r['pct'] !== null || $r['guns'] || $r['none'],
        }));
    }

    /**
     * A list page's content, or null for one that doesn't exist: title, description, heading, summary (dated,
     * to be quoted as it is), url, places (links to the other parts of the world), and groups of rows:
     * [['id', 'name', 'url' => its state's page or null, 'rows']], with 'soon' for /open-now.
     */
    public static function page(string $topic, ?string $path): ?array
    {
        $country = SeasonWeek::countryForPath($path);
        if (!$country || !isset(self::TOPICS[$topic]) || !self::has($topic, $country)) {
            return null;
        }
        $rows = self::rows($topic, $country);
        $place = self::PLACES[$country];
        $zone = SeasonWeek::COUNTRIES[$country]['timeZone'];
        $now = Carbon::now($zone);
        $base = ['topic' => $topic, 'country' => $country, 'where' => $place['where'], 'url' => self::url($topic, $country), 'canonical' => self::url($topic, $country), 'count' => count($rows),
            'asOf' => $now->format('M j, Y'), 'places' => array_map(fn ($c) => ['name' => self::PLACES[$c]['name'], 'url' => self::url($topic, $c), 'current' => $c === $country], self::countries($topic))];
        return $base + self::{'page' . str_replace(' ', '', ucwords(str_replace('-', ' ', $topic)))}($rows, $country, $place, $now);
    }

    protected static function pageOpenNow(array $rows, string $country, array $place, Carbon $now): array
    {
        $south = SeasonWeek::COUNTRIES[$country]['south'];
        $late = Hemisphere::lateMonth($south);
        // In spring the question is who's still open, and until when.
        $spring = $now->month >= $late && $now->month <= $late + 2;
        $open = array_values(array_filter($rows, [self::class, 'isOpen']));
        $reported = count(array_filter($open, fn ($r) => $r['kind'] === 'running' || $r['basis'] === 'feed'));
        $waiting = count(array_filter($rows, fn ($r) => $r['kind'] === 'not-yet'));
        $closed = count(array_filter($rows, fn ($r) => $r['kind'] === 'closed'));
        $unknown = count($rows) - count($open) - $waiting - $closed;
        $by = array_filter([
            $reported ? "{$reported} by their own lift reports" : null,
            count($open) - $reported ? (count($open) - $reported) . ' by published dates and ski reports' : null,
        ]);
        $rest = array_filter([
            $waiting ? "{$waiting} " . ($waiting === 1 ? "hasn't" : "haven't") . ' opened yet' : null,
            $closed ? "{$closed} " . ($closed === 1 ? 'has' : 'have') . ' closed for the season' : null,
            $unknown ? "we can't confirm {$unknown}" : null,
        ]);
        $summary = 'As of ' . $now->format('g:i A T') . ' on ' . $now->format('M j, Y') . ', ' . ($open ? count($open) . ' of the ' . count($rows) : 'none of the ' . count($rows)) . " ski resorts we track in {$place['where']} "
            . ($open ? (count($open) === 1 ? 'is' : 'are') . ' open for the season' . (count($by) === 1 ? ', ' . preg_replace('/^\d+ /', '', reset($by)) : ': ' . ResortHub::listWords(array_values($by))) : 'is open for the season') . '.'
            . ($rest ? ' ' . ucfirst(ResortHub::listWords(array_values($rest))) . '.' : '');
        $ahead = $now->copy()->addDays(self::SOON_DAYS)->toDateString();
        $soon = array_values(array_filter($rows, fn ($r) => $r['kind'] === 'not-yet' && $r['opens'] && $r['opens'] > $r['date'] && $r['opens'] <= $ahead));
        usort($soon, fn ($a, $b) => [$a['opens'], $a['name']] <=> [$b['opens'], $b['name']]);
        $title = $spring ? 'Ski Resorts Still Open' : 'Ski Resorts Open Now';
        if ($spring) {
            usort($open, fn ($a, $b) => [$b['closes'] ?? '0', $a['name']] <=> [$a['closes'] ?? '0', $b['name']]);
        }
        return [
            'spring' => $spring,
            'title' => "{$title}: {$place['name']}, Updated Through the Day | Can They Make Snow?",
            'description' => "Which ski resorts in {$place['where']} are " . ($spring ? 'still open, and until when' : 'open today') . '? Every resort we track, state by state, from their own lift reports and published dates, with today\'s lift hours.',
            'heading' => ($spring ? 'Which ski resorts are still open in ' : 'Which ski resorts are open now in ') . $place['where'] . '?',
            'summary' => $summary,
            'soon' => $soon,
            'groups' => $spring ? [['id' => 'open', 'name' => 'Open, latest to close first', 'url' => null, 'rows' => $open]] : self::byState($rows, $country, fn ($a, $b) => [self::isOpen($b), $a['name']] <=> [self::isOpen($a), $b['name']]),
        ];
    }

    protected static function pageNightSkiing(array $rows, string $country, array $place, Carbon $now): array
    {
        $none = count(array_filter(self::in(Resort::countryCodes($country)), fn ($r) => $r['noNight']));
        $late = array_filter($rows, fn ($r) => preg_match('/until (1\d PM|midnight|\d(:\d\d)? AM)/', $r['night']));
        return [
            'title' => "Night Skiing in {$place['title']}: " . count($rows) . ' Resorts, Nights and Hours | Can They Make Snow?',
            'description' => count($rows) . " ski resorts in {$place['where']} with night skiing: which nights each one runs and until when, from the resorts' own sites, state by state.",
            'heading' => "Which ski resorts have night skiing in {$place['where']}?",
            'summary' => 'As of ' . $now->format('M j, Y') . ', ' . count($rows) . " ski resorts we track in {$place['where']} run night skiing this season" . ($late ? ', and ' . count($late) . ' of them stay open until 10 PM or later on some nights' : '') . '.'
                . ($none ? " {$none} more list none. The rest don't say." : ''),
            'groups' => self::byState($rows, $country),
        ];
    }

    protected static function pageSkiByTrain(array $rows, string $country, array $place, Carbon $now): array
    {
        $by = ['resort' => [], 'near' => [], 'bus' => []];
        foreach ($rows as $r) {
            $by[$r['train'] ?? 'bus'][] = $r;
        }
        $n = array_map('count', $by);
        $names = ['resort' => 'Train to the resort', 'near' => 'Train, then a bus or shuttle', 'bus' => 'Bus or shuttle'];
        return [
            'title' => "Ski Resorts by Train in {$place['title']}, and by Bus | Can They Make Snow?",
            'description' => "How to ski in {$place['where']} without a car: " . ResortHub::listWords(array_values(array_filter([$n['resort'] ? "{$n['resort']} resorts with a train to the village or the lifts" : null, $n['near'] ? "{$n['near']} by train and then bus" : null, $n['bus'] ? "{$n['bus']} by bus" : null]))) . '.',
            'heading' => "Which ski resorts in {$place['where']} can you reach by train?",
            'summary' => 'As of ' . $now->format('M j, Y') . ', we have the way there without a car for ' . count($rows) . " ski resorts in {$place['where']}. " . preg_replace_callback('/^\d+/', fn ($m) => ucfirst(self::number((int) $m[0])), ResortHub::listWords(array_values(array_filter([
                $n['resort'] ? "{$n['resort']} " . ($n['resort'] === 1 ? 'has a train' : 'have a train') . ' to the village or the lifts' : null,
                $n['near'] ? "{$n['near']} " . ($n['near'] === 1 ? 'takes' : 'take') . ' a train and then a bus or shuttle' : null,
                $n['bus'] ? "{$n['bus']} " . ($n['bus'] === 1 ? 'has' : 'have') . ' a bus or shuttle' : null,
            ])))) . '.',
            'groups' => array_values(array_filter(array_map(fn ($k) => ['id' => $k, 'name' => $names[$k], 'url' => null, 'rows' => $by[$k]], array_keys($names)), fn ($g) => $g['rows'])),
        ];
    }

    protected static function pageMostSnowmaking(array $rows, string $country, array $place, Carbon $now): array
    {
        $none = array_values(array_filter($rows, fn ($r) => $r['none']));
        $cover = array_values(array_filter($rows, fn ($r) => $r['pct'] !== null && !$r['none']));
        usort($cover, fn ($a, $b) => [$b['pct'], $b['guns'] ?? 0, $a['name']] <=> [$a['pct'], $a['guns'] ?? 0, $b['name']]);
        $guns = array_values(array_filter($rows, fn ($r) => $r['guns'] && !$r['whole']));
        usort($guns, fn ($a, $b) => [$b['guns'], $a['name']] <=> [$a['guns'], $b['name']]);
        $guns = array_slice($guns, 0, 25);
        $full = count(array_filter($cover, fn ($r) => $r['pct'] >= 100));
        $top = $guns[0] ?? null;
        return [
            'where' => 'the world',
            'title' => 'Ski Resorts With the Most Snowmaking: Coverage and Snow Guns | Can They Make Snow?',
            'description' => "{$full} ski resorts can make snow on every trail." . ($top ? " {$top['name']} has the most snow guns we've found, " . number_format($top['guns']) . '.' : '') . ' Published snowmaking coverage and snow guns, resort by resort, and the ones that make no snow at all.',
            'heading' => 'Which ski resorts have the most snowmaking?',
            'summary' => 'As of ' . $now->format('M j, Y') . ', ' . count($cover) . " ski resorts we track publish how much of their terrain or trails snowmaking covers, and {$full} of them cover all of it."
                . ($top ? " {$top['name']} has the most snow guns we've found: " . number_format($top['guns']) . '.' : '') . ($none ? ' ' . count($none) . ' make no snow at all.' : ''),
            'groups' => array_values(array_filter([
                ['id' => 'snow-guns', 'name' => 'Most snow guns', 'url' => null, 'rows' => $guns, 'show' => 'guns'],
                ['id' => 'coverage', 'name' => 'Share of terrain or trails covered', 'url' => null, 'rows' => $cover, 'show' => 'cover'],
                ['id' => 'no-snowmaking', 'name' => 'No snowmaking: natural snow only', 'url' => null, 'rows' => $none, 'show' => 'none'],
            ], fn ($g) => $g['rows'])),
        ];
    }

    /** Rows by state, in the order the site lists countries, then by name; $sort orders a state's own rows. */
    protected static function byState(array $rows, string $country, ?callable $sort = null): array
    {
        $groups = [];
        foreach ($rows as $r) {
            $groups[$r['state']] ??= ['id' => Resort::stateSlug($r['state']), 'name' => Resort::SUBDIVISION_NAMES[$r['state']] ?? $r['state'], 'url' => Resort::stateUrl($r['state']), 'country' => Resort::countryOf($r['state']), 'rows' => []];
            $groups[$r['state']]['rows'][] = $r;
        }
        foreach ($groups as &$g) {
            if ($sort) {
                usort($g['rows'], $sort);
            }
        }
        unset($g);
        usort($groups, fn ($a, $b) => [Resort::countryRank($a['country']), $a['name']] <=> [Resort::countryRank($b['country']), $b['name']]);
        return $groups;
    }

    /**
     * A state's or region's questions, answered from its resorts: which are open today, have night skiing, stay
     * open latest, can be reached without a car and have the most snowmaking; each only when we hold something
     * that answers it. [['q', 'a', 'more' => ['name', 'url'] of the matching list or null]].
     */
    public static function answers(array $codes, string $where): array
    {
        $rows = self::in($codes);
        if (!$rows) {
            return [];
        }
        $asOf = Carbon::parse(max(array_column($rows, 'date')))->format('M j, Y');
        $n = count($rows);
        $of = $n === 1 ? "the one ski resort we track in {$where}" : "the {$n} ski resorts we track in {$where}";
        $more = fn (string $topic, string $name) => self::link($topic, $codes[0], $name);
        $out = [];

        $open = array_filter($rows, [self::class, 'isOpen']);
        $known = array_filter($rows, fn ($r) => $r['kind'] !== null);
        if ($known) {
            $say = array_filter([
                'By their own lift reports' => self::names(array_filter($open, fn ($r) => $r['kind'] === 'running' || $r['basis'] === 'feed')),
                'By published dates and ski reports' => self::names(array_filter($open, fn ($r) => $r['kind'] !== 'running' && $r['basis'] !== 'feed')),
                'Not open yet' => self::names(array_filter($rows, fn ($r) => $r['kind'] === 'not-yet'), fn ($r) => $r['opens'] && $r['opens'] > $r['date'] ? Carbon::parse($r['opens'])->format('M j') : null),
                'Closed for the season' => self::names(array_filter($rows, fn ($r) => $r['kind'] === 'closed')),
                "We can't confirm" => self::names(array_filter($rows, fn ($r) => $r['kind'] === null || $r['kind'] === 'unsure')),
            ]);
            $lead = "As of {$asOf}, " . match (true) {
                $n === 1 => $open ? "{$rows[0]['name']}, {$of}, is open for the season" : "{$rows[0]['name']}, {$of}, isn't confirmed open",
                count($open) === $n => 'all ' . ($n === 2 ? 'two' : $n) . " ski resorts we track in {$where} are open for the season",
                !$open => "none of {$of} is confirmed open for the season",
                default => count($open) . " of {$of} " . (count($open) === 1 ? 'is' : 'are') . ' open for the season',
            } . '.';
            $out[] = ['q' => "What ski resorts are open in {$where} right now?", 'a' => $lead . ($n > 1 ? ' ' . implode(' ', array_map(fn ($k, $v) => "{$k}: {$v}.", array_keys($say), $say)) : ''), 'more' => $more('open-now', 'Every resort open now')];
        }

        $night = array_values(array_filter($rows, fn ($r) => $r['night']));
        if ($night) {
            $few = count($night) <= 6;
            $out[] = ['q' => "Which ski resorts in {$where} have night skiing?", 'a' => (count($night) === 1 ? "{$night[0]['name']}: {$night[0]['night']}" : ucfirst(self::number(count($night))) . ' of them: ' . self::names($night, $few ? fn ($r) => preg_replace('/^Nightly/', 'nightly', $r['night']) : null, $few ? 6 : 12)) . ". (From the resorts' own sites, {$asOf}.)", 'more' => $more('night-skiing', 'Night skiing everywhere')];
        }

        $closing = array_values(array_filter($rows, fn ($r) => $r['closes'] && $r['closes'] >= $r['date'] && self::isOpen($r) || ($r['closes'] && $r['kind'] === 'not-yet')));
        if (count($closing) >= 2) {
            usort($closing, fn ($a, $b) => [$b['closes'], $a['name']] <=> [$a['closes'], $b['name']]);
            $last = array_values(array_filter($closing, fn ($r) => $r['closes'] === $closing[0]['closes']));
            $next = array_slice($closing, count($last), 3);
            $out[] = ['q' => "Which ski resorts in {$where} stay open latest?", 'a' => 'Of the ' . count($closing) . ' with a published closing day, ' . self::names($last) . (count($last) === 1 ? ' plans' : ' plan') . ' to stay open longest, to ' . Carbon::parse($last[0]['closes'])->format('M j, Y') . '.'
                . ($next ? ' Next: ' . self::names($next, fn ($r) => Carbon::parse($r['closes'])->format('M j')) . '.' : '') . ' Dates can move with the snow.', 'more' => null];
        }

        $by = ['Train to the village or the lifts' => array_filter($rows, fn ($r) => $r['train'] === 'resort'), 'Train, then a bus or shuttle' => array_filter($rows, fn ($r) => $r['train'] === 'near'), 'Bus or shuttle' => array_filter($rows, fn ($r) => $r['way'] && !$r['train'])];
        if (array_filter($by)) {
            $out[] = ['q' => "Can you ski in {$where} without a car?", 'a' => 'Yes. ' . implode(' ', array_map(fn ($k, $v) => "{$k}: " . self::names($v) . '.', array_keys(array_filter($by)), array_filter($by))), 'more' => $more('ski-by-train', 'How to get to each one')];
        }

        $cover = array_values(array_filter($rows, fn ($r) => $r['pct'] !== null && !$r['none']));
        if (count($cover) >= 2) {
            usort($cover, fn ($a, $b) => [$b['pct'], $b['guns'] ?? 0, $a['name']] <=> [$a['pct'], $a['guns'] ?? 0, $b['name']]);
            $out[] = ['q' => "Which ski resorts in {$where} have the most snowmaking?", 'a' => 'By the share of terrain or trails it covers, of the ' . count($cover) . ' that publish it: ' . self::names(array_slice($cover, 0, 6), fn ($r) => "{$r['pct']}%", 6, true) . '.', 'more' => $more('most-snowmaking', 'The most snowmaking anywhere')];
        }
        return $out;
    }

    /** "A, B and C", or "A (Jan 2), B and 6 more", then the best known first unless they're $ranked already; $note adds a few words after a name. */
    protected static function names(array $rows, ?callable $note = null, int $most = 8, bool $ranked = false): string
    {
        $rows = array_values($rows);
        // One more than fits is named rather than counted.
        $cut = count($rows) > $most + 1 ? $most : count($rows);
        if ($cut < count($rows) && !$ranked) {
            usort($rows, fn ($a, $b) => $a['rank'] <=> $b['rank']);
        }
        $names = array_map(fn ($r) => $r['name'] . ($note && ($w = $note($r)) ? " ({$w})" : ''), array_slice($rows, 0, $cut));
        if (count($rows) > $cut) {
            $names[] = (count($rows) - $cut) . ' more';
        }
        return $names ? ResortHub::listWords($names) : '';
    }

    protected static function number(int $n): string
    {
        return [1 => 'one', 2 => 'two', 3 => 'three', 4 => 'four', 5 => 'five', 6 => 'six', 7 => 'seven', 8 => 'eight', 9 => 'nine'][$n] ?? (string) $n;
    }
}
