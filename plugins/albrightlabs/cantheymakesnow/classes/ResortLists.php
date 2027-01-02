<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use AlbrightLabs\CanTheyMakeSnow\Models\Resort;

/**
 * "Which resorts...": open now, night skiing, by train, most snowmaking, overnight parking, uphill skiing. Every resort's season
 * facts at once (SeasonFacts, SnowmakingFacts), for the list pages (/open-now and the like,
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
        'ski-by-train' => ['name' => 'Ski by train or bus', 'places' => ['NA', 'EU', 'JP']],
        'most-snowmaking' => ['name' => 'Most snowmaking', 'places' => ['NA']], // (one page for everywhere)
        // ('only': not linked from other parts of the world, which it says nothing about.)
        'overnight-parking' => ['name' => 'Overnight parking', 'places' => ['NA'], 'only' => true],
        'uphill-skiing' => ['name' => 'Uphill skiing', 'places' => ['NA'], 'only' => true],
    ];

    /** The parts of the world (SeasonWeek::COUNTRIES' paths): in words. */
    const PLACES = [
        'NA' => ['name' => 'US and Canada', 'title' => 'the US and Canada', 'where' => 'the US and Canada', 'by' => 'state by state'],
        'EU' => ['name' => 'Alps and Pyrenees', 'title' => 'the Alps and Pyrenees', 'where' => 'Austria, Switzerland, France and Italy', 'by' => 'region by region'],
        'JP' => ['name' => 'Japan', 'title' => 'Japan', 'where' => 'Japan', 'by' => 'prefecture by prefecture'],
        'ANZ' => ['name' => 'Australia and New Zealand', 'title' => 'Australia and New Zealand', 'where' => 'Australia and New Zealand', 'by' => 'region by region'],
    ];

    /** The word for a hill whose site says it isn't running this season. */
    const IDLE_YEAR = 'Not this winter';
    /** How far ahead "opening soon" looks. */
    const SOON_DAYS = 14;
    const CACHE = 'resort-facts-3'; // (A new number whenever the rows get new keys: old rows would break the pages until rebuilt.)
    /** Tests: facts worked out once for several pages (null works them out each time). */
    public static ?array $kept = null;

    /**
     * Every enabled resort, by slug: name, state, url; kind (SeasonFacts::open()), basis and word ("Yes",
     * "Should be", "Opens Jan 9"); hours ("9 AM to 4 PM" today); opens, closes (Y-m-d); night (which nights),
     * nights (their season), nightChecked; train ('resort', 'near', 'taxi' or null), way (how to get there by public transport); pct, cover and guns
     * (snowmaking), none (makes no snow); lot, camp and skin (SkiCulture::facts()'s overnight, camp and uphill); at ("44.53,-72.78") and
     * on (the pass products good there, "ikon ikon-base"), for the browser to sort and filter by. Worked out for everyone every ten minutes.
     */
    public static function facts(): array
    {
        if (app()->runningUnitTests()) {
            return self::$kept ?? self::work();
        }
        return Cache::flexible(self::CACHE, [600, 7200], fn () => self::work(), ['seconds' => 60]);
    }

    /** Works them out ahead of visitors (Plugin's schedule). The old ones stay until the new are ready, and if that fails. */
    public static function warm(): void
    {
        $rows = self::work();
        // (The pair of keys Cache::flexible() reads.)
        Cache::putMany([self::CACHE => $rows, 'illuminate:cache:flexible:created:' . self::CACHE => Carbon::now()->getTimestamp()], 7200);
    }

    protected static function work(?Carbon $now = null): array
    {
        $now = $now ?? Carbon::now('UTC');
        // Most resorts have no lift report: ask only for those that do.
        $reports = array_flip(DB::table(LiftStatus::TABLE)->whereNotNull('lifts_total')->pluck('resort_id')->all());
        // The best known first, for lists cut short.
        $rank = array_flip(Resort::isEnabled()->popular()->pluck('slug')->all());
        $on = self::passes($now);
        $rows = [];
        foreach (Resort::isEnabled()->orderBy('name')->get(['id', 'slug', 'name', 'state', 'time_zone', 'lat', 'lon']) as $r) {
            $status = isset($reports[$r->id]) ? LiftStatus::forResort($r->id, $r->time_zone ?: 'America/New_York', $now) : null;
            $f = SeasonFacts::today($r, $status, $now);
            $kind = SeasonFacts::open($f);
            $dates = SeasonFacts::dates($f);
            $evening = SeasonFacts::eveningOnly($f);
            $today = in_array($kind, ['running', 'open', 'maybe'], true) && !$evening ? LiftHours::on($f['entry'], Carbon::parse($f['date'])) : null;
            $way = $f['transport']['public'] ?? null;
            $snow = SnowmakingFacts::forSlug($r->slug);
            $rules = SkiCulture::facts($r->slug, Carbon::parse($f['date']));
            $rows[$r->slug] = [
                'slug' => $r->slug, 'name' => $r->name, 'state' => $r->state, 'url' => Resort::urlFor($r->slug), 'date' => $f['date'], 'rank' => $rank[$r->slug] ?? 9999,
                'kind' => $kind, 'basis' => $f['on']['basis'] ?? null, 'word' => self::word($kind, $f),
                'hours' => $today ? LiftHours::label($today['open']) . ' to ' . LiftHours::label($today['close']) : ($evening && $kind !== null ? 'Evening only' : null),
                'opens' => $dates['opens'], 'closes' => $dates['closes'],
                'night' => self::nights($f['night']),
                'nights' => $f['night']['season'] ?? null, 'nightChecked' => $f['night'] ? (NightSkiing::forSlug($r->slug)['checked'] ?? null) : null,
                'noNight' => !$f['night'] && isset(NightSkiing::all()['none'][$r->slug]),
                'train' => $way ? ($f['transport']['train'] ?? null) : null, 'way' => $way,
                'pct' => $snow['pct'] ?? null, 'cover' => $snow['coverage'] ?? null, 'whole' => $snow['whole'] ?? false, 'guns' => $snow['guns'] ?? null, 'none' => $snow['none'] ?? false,
                'lot' => $rules['overnight'] ?? null, 'camp' => $rules['camp'] ?? null, 'skin' => $rules['uphill'] ?? null,
                'at' => round((float) $r->lat, 3) . ',' . round((float) $r->lon, 3), 'on' => $on[$r->slug] ?? '',
            ];
        }
        return $rows;
    }

    /** This season's pass products good at each resort: slug => "ikon ikon-base". */
    protected static function passes(Carbon $now): array
    {
        $on = [];
        foreach (Passes::current($now)['passes'] ?? [] as $pass) {
            foreach ($pass['resorts'] as $slug => $resort) {
                $on[$slug] = ltrim(($on[$slug] ?? '') . ' ' . implode(' ', array_keys($resort['access'])));
            }
        }
        return $on;
    }

    /** Which nights, for a list: "Wed to Sat until 9 PM", "Nightly until 9 PM, once it opens" (or ", in season"), "Over for this season". */
    protected static function nights(?array $night): ?string
    {
        if (!$night) {
            return null;
        }
        if ($night['now'] === 'Over for this season') {
            return $night['now'];
        }
        preg_match('/^(?:(Once it (?:re)?opens|In season): )?(.*)$/s', (string) $night['text'], $m);
        return ucfirst($m[2]) . ($m[1] !== '' ? ', ' . lcfirst($m[1]) : '');
    }

    /** "14 of 22 lifts", "Yes", "Should be", "Opens Jan 9": the "Open today" column. Null when we can't say. */
    protected static function word(?string $kind, array $facts): ?string
    {
        return match ($kind) {
            'running', 'idle' => "{$facts['status']['liftsOpen']} of {$facts['status']['liftsTotal']} lifts",
            'open' => $facts['on']['basis'] === 'feed' ? 'Yes' : 'Should be',
            'maybe' => 'Check first',
            'shut' => 'Not today',
            'unsure' => 'Not confirmed',
            'not-yet' => !empty($facts['on']['opens']) && $facts['on']['opens'] > $facts['date'] ? 'Opens ' . Carbon::parse($facts['on']['opens'])->format('M j') : (str_starts_with((string) $facts['on']['text'], 'Closed for now') ? 'Closed for now' : 'Not yet'),
            'closed' => $facts['on']['text'] === 'Not running this winter' ? self::IDLE_YEAR : 'Closed',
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
        return in_array($r['kind'], ['running', 'idle', 'open', 'maybe', 'shut'], true);
    }

    /** Its lifts run today, or should: not one that's shut on this day of the week, or shows none running. */
    public static function runsToday(array $r): bool
    {
        return in_array($r['kind'], ['running', 'open'], true);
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

    /** A link to a topic's page for a resort's part of the world: ['name', 'url'], or null without one. {place} in the name is that part. */
    public static function link(string $topic, ?string $state, string $name): ?array
    {
        $country = $topic === 'most-snowmaking' ? 'NA' : self::placeOf($state);
        return self::has($topic, $country) ? ['name' => str_replace('{place}', self::PLACES[$country]['title'], $name), 'url' => self::url($topic, $country)] : null;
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
            'overnight-parking' => $r['lot'] || $r['camp'],
            'uphill-skiing' => (bool) $r['skin'],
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
            'asOf' => $now->format('M j, Y'), 'places' => array_map(fn ($c) => ['code' => $c, 'name' => self::PLACES[$c]['name'], 'url' => self::url($topic, $c), 'current' => $c === $country], self::countries($topic))];
        $page = $base + self::{'page' . str_replace(' ', '', ucwords(str_replace('-', ' ', $topic)))}($rows, $country, $place, $now);
        // Jump links, a row per country; the other lists for the same part of the world.
        $jumps = [];
        foreach ($page['groups'] as $g) {
            $c = $g['country'] ?? '';
            $jumps[$c] ??= ['code' => $c, 'name' => $g['countryName'] ?? LostSkiAreas::COUNTRY_NAMES[$c] ?? $c, 'groups' => []];
            $jumps[$c]['groups'][] = ['id' => $g['id'], 'name' => $g['name']];
        }
        $more = ['open-now' => 'ski resorts open now', 'night-skiing' => 'night skiing', 'ski-by-train' => 'skiing by train or bus', 'most-snowmaking' => 'the most snowmaking', 'overnight-parking' => 'sleeping in the lot', 'uphill-skiing' => 'uphill skiing'];
        return $page + ['jumps' => array_values($jumps), 'more' => array_values(array_filter(array_map(fn ($t, $n) => $t === $topic || ($country !== 'NA' && !empty(self::TOPICS[$t]['only'])) ? null
            : ['name' => $n, 'url' => self::url($t, $t !== 'most-snowmaking' && self::has($t, $country) ? $country : 'NA')], array_keys($more), $more)))];
    }

    /**
     * The footer's links to these pages: ['name', 'url', 'for' => the parts of the world it's shown for, as "NA ANZ"
     * where a part has no page of its own].
     */
    public static function footer(): array
    {
        $names = ['open-now' => 'Open now', 'night-skiing' => 'Night skiing', 'ski-by-train' => 'By train or bus', 'most-snowmaking' => 'Most snowmaking', 'overnight-parking' => 'Overnight parking', 'uphill-skiing' => 'Uphill skiing'];
        $links = [];
        foreach ($names as $topic => $name) {
            foreach (self::countries($topic) as $c) {
                $for = $c === 'NA' && empty(self::TOPICS[$topic]['only']) ? array_filter(array_keys(self::PLACES), fn ($p) => $p === 'NA' || !self::has($topic, $p)) : [$c];
                $links[] = ['name' => $name, 'url' => self::url($topic, $c), 'for' => implode(' ', $for)];
            }
        }
        return $links;
    }

    protected static function pageOpenNow(array $rows, string $country, array $place, Carbon $now): array
    {
        $south = SeasonWeek::COUNTRIES[$country]['south'];
        // From April (October in the south) the question is who's still open, and until when.
        $spring = SeasonStatus::lateOn($now->month, $south) && ($south ? $now->month === 10 : $now->month <= 6);
        $open = array_values(array_filter($rows, [self::class, 'isOpen'])); // (in season, shut today or not)
        $today = array_filter($open, [self::class, 'runsToday']);
        $reported = count(array_filter($today, [self::class, 'reported']));
        $dated = count($today) - $reported;
        $kinds = fn (string ...$k) => count(array_filter($rows, fn ($r) => in_array($r['kind'], $k, true)));
        [$shut, $idle, $maybe, $waiting, $closed] = [$kinds('shut'), $kinds('idle'), $kinds('maybe'), $kinds('not-yet'), $kinds('closed')];
        $off = count(array_filter($rows, fn ($r) => $r['word'] === self::IDLE_YEAR));
        $unknown = count($rows) - count($open) - $waiting - $closed;
        $rest = array_filter([
            $shut ? "{$shut} more " . ($shut === 1 ? 'is' : 'are') . ' in season but not running' . ($maybe ? '' : ' today') : null,
            $idle ? "{$idle} showed no lifts running at " . ($idle === 1 ? 'its' : 'their') . ' last report' : null,
            $maybe ? "{$maybe} may open for the holidays" : null,
            $waiting ? "{$waiting} " . ($waiting === 1 ? "hasn't" : "haven't") . ' opened yet' : null,
            $closed - $off ? ($closed - $off) . ' ' . ($closed - $off === 1 ? 'has' : 'have') . ' closed for the season' : null,
            $off ? "{$off} " . ($off === 1 ? "isn't" : "aren't") . ' running this winter' : null,
            $unknown ? "we can't confirm {$unknown}" : null,
        ]);
        $summary = 'As of ' . $now->format('g:i A T') . ' on ' . $now->format('M j, Y') . ', ' . match (true) {
            !$today => 'none of the ' . count($rows) . " ski resorts we track in {$place['where']} is confirmed open today",
            default => count($today) . ' of the ' . count($rows) . " ski resorts we track in {$place['where']} " . self::openWords($reported, $dated) . ' open today'
                . ($reported && $dated ? ": {$reported} by their own lift reports and {$dated} by published dates and ski reports" : ($reported ? ', by their own lift reports' : ', by published dates and ski reports')),
        } . '.' . ($rest ? ' ' . ucfirst(ResortHub::listWords(array_values($rest))) . '.' : '');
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
            'description' => "Which ski resorts in {$place['where']} are " . ($spring ? 'still open, and until when' : 'open today') . '? Every resort we track, ' . $place['by'] . ', from their own lift reports and published dates, with today\'s lift hours.',
            'heading' => ($spring ? 'Which ski resorts are still open in ' : 'Which ski resorts are open now in ') . $place['where'] . '?',
            'summary' => $summary,
            'soon' => $soon,
            'groups' => $spring ? [['id' => 'open', 'name' => 'Open, latest to close first', 'url' => null, 'rows' => $open]] : self::byState($rows, $country, fn ($a, $b) => [self::runsToday($b), self::isOpen($b), $a['name']] <=> [self::runsToday($a), self::isOpen($a), $b['name']]),
        ];
    }

    /** "are", "should be", or both: as sure as the reports ($reported) and dates ($dated) behind them. */
    protected static function openWords(int $reported, int $dated): string
    {
        return $reported && $dated ? 'are or should be' : ($dated ? 'should be' : ($reported === 1 ? 'is' : 'are'));
    }

    protected static function pageNightSkiing(array $rows, string $country, array $place, Carbon $now): array
    {
        $none = count(array_filter(self::in(Resort::countryCodes($country)), fn ($r) => $r['noNight']));
        $late = array_filter($rows, fn ($r) => self::late($r['night']));
        return [
            'title' => "Night Skiing in {$place['title']}: " . count($rows) . ' Resorts, Nights and Hours | Can They Make Snow?',
            'description' => count($rows) . " ski resorts in {$place['where']} with night skiing: which nights each one runs and until when, {$place['by']}, with where each one says so.",
            'heading' => "Which ski resorts have night skiing in {$place['where']}?",
            'summary' => 'As of ' . $now->format('M j, Y') . ', ' . count($rows) . " ski resorts we track in {$place['where']} have night skiing" . ($late ? ', and ' . count($late) . ' of them ' . (count($late) === 1 ? 'stays' : 'stay') . ' open until 10 PM or later on some nights' : '') . '.'
                . ($none ? " {$none} more " . ($none === 1 ? 'lists' : 'list') . " none. We haven't found an answer for the rest." : ''),
            'groups' => self::byState($rows, $country),
        ];
    }

    /** Nights that run to 10 PM or later: "until 10:30 PM", "until midnight", "until 1 AM". */
    protected static function late(string $night): bool
    {
        return (bool) preg_match('/until (1[01](:\d\d)? PM|midnight|\d+(:\d\d)? AM)/', $night);
    }

    protected static function pageSkiByTrain(array $rows, string $country, array $place, Carbon $now): array
    {
        $by = array_fill_keys(array_keys(self::WAYS), []);
        foreach ($rows as $r) {
            $by[$r['train'] ?? 'bus'][] = $r;
        }
        $n = array_map('count', $by);
        $say = fn (array $words) => ResortHub::listWords(array_values(array_filter(array_map(fn ($k) => $n[$k] ? self::number($n[$k]) . ' ' . $words[$k][$n[$k] === 1 ? 0 : 1] : null, array_keys($words)))));
        return [
            'title' => "Ski Resorts by Train in {$place['title']}, and by Bus | Can They Make Snow?",
            'description' => "How to ski in {$place['where']} without a car: " . $say(['resort' => ['resort with a train to the village or the lifts', 'resorts with a train to the village or the lifts'], 'near' => ['by train and then bus', 'by train and then bus'], 'taxi' => ['by train and then taxi', 'by train and then taxi'], 'bus' => ['by bus', 'by bus']]) . '.',
            'heading' => "Which ski resorts in {$place['where']} can you reach by train?",
            'summary' => 'As of ' . $now->format('M j, Y') . ', we have the way there without a car for ' . count($rows) . " ski resorts in {$place['where']}. "
                . ucfirst($say(['resort' => ['has a train to the village or the lifts', 'have a train to the village or the lifts'], 'near' => ['takes a train and then a bus or shuttle', 'take a train and then a bus or shuttle'], 'taxi' => ['takes a train and then a taxi', 'take a train and then a taxi'], 'bus' => ['has a bus or shuttle', 'have a bus or shuttle']])) . '.',
            'groups' => array_values(array_filter(array_map(fn ($k) => ['id' => $k, 'name' => self::WAYS[$k], 'url' => null, 'rows' => $by[$k]], array_keys(self::WAYS)), fn ($g) => $g['rows'])),
        ];
    }

    /** The ways there without a car (GettingThere's 'train'), best first. */
    const WAYS = ['resort' => 'Train to the resort', 'near' => 'Train, then a bus or shuttle', 'taxi' => 'Train, then a taxi', 'bus' => 'Bus or shuttle'];

        protected static function pageMostSnowmaking(array $rows, string $country, array $place, Carbon $now): array
    {
        $none = array_values(array_filter($rows, fn ($r) => $r['none']));
        $cover = array_values(array_filter($rows, fn ($r) => $r['pct'] !== null && !$r['none']));
        usort($cover, fn ($a, $b) => [$b['pct'], $b['guns'] ?? 0, $a['name']] <=> [$a['pct'], $a['guns'] ?? 0, $b['name']]);
        $guns = array_values(array_filter($rows, fn ($r) => $r['guns'] && !$r['whole']));
        usort($guns, fn ($a, $b) => [$b['guns'], $a['name']] <=> [$a['guns'], $b['name']]);
        $guns = array_slice($guns, 0, 25); // (the heading says "the top 25")
        $full = count(array_filter($cover, fn ($r) => $r['pct'] >= 100));
        // ("Every trail" is for the ones that say trails.)
        $top = $guns[0] ?? null;
        return [
            'where' => 'the world',
            'title' => 'Ski Resorts With the Most Snowmaking: Coverage and Snow Guns | Can They Make Snow?',
            'description' => "{$full} ski resorts publish snowmaking on all of their terrain or trails." . ($top ? " {$top['name']} has the most snow guns we've found, " . number_format($top['guns']) . '.' : '') . ' Published snowmaking coverage and snow guns, resort by resort, and the ones we know make no snow at all.',
            'heading' => 'Which ski resorts have the most snowmaking?',
            'summary' => 'As of ' . $now->format('M j, Y') . ', ' . count($cover) . " ski resorts we track publish how much of their terrain or trails snowmaking covers, and {$full} of them cover all of it."
                . ($top ? " {$top['name']} has the most snow guns we've found: " . number_format($top['guns']) . '.' : '') . ($none ? ' ' . count($none) . ' ski resorts that we know of make no snow at all.' : ''),
            'groups' => array_values(array_filter([
                ['id' => 'snow-guns', 'name' => 'Most snow guns', 'url' => null, 'rows' => $guns, 'show' => 'guns', 'count' => 'the top ' . count($guns)],
                ['id' => 'coverage', 'name' => 'Share of terrain or trails covered', 'url' => null, 'rows' => $cover, 'show' => 'cover'],
                ['id' => 'no-snowmaking', 'name' => 'No snowmaking: natural snow only', 'url' => null, 'rows' => $none, 'show' => 'none'],
            ], fn ($g) => $g['rows'])),
        ];
    }

    protected static function pageOvernightParking(array $rows, string $country, array $place, Carbon $now): array
    {
        $rows = self::byPlace($rows);
        $lot = fn (string ...$answers) => array_values(array_filter($rows, fn ($r) => in_array($r['lot']['lot'] ?? null, $answers, true)));
        [$yes, $ask, $no] = [$lot('yes'), $lot('ask', 'park'), $lot('no')];
        $camp = array_values(array_filter($rows, fn ($r) => $r['camp']));
        // The question asked most, and the answer people get wrong: an ordinary car.
        $inCar = array_values(array_filter($yes, fn ($r) => ($r['lot']['car'] ?? null) === true));
        $inRv = array_values(array_filter($yes, fn ($r) => ($r['lot']['car'] ?? null) !== true));
        $car = count($inCar);
        $silent = count(array_filter(self::in(Resort::countryCodes($country)), fn ($r) => !$r['lot']));
        return [
            'title' => 'Ski Resorts Where You Can Sleep in the Parking Lot: ' . count($yes) . ' in the US and Canada | Can They Make Snow?',
            'description' => count($yes) . " ski resorts in {$place['where']} that let you stay overnight in the lot, in an RV, a camper van or a car: cost, nights, booking and toilets. And the " . count($no) . ' that say no.',
            'heading' => 'Which ski resorts let you sleep in the parking lot?',
            'summary' => 'As of ' . $now->format('M j, Y') . ', ' . count($yes) . (count($yes) === 1 ? " ski resort we track in {$place['where']} says you can stay overnight in its parking lots. " : " ski resorts we track in {$place['where']} say you can stay overnight in their parking lots. ")
                . ($car ? ucfirst(self::number($car)) . ' of them ' . ($car === 1 ? 'says' : 'say') . ' that includes sleeping in an ordinary car; the rest name only RVs or camper vans. ' : 'They name RVs or camper vans, not ordinary cars. ')
                . ($ask ? ucfirst(self::number(count($ask))) . ' more ' . (count($ask) === 1 ? 'wants' : 'want') . " you to ask first, or don't say you may sleep there. " : '') . ucfirst(self::number(count($no))) . ' ' . (count($no) === 1 ? 'says' : 'say') . ' no.' . ($silent ? " We don't have a rule we're sure of for {$silent} more, so ask them first." : ''),
            'groups' => array_values(array_filter([
                ['id' => 'in-a-car', 'name' => 'You can sleep in an ordinary car', 'url' => null, 'rows' => $inCar, 'show' => 'lot'],
                ['id' => 'in-an-rv', 'name' => 'You can sleep in an RV or camper van', 'url' => null, 'rows' => $inRv, 'show' => 'lot'],
                ['id' => 'ask-first', 'name' => 'Ask first', 'url' => null, 'rows' => $ask, 'show' => 'says'],
                ['id' => 'winter-camping', 'name' => 'A winter campground there or nearby', 'url' => null, 'rows' => $camp, 'show' => 'camp'],
                ['id' => 'not-allowed', 'name' => 'They say no', 'url' => null, 'rows' => $no, 'show' => 'says'],
            ], fn ($g) => $g['rows'])),
        ];
    }

    protected static function pageUphillSkiing(array $rows, string $country, array $place, Carbon $now): array
    {
        $rows = self::byPlace($rows);
        $by = fn (string $answer) => array_values(array_filter($rows, fn ($r) => $r['skin']['allowed'] === $answer));
        $no = $by('no');
        $allowed = array_values(array_filter($rows, fn ($r) => $r['skin']['allowed'] !== 'no'));
        $ask = count(array_filter($allowed, fn ($r) => $r['skin']['allowed'] === 'ask'));
        $paused = count(array_filter($allowed, fn ($r) => !empty($r['skin']['paused'])));
        // What the numbers say: allowed today by the policy, not by permission alone and not suspended.
        $open = array_filter($allowed, fn ($r) => $r['skin']['allowed'] !== 'ask' && empty($r['skin']['paused']));
        $ok = count($open);
        $pass = count(array_filter($open, fn ($r) => ($r['skin']['pass'] ?? null) === true));
        $silent = count(array_filter(self::in(Resort::countryCodes($country)), fn ($r) => !$r['skin']));
        return [
            'title' => "Uphill Skiing at Ski Resorts: {$ok} That Allow It, Passes and Hours | Can They Make Snow?",
            'description' => "Which ski resorts in {$place['where']} let you skin up: {$ok} that allow it, whether you need an uphill pass, what it costs and when. And the " . count($no) . " that don't.",
            'heading' => 'Which ski resorts allow uphill skiing?',
            'summary' => 'As of ' . $now->format('M j, Y') . ", {$ok} ski " . ($ok === 1 ? 'resort' : 'resorts') . " we track in {$place['where']} " . ($ok === 1 ? 'has' : 'have') . " a policy that allows uphill skiing, and " . self::number($pass) . ' of them ' . ($pass === 1 ? 'asks' : 'ask') . ' for a pass or ticket. ' . ($paused ? ucfirst(self::number($paused)) . ' more had suspended it when we checked. ' : '') . ($ask ? ucfirst(self::number($ask)) . ' more ' . ($ask === 1 ? 'allows' : 'allow') . ' it only with permission. ' : '')
                . ucfirst(self::number(count($no))) . " " . (count($no) === 1 ? "doesn't" : "don't") . ' allow it.' . ($silent ? " We don't have a policy we're sure of for {$silent} more, so ask them first." : '') . ' Routes close without notice, so check with the resort before every trip.',
            // (Nearly every policy that allows it has limits, so by state, not by answer.)
            'groups' => [...array_map(fn ($g) => $g + ['show' => 'skin'], self::byState($allowed, $country)),
                ...($no ? [['id' => 'not-allowed', 'name' => 'Not allowed', 'url' => null, 'rows' => $no, 'show' => 'no-skin', 'country' => 'no', 'countryName' => "They don't allow it"]] : [])],
        ];
    }

    /** By state (US first), then name, for lists grouped by their answer. */
    protected static function byPlace(array $rows): array
    {
        $key = fn ($r) => [Resort::countryRank(Resort::countryOf($r['state'])), Resort::SUBDIVISION_NAMES[$r['state']] ?? $r['state'], $r['name']];
        usort($rows, fn ($a, $b) => $key($a) <=> $key($b));
        return $rows;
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
        $one = $rows[0];
        $soon = fn ($r) => $r['opens'] && $r['opens'] > $r['date'];
        $more = fn (string $topic, string $name) => self::link($topic, $codes[0], $name);
        $out = [];

        $known = array_filter($rows, fn ($r) => $r['kind'] !== null);
        if ($known) {
            $of = fn (callable $test) => array_filter($rows, $test);
            $today = $of([self::class, 'runsToday']);
            [$reported, $dated] = [array_filter($today, [self::class, 'reported']), array_filter($today, fn ($r) => !self::reported($r))];
            $say = array_filter([
                'By their own lift reports' => self::names($reported),
                'By published dates and ski reports' => self::names($dated),
                'In season, but not running today' => self::names($of(fn ($r) => $r['kind'] === 'shut')),
                'No lifts running at their last report' => self::names($of(fn ($r) => $r['kind'] === 'idle')),
                'May open for the holidays, so check first' => self::names($of(fn ($r) => $r['kind'] === 'maybe')),
                'Not open yet' => self::names($of(fn ($r) => $r['kind'] === 'not-yet' && $r['word'] !== 'Closed for now'), fn ($r) => $soon($r) ? Carbon::parse($r['opens'])->format('M j') : null),
                'Closed for now' => self::names($of(fn ($r) => $r['word'] === 'Closed for now')),
                'Closed for the season' => self::names($of(fn ($r) => $r['kind'] === 'closed' && $r['word'] !== self::IDLE_YEAR)),
                'Not running this winter' => self::names($of(fn ($r) => $r['word'] === self::IDLE_YEAR)),
                "We can't confirm" => self::names($of(fn ($r) => $r['kind'] === null || $r['kind'] === 'unsure')),
            ]);
            $words = self::openWords(count($reported), count($dated));
            $lead = "As of {$asOf}, " . match (true) {
                $n === 1 => "{$one['name']}, the one ski resort we track in {$where}, " . match ($one['word'] === 'Closed for now' ? 'paused' : $one['kind']) {
                    'running', 'open' => "{$words} open" . ($reported ? ', by its own lift report' : ', by its published dates or a ski report'),
                    'shut' => "is in season but isn't running today",
                    'idle' => 'is in season but showed no lifts running at its last report',
                    'maybe' => 'may be open for the holidays, so check first',
                    'paused' => 'is closed for now',
                    'not-yet' => $soon($one) ? 'plans to open on ' . Carbon::parse($one['opens'])->format('M j, Y') : "hasn't opened yet",
                    'closed' => $one['word'] === self::IDLE_YEAR ? "isn't running this winter" : 'is closed for the season',
                    default => "may or may not be open: we can't confirm it",
                },
                count($today) === $n => ($n === 2 ? 'both' : "all {$n}") . " ski resorts we track in {$where} {$words} open",
                !$today => ($n === 2 ? 'neither of the two' : "none of the {$n}") . " ski resorts we track in {$where} is confirmed open today",
                default => count($today) . " of the {$n} ski resorts we track in {$where} {$words} open",
            } . '.';
            $out[] = ['q' => "What ski resorts are open in {$where} right now?", 'a' => $lead . ($n > 1 ? ' ' . implode(' ', array_map(fn ($k, $v) => "{$k}: {$v}.", array_keys($say), $say)) : ''), 'more' => $more('open-now', 'Every resort open now in {place}')];
        }

        $night = array_values(array_filter($rows, fn ($r) => $r['night']));
        if ($night) {
            $m = count($night);
            $few = $m <= 6;
            $checked = array_filter(array_column($night, 'nightChecked'));
            $days = $checked ? array_map(fn ($d) => Carbon::parse($d), array_unique([min($checked), max($checked)])) : [];
            // Only the ones we found: the rest may well run nights.
            $silent = array_filter($rows, fn ($r) => !$r['night'] && !$r['noNight']);
            $which = fn ($r) => preg_replace_callback('/^(Nightly|Nights|Select|Not|Off|Over|If)\b/', fn ($m) => lcfirst($m[0]), str_replace([': ', '. Planned'], [' ', '; planned'], $r['night']));
            $out[] = ['q' => "Which ski resorts in {$where} have night skiing?", 'a' => ($m === 1 ? "In {$where}, {$night[0]['name']} has night skiing: " . $which($night[0])
                    : ($m === $n ? ($n === 2 ? 'Both' : "All {$n}") : ucfirst(self::number($m))) . " ski resorts we track in {$where} have night skiing: " . self::names($night, $few ? $which : null, $few ? 6 : 12)) . '.'
                . ($silent ? " We haven't found an answer for " . self::names($silent, null, 4) . '.' : '')
                . ($days ? ' (Checked ' . (count($days) === 1 ? $days[0]->format('M j, Y') : $days[0]->format('M j') . ' to ' . $days[1]->format('M j, Y')) . '.)' : ''), 'more' => $more('night-skiing', 'Night skiing across {place}')];
        }

        $closing = array_values(array_filter($rows, fn ($r) => $r['closes'] && $r['closes'] >= $r['date'] && (self::isOpen($r) || $r['kind'] === 'not-yet')));
        if (count($closing) >= 2) {
            usort($closing, fn ($a, $b) => [$b['closes'], $a['name']] <=> [$a['closes'], $b['name']]);
            $on = fn (string $day) => array_values(array_filter($closing, fn ($r) => $r['closes'] === $day));
            $last = $on($closing[0]['closes']);
            // (Everyone who closes on the next day down, so no tie is cut in two.)
            $next = isset($closing[count($last)]) ? $on($closing[count($last)]['closes']) : [];
            $to = fn (array $r) => Carbon::parse($r[0]['closes'])->format('M j, Y');
            $out[] = ['q' => "Which ski resorts in {$where} stay open latest?", 'a' => 'By the closing days and lift hours that ' . (count($closing) === $n ? '' : self::number(count($closing)) . ' of ') . "the {$n} ski resorts we track in {$where} have posted, " . self::names($last) . (count($last) === 1 ? ' runs' : ' run') . " latest, to {$to($last)}."
                . ($next ? ' Then ' . self::names($next) . ", to {$to($next)}." : '') . ' Dates can move with the snow.', 'more' => null];
        }

        $by = array_filter(array_map(fn ($k) => array_filter($rows, fn ($r) => $r['way'] && ($r['train'] ?? 'bus') === $k), array_combine(array_keys(self::WAYS), array_keys(self::WAYS))));
        if ($by) {
            $m = array_sum(array_map('count', $by));
            $names = ['resort' => 'Train to the village or the lifts'] + self::WAYS;
            $out[] = ['q' => "Can you ski in {$where} without a car?", 'a' => "Yes, at " . self::number($m) . ($m === 1 ? ' ski resort' : ' ski resorts') . " we've found in {$where}. " . implode(' ', array_map(fn ($k, $v) => "{$names[$k]}: " . self::names($v) . '.', array_keys($by), $by)), 'more' => $more('ski-by-train', 'How to get to each one')];
        }

        $cover = array_values(array_filter($rows, fn ($r) => $r['pct'] !== null && !$r['none']));
        if (count($cover) >= 2) {
            usort($cover, fn ($a, $b) => [$b['pct'], $b['guns'] ?? 0, $a['name']] <=> [$a['pct'], $a['guns'] ?? 0, $b['name']]);
            // Everyone that covers all of it ties for first.
            $full = array_values(array_filter($cover, fn ($r) => $r['pct'] >= 100));
            $rest = array_slice($cover, count($full));
            $lead = ($n === count($cover) ? "Of the {$n}" : 'Of the ' . self::number(count($cover))) . " ski resorts in {$where} that publish how much of their terrain or trails snowmaking covers, ";
            $out[] = ['q' => "Which ski resorts in {$where} have the most snowmaking?", 'a' => $full
                ? $lead . self::names($full, null, 8, true) . (count($full) === 1 ? ' covers' : ' cover') . ' all of it.' . ($rest && count($full) < 8 ? ' Next: ' . self::names($rest, fn ($r) => "{$r['pct']}%", 4, true) . '.' : '')
                : $lead . 'the most is at ' . self::names($rest, fn ($r) => "{$r['pct']}%", 4, true) . '.', 'more' => $more('most-snowmaking', 'The most snowmaking anywhere')];
        }

        $lot = fn (string ...$answers) => array_values(array_filter($rows, fn ($r) => in_array($r['lot']['lot'] ?? null, $answers, true)));
        [$yes, $ask, $no] = [$lot('yes'), $lot('ask', 'park'), $lot('no')];
        $camp = array_values(array_filter($rows, fn ($r) => $r['camp']));
        if ($yes || $ask || $no || $camp) {
            $as = [];
            foreach ($yes as $r) {
                $as[SkiCulture::who($r['lot'])][] = $r;
            }
            $silent = count(array_filter($rows, fn ($r) => !$r['lot']));
            $out[] = ['q' => "Which ski resorts in {$where} let you sleep in the parking lot?", 'a' => implode(' ', array_filter([
                $yes ? 'By their own rules: ' . lcfirst(implode(' ', array_map(fn ($who, $r) => 'In ' . $who . ', ' . self::names($r) . '.', array_keys($as), $as))) : "None that we've found.",
                $yes && !array_filter($yes, fn ($r) => ($r['lot']['car'] ?? null) === true) ? 'Ask first about an ordinary car.' : null,
                $ask ? 'Ask first at ' . self::names($ask) . '.' : null,
                $no ? self::names($no) . (count($no) === 1 ? ' says' : ' say') . ' no.' : null,
                $camp ? 'There ' . (count($camp) === 1 ? 'is a winter campground' : 'are winter campgrounds') . ' at or near ' . self::names($camp) . '.' : null,
                $silent ? "We don't have a rule we're sure of for " . ($silent === $n ? ($n === 1 ? 'it' : 'any of them') : ($silent === 1 ? 'one other' : self::number($silent) . ' others')) . ', so ask first.' : null,
            ])), 'more' => $more('overnight-parking', 'Costs, nights and booking at each one')];
        }
        return $out;
    }

    /** Open by its own lift report, not by dates. */
    protected static function reported(array $r): bool
    {
        return in_array($r['kind'], ['running', 'idle'], true) || $r['basis'] === 'feed';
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
        // (A name with a comma in it reads as two: "Bromont, montagne d'expériences".)
        $names = array_map(fn ($r) => str_replace(', ', ' ', $r['name']) . ($note && ($w = $note($r)) ? " ({$w})" : ''), array_slice($rows, 0, $cut));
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
