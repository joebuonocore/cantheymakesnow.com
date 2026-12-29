<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

/**
 * Each resort's published snowmaking facts (R8): how much of the mountain
 * has snowmaking (always led by a share, labelled with what it's a share of,
 * with the area under it, so resorts can be compared), how many snow guns, where the water comes from, and one short note. Curated
 * in data/snowmaking.json from the resorts' own sites, press and news, every
 * value with its source; checked once a year (see open work). Resorts that
 * publish nothing have no entry. Resorts that say they make no snow at all
 * (natural snow only) have {"none": true} with the source that says so.
 *
 * File: {"checked": "Y-m-d", "resorts": {slug: {coveragePct, coverageOf
 * ("trails" | "terrain", or absent when the source doesn't say), acres (with
 * snowmaking), skiableAcres (the whole mountain, to work out the share when only
 * acres are published: shown as "about"),
 * guns, water, note, asOf, sources: [url]} or {none: true, note, asOf, sources}}}
 */
class SnowmakingFacts
{
    protected static ?array $data = null;

    public static function all(): array
    {
        if (self::$data === null) {
            $json = json_decode((string) @file_get_contents(dirname(__DIR__) . '/data/snowmaking.json'), true);
            self::$data = is_array($json) ? $json + ['resorts' => [], 'checked' => null] : ['resorts' => [], 'checked' => null];
        }
        return self::$data;
    }

    /** Tests: use this data instead of the file (null goes back to the file). */
    public static function use(?array $data): void
    {
        self::$data = $data === null ? null : $data + ['resorts' => [], 'checked' => null];
    }

    /** A resort's facts, ready to show, or null. */
    public static function forSlug(?string $slug): ?array
    {
        $f = self::all()['resorts'][$slug ?? ''] ?? null;
        $none = !empty($f['none']);
        if (!$f || (!$none && !array_filter(array_intersect_key($f, array_flip(['coveragePct', 'acres', 'guns', 'water']))))) {
            return null;
        }
        if ($none) {
            // No snowmaking at all: only the note, the date and the sources apply.
            $f = array_intersect_key($f, array_flip(['note', 'asOf', 'sources']));
        }
        $pct = isset($f['coveragePct']) && $f['coveragePct'] > 0 ? (int) $f['coveragePct'] : null;
        // Only what the source says: "of trails", "of terrain", or neither.
        $of = in_array($f['coverageOf'] ?? null, ['trails', 'terrain'], true) ? $f['coverageOf'] : null;
        $acres = isset($f['acres']) && $f['acres'] > 0 ? (int) $f['acres'] : null;
        $skiable = $acres && isset($f['skiableAcres']) && $f['skiableAcres'] >= $acres ? (int) $f['skiableAcres'] : null;
        // Only acres published: the share of the skiable acres, worked out.
        if ($about = $pct === null && $skiable) {
            $pct = max(1, (int) round($acres / $skiable * 100));
            $of = 'terrain';
        }
        $sources = array_values(array_map(fn ($url) => ['url' => $url, 'host' => preg_replace('/^www\./', '', (string) parse_url($url, PHP_URL_HOST))], array_filter((array) ($f['sources'] ?? []), fn ($u) => is_string($u) && preg_match('#^https?://#', $u))));
        return [
            'none' => $none,
            'pct' => $pct,
            'of' => $of,
            'about' => $about,
            'coverage' => $pct !== null ? ($about ? 'About ' : '') . ($of ? "{$pct}% of {$of}" : "{$pct}% coverage") : null,
            'acres' => $acres,
            'skiable' => $skiable,
            'guns' => isset($f['guns']) && $f['guns'] > 0 ? (int) $f['guns'] : null,
            // Shown after "Water source:", so it starts with a capital.
            'water' => isset($f['water']) && $f['water'] !== '' ? ucfirst(rtrim($f['water'], '.')) : null,
            'whole' => str_contains((string) self::area($f), 'whole') || preg_match('/^all |\btogether\b/', (string) self::area($f)) === 1,
            'note' => isset($f['note']) && $f['note'] !== '' ? ucfirst(rtrim($f['note'], '.')) : null,
            'asOf' => self::asOf($f['asOf'] ?? null),
            'sources' => $sources,
            // For the page: each website once, by its first link.
            'sites' => array_values(array_column(array_reverse($sources), null, 'host')),
            'checked' => self::all()['checked'],
        ];
    }

    /** "2026-12" as people say it: "December 2026". A season ("2024-25"), a year or words stay as they are. */
    protected static function asOf(?string $date): ?string
    {
        if (!preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', (string) $date, $m) || (int) $m[2] === ((int) $m[1] + 1) % 100) {
            return $date;
        }
        return \Carbon\Carbon::createFromFormat('!Y-m', $date)->format('F Y');
    }

    /** Whether a resort has no snowmaking at all: natural snow only, so never "yes", whatever the weather. */
    public static function natural(?string $slug): bool
    {
        return !empty(self::all()['resorts'][$slug ?? '']['none']);
    }

    /** Whether we know it makes snow: any record but a "none", with figures or only a note (forSlug() is what a page can show). */
    public static function makesSnow(?string $slug): bool
    {
        $f = self::all()['resorts'][$slug ?? ''] ?? null;
        return $f && empty($f['none']);
    }

    /** The resorts with no snowmaking at all (slugs), for the snowmaking rankings to leave out. */
    public static function naturalSlugs(): array
    {
        return array_keys(array_filter(self::all()['resorts'], fn ($f) => !empty($f['none'])));
    }

    /** What a figure is for when that isn't just the resort ("the whole Skicircus"), from its note; or null. */
    public static function area(array $f): ?string
    {
        return preg_match('/^(?:For|Figure for|The figure is for|The \d+% is for) (.+)$/s', (string) ($f['note'] ?? ''), $m) ? $m[1] : null;
    }

    /** One line for lists: "90% of trails have snowmaking", "620 acres of snowmaking", or null. */
    public static function shortLine(?string $slug): ?string
    {
        $f = self::forSlug($slug);
        if (!$f) {
            return null;
        }
        if ($f['none']) {
            return 'No snowmaking (natural snow only)';
        }
        if ($f['pct'] !== null) {
            $whole = str_contains((string) self::area($f), 'whole') || preg_match('/^all |\btogether\b/', (string) self::area($f)) === 1 ? ' (whole region)' : '';
            if (!$f['of']) {
                return "{$f['pct']}% snowmaking coverage{$whole}";
            }
            return ($f['pct'] >= 100 && !$f['about'] ? "Snowmaking on all {$f['of']}" : "{$f['coverage']} " . ($f['of'] === 'trails' ? 'have' : 'has') . ' snowmaking') . $whole;
        }
        return $f['acres'] ? Units::area($f['acres'], 'f') . ' of snowmaking' : null;
    }

    /** The FAQ answer: dated and quotable, or null. */
    public static function sentence(string $slug, string $name): ?string
    {
        $f = self::forSlug($slug);
        if (!$f) {
            return null;
        }
        if ($f['none']) {
            $host = $f['sources'][0]['host'] ?? null;
            return "No. {$name} has no snowmaking and relies on natural snow"
                . ($host ? ", according to {$host}" : '') . ($f['asOf'] ? " ({$f['asOf']})" : '') . '.'
                . ($f['note'] ? " {$f['note']}." : '')
                . ' This page still forecasts the wet-bulb temperature there, so you can compare it with resorts nearby that do make snow.';
        }
        $parts = array_filter([
            $f['pct'] !== null ? (!$f['of'] ? "{$f['pct']}% snowmaking coverage" : ($f['pct'] >= 100 ? "snowmaking on all its {$f['of']}" : 'snowmaking on ' . ($f['about'] ? 'about ' : '') . "{$f['pct']}% of its {$f['of']}")) : null,
            $f['acres'] ? Units::area($f['acres'], 'f', $f['skiable']) . ' (' . Units::area($f['acres'], 'c', $f['skiable']) . ') covered' : null,
            $f['guns'] ? number_format($f['guns']) . ' snow guns' : null,
        ]);
        $text = "Yes. {$name} " . ($parts ? 'has ' . ResortHub::listWords(array_values($parts)) : 'makes snow');
        // A figure for a whole linked area says so.
        if ($parts && ($area = self::area($f))) {
            // "The 80% is for the upper ski area", where it's one of several figures.
            $text .= '. ' . (preg_match('/^The \d+% is for /', $f['note'], $m) ? $m[0] : 'The figure is for ') . explode('. ', $area)[0];
        } elseif ($parts && preg_match('/^(The guns along|Guns on the|At )/', (string) $f['note'])) {
            $text .= '. ' . rtrim(explode('. ', $f['note'])[0], '.'); // part of the resort
        }
        $text .= '.' . ($f['water'] ? " Water source: {$f['water']}." : '');
        if ($f['asOf']) {
            $text .= " (Published figures as of {$f['asOf']}.)";
        }
        return $text . ' Whether it can make snow right now depends on the wet-bulb temperature, which this page forecasts hour by hour.';
    }
}
