<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

/**
 * The resort hub (docs/resort-hub/plan.md): matching our resorts to the same
 * place in outside sources (OpenSkiMap ski areas, Wikidata), the facts we
 * keep from them, and the geometry helpers for the terrain map.
 *
 * OpenSkiMap (openskimap.org) is built on OpenStreetMap: © OpenStreetMap
 * contributors, ODbL. Wikidata is CC0.
 */
class ResortHub
{
    /** OpenSkiMap's published data, one GeoJSON feature per line. */
    const OPENSKIMAP = 'https://tiles.openskimap.org/geojson/';
    /** A line of those files that's in a country we cover (checked before reading it as JSON: the files are huge). */
    const OPENSKIMAP_OURS = '/"iso3166_1Alpha2":"(US|CA|JP|AU|NZ|AT|CH|FR|IT)"/';

    /** How far (km) a ski area may be from a resort's base or summit to be the same place. */
    const MATCH_KM = 3.0;

    const M_PER_FT = 0.3048;

    /** Words that don't tell resorts apart ("Killington Resort" = "Killington"). */
    const FILLER = ['the', 'ski', 'area', 'areas', 'resort', 'resorts', 'mountain', 'mountains', 'mt', 'mount', 'and', 'at', 'of', 'snow', 'valley', 'club', 'hill', 'center', 'centre', 'bowl', 'basin', 'peak', 'station', 'de', 'du', 'la', 'le', 'ski-area'];

    /** Lowercase words without accents or filler. */
    public static function nameWords(string $name): array
    {
        $ascii = strtolower(\Normalizer::normalize($name, \Normalizer::FORM_D) ?: $name);
        $ascii = preg_replace('/[\x{0300}-\x{036f}]/u', '', $ascii);
        $words = preg_split('/[^a-z0-9]+/', $ascii, -1, PREG_SPLIT_NO_EMPTY);
        return array_values(array_diff($words, self::FILLER));
    }

    /** 0..1: how many of the shorter name's words the other shares. */
    public static function nameSimilarity(string $a, string $b): float
    {
        $wa = array_unique(self::nameWords($a));
        $wb = array_unique(self::nameWords($b));
        if (!$wa || !$wb) {
            return 0.0;
        }
        return count(array_intersect($wa, $wb)) / min(count($wa), count($wb));
    }

    /**
     * What's been settled by hand for a resort (data/resort-ids.json): 'website' (a link, or false
     * when it has none of its own any more) and 'opened' (the year, where Wikidata's is wrong).
     */
    public static function overrides(?string $slug): array
    {
        static $all = null;
        $all ??= json_decode((string) @file_get_contents(dirname(__DIR__) . '/data/resort-ids.json'), true) ?: [];
        return array_intersect_key($all[$slug ?? ''] ?? [], ['website' => 1, 'opened' => 1]);
    }

    /**
     * Official-website links come from OpenStreetMap and Wikidata, which anyone can edit. A new
     * link on the same site replaces the old one; one on a different site waits (the old one stays)
     * until it's approved with a "website" override in data/resort-ids.json; an override of false
     * means none of its links are its own any more (the domain lapsed). Returns [url, held].
     */
    public static function reviewWebsite(?string $old, ?string $new, string|false|null $approved = null): array
    {
        if ($approved === false) {
            return [null, false];
        }
        if ($approved) {
            return [$approved, false];
        }
        $host = fn (?string $url) => $url ? preg_replace('/^www\./', '', strtolower((string) parse_url($url, PHP_URL_HOST))) : null;
        if (!$new || !$old || $host($old) === $host($new)) {
            return [$new ?? $old, false];
        }
        return [$old, true];
    }

    /** Great-circle distance in km. */
    public static function km(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $r = 6371.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLon = deg2rad($lon2 - $lon1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon / 2) ** 2;
        return 2 * $r * asin(min(1, sqrt($a)));
    }

    /** Is a point inside a GeoJSON polygon ring ([[lon, lat], ...])? */
    public static function inRing(float $lat, float $lon, array $ring): bool
    {
        $inside = false;
        $n = count($ring);
        for ($i = 0, $j = $n - 1; $i < $n; $j = $i++) {
            [$xi, $yi] = $ring[$i];
            [$xj, $yj] = $ring[$j];
            if ((($yi > $lat) !== ($yj > $lat)) && ($lon < ($xj - $xi) * ($lat - $yi) / (($yj - $yi) ?: 1e-12) + $xi)) {
                $inside = !$inside;
            }
        }
        return $inside;
    }

    /**
     * A ski area's shape for matching: its outer rings (polygons) and points
     * to measure distance to (the point itself, or the rings' vertices).
     */
    public static function shape(array $geometry): array
    {
        $rings = match ($geometry['type'] ?? '') {
            'Polygon' => [$geometry['coordinates'][0] ?? []],
            'MultiPolygon' => array_map(fn ($p) => $p[0] ?? [], $geometry['coordinates'] ?? []),
            default => [],
        };
        $points = $rings ? array_merge(...$rings) : (($geometry['type'] ?? '') === 'Point' ? [$geometry['coordinates']] : []);
        return ['rings' => $rings, 'points' => $points];
    }

    /** km from a point to a ski area's shape (0 inside it). */
    public static function distanceTo(float $lat, float $lon, array $shape): float
    {
        foreach ($shape['rings'] as $ring) {
            if (count($ring) > 2 && self::inRing($lat, $lon, $ring)) {
                return 0.0;
            }
        }
        $best = INF;
        foreach ($shape['points'] as $p) {
            $best = min($best, self::km($lat, $lon, (float) $p[1], (float) $p[0]));
        }
        return $best;
    }

    /**
     * The best ski area for a resort among candidates ([id, name, shape]),
     * or null: within MATCH_KM of its base or summit; a shared name wins over
     * a closer area with another name, and an area that contains the resort
     * wins when names don't decide.
     */
    public static function pick(array $resort, array $candidates): ?array
    {
        $best = null;
        $bestScore = -INF;
        foreach ($candidates as $c) {
            $d = self::distanceTo((float) $resort['lat'], (float) $resort['lon'], $c['shape']);
            if (!empty($resort['summit_lat'])) {
                $d = min($d, self::distanceTo((float) $resort['summit_lat'], (float) $resort['summit_lon'], $c['shape']));
            }
            if ($d > self::MATCH_KM) {
                continue;
            }
            $similar = self::nameSimilarity($resort['name'], (string) $c['name']);
            // Names count most; then being inside; then closeness.
            $score = $similar * 10 + ($d === 0.0 ? 3 : 0) - $d;
            if ($score > $bestScore) {
                $best = $c + ['km' => round($d, 2), 'similarity' => round($similar, 2)];
                $bestScore = $score;
            }
        }
        // Far-ish and differently named: more likely a neighbour than the same place.
        if ($best && $best['similarity'] < 0.5 && $best['km'] > 1.0) {
            return null;
        }
        return $best;
    }

    /**
     * What we keep from an OpenSkiMap ski area: IDs in other sources and the
     * run and lift statistics (counts, km, top and bottom in feet).
     */
    public static function skiAreaFacts(array $properties): array
    {
        $ids = ['openskimap' => $properties['id'] ?? null];
        foreach ($properties['sources'] ?? [] as $source) {
            if (($source['type'] ?? '') === 'skimap.org') {
                $ids['skimap'] = (string) $source['id'];
            } elseif (($source['type'] ?? '') === 'openstreetmap') {
                $ids['osm'] = (string) $source['id'];
            }
        }
        if (!empty($properties['wikidataID'])) {
            $ids['wikidata'] = (string) $properties['wikidataID'];
        }
        $stats = $properties['statistics'] ?? [];
        $runs = $kmBy = [];
        foreach (($stats['runs']['byActivity']['downhill']['byDifficulty'] ?? []) as $difficulty => $s) {
            $runs[$difficulty] = (int) ($s['count'] ?? 0);
            $kmBy[$difficulty] = round((float) ($s['lengthInKm'] ?? 0), 2);
        }
        $lifts = [];
        foreach (($stats['lifts']['byType'] ?? []) as $type => $s) {
            $lifts[$type] = (int) ($s['count'] ?? 0);
        }
        $runKm = array_sum($kmBy);
        $top = $stats['maxElevation'] ?? null;
        $bottom = $stats['minElevation'] ?? null;
        return [
            'ids' => array_filter($ids),
            'website' => $properties['websites'][0] ?? null,
            'stats' => array_filter([
                'runs' => $runs ?: null,
                'runCount' => array_sum($runs) ?: null,
                'runKm' => $runKm ? round($runKm, 1) : null,
                'kmBy' => $runKm ? $kmBy : null,
                'lifts' => $lifts ?: null,
                'liftCount' => array_sum($lifts) ?: null,
                'topFt' => $top !== null ? (int) round($top / self::M_PER_FT) : null,
                'bottomFt' => $bottom !== null ? (int) round($bottom / self::M_PER_FT) : null,
            ], fn ($v) => $v !== null),
        ];
    }

    /**
     * Two areas' stats as one, for a resort mapped as several (Shiga Kogen's 18, Palisades Tahoe's
     * two): counts and lengths added, the highest top and the lowest bottom.
     */
    public static function mergeStats(array $a, array $b): array
    {
        $add = function (string $key) use ($a, $b) {
            $out = $a[$key] ?? [];
            foreach ($b[$key] ?? [] as $k => $n) {
                $out[$k] = ($out[$k] ?? 0) + $n;
            }
            return $out ?: null;
        };
        $of = fn (string $key, callable $f) => ($v = array_filter([$a[$key] ?? null, $b[$key] ?? null], fn ($x) => $x !== null)) ? $f($v) : null;
        return array_filter([
            'runs' => $add('runs'), 'runCount' => $of('runCount', 'array_sum'), 'runKm' => $of('runKm', fn ($v) => round(array_sum($v), 1)),
            'kmBy' => $add('kmBy'), 'lifts' => $add('lifts'), 'liftCount' => $of('liftCount', 'array_sum'), 'topFt' => $of('topFt', 'max'), 'bottomFt' => $of('bottomFt', 'min'),
        ], fn ($v) => $v !== null);
    }

    /** Lift types, as people say them. */
    const LIFT_GROUPS = [
        'chair_lift' => 'chairlift',
        'gondola' => 'gondola', 'cable_car' => 'aerial tram', 'mixed_lift' => 'chondola', 'funicular' => 'funicular',
        'drag_lift' => 'surface lift', 't-bar' => 'surface lift', 'j-bar' => 'surface lift', 'platter' => 'surface lift',
        'rope_tow' => 'surface lift', 'magic_carpet' => 'surface lift',
    ];

    /** Trail ratings in order, with their names and the symbol on trail maps. */
    const RATINGS = [
        'easy' => ['Beginner', '●'],
        'intermediate' => ['Intermediate', '■'],
        'advanced' => ['Advanced', '◆'],
        'expert' => ['Expert', '◆◆'],
        'freeride' => ['Freeride', '▲'],
    ];

    /** The same in the Alps, where runs go by colour (Terrain::ALPINE_DIFFICULTY). */
    const ALPINE_RATINGS = [
        'green' => ['Beginner (green)', '●'],
        'blue' => ['Easy (blue)', '●'],
        'red' => ['Intermediate (red)', '●'],
        'black' => ['Difficult (black)', '●'],
        'freeride' => ['Freeride', '▲'],
    ];

    /** OpenSkiMap's difficulties as our ratings. */
    const RATING_OF = ['novice' => 'easy', 'easy' => 'easy', 'intermediate' => 'intermediate', 'advanced' => 'advanced', 'expert' => 'expert', 'extreme' => 'expert', 'freeride' => 'freeride'];

    /**
     * A resort's profile for its page: trails (total, miles, by rating with
     * shares for the bar), lifts (total, by type), facts from Wikidata
     * (label, value), links (label, url) and where they're from; null
     * without any. $overrides: overrides(). $alpine: runs by colour and length, not number: the
     * map has long Alpine runs in many pieces, and resorts there quote kilometres.
     */
    public static function profileFor(array $ids, array $profile, ?array $liftCensus = null, array $overrides = [], bool $alpine = false): ?array
    {
        $wd = $profile['wikidata'] ?? [];
        $stats = $profile['stats'] ?? [];
        $facts = [];
        if ($opened = $overrides['opened'] ?? $wd['opened'] ?? null) {
            $facts[] = ['Opened', (string) $opened];
        }
        $operator = $wd['operator'] ?? [];
        $owner = array_values(array_diff($wd['owner'] ?? [], $operator));
        if ($operator) {
            $facts[] = ['Operated by', implode(' and ', $operator)];
        }
        if ($owner) {
            $facts[] = ['Owned by', implode(' and ', $owner)];
        }
        $trails = null;
        if (!empty($stats['runCount'])) {
            $counts = [];
            $alpine = $alpine && !empty($stats['kmBy']);
            foreach ($alpine ? $stats['kmBy'] : $stats['runs'] ?? [] as $difficulty => $n) {
                if ($key = ($alpine ? Terrain::ALPINE_DIFFICULTY : self::RATING_OF)[$difficulty] ?? null) {
                    $counts[$key] = ($counts[$key] ?? 0) + $n;
                }
            }
            $rated = array_sum($counts);
            // In the Alps the total has runs the map gives no colour: a row of their own, so the rows add up to it.
            $unrated = $alpine ? max(0.0, (float) ($stats['runKm'] ?? 0) - $rated) : 0.0;
            if ($rated && $unrated >= 0.5) {
                $rated += $unrated;
                $counts['unrated'] = $unrated;
            }
            $byRating = [];
            foreach ($alpine ? self::ALPINE_RATINGS + ['unrated' => ['No difficulty on the map', '–']] : self::RATINGS as $key => [$label, $symbol]) {
                // (A few hundred metres of a colour says nothing at a big resort, and may be half of a small one.)
                if (!empty($counts[$key]) && (!$alpine || $counts[$key] >= 0.5 || $counts[$key] / $rated >= 0.01)) {
                    $byRating[] = ['key' => $key, 'label' => $label, 'symbol' => $symbol, 'n' => $counts[$key], 'share' => (int) round($counts[$key] / $rated * 100)]
                        + ($alpine ? ['miles' => $counts[$key] * 0.621371] : []);
                }
            }
            $trails = ['total' => (int) $stats['runCount'], 'byLength' => $alpine, 'miles' => !empty($stats['runKm']) ? round($stats['runKm'] * 0.621371, 2) : null, 'byRating' => $byRating];
        }
        $lifts = null;
        if ($liftCensus) {
            // Counted from the lifts on the terrain map: stages merged, types named exactly (LiftCensus).
            $lifts = $liftCensus;
        } elseif (!empty($stats['liftCount'])) {
            $groups = [];
            foreach ($stats['lifts'] ?? [] as $type => $n) {
                $word = self::LIFT_GROUPS[$type] ?? 'other lift';
                $groups[$word] = ($groups[$word] ?? 0) + (int) $n;
            }
            arsort($groups);
            $icons = ['chairlift' => 'chair', 'gondola' => 'gondola', 'aerial tram' => 'tram', 'chondola' => 'gondola', 'funicular' => 'funicular', 'surface lift' => 'surface', 'other lift' => 'other'];
            $lifts = ['total' => (int) $stats['liftCount'], 'byType' => array_map(fn ($w, $n) => ['key' => $icons[$w] ?? 'other', 'label' => $w . ($n === 1 ? '' : 's'), 'n' => $n], array_keys($groups), $groups)];
        }
        $links = [];
        // Approved by hand first: it's right even before the next import.
        $approved = $overrides['website'] ?? null;
        $website = $approved === false ? null : ($approved ?: ($wd['website'] ?? $profile['website'] ?? null));
        if ($website && preg_match('#^https?://#', $website)) {
            $links[] = ['Official website', $website];
        }
        if (!empty($ids['skimap'])) {
            $links[] = ['Trail maps through the years', 'https://skimap.org/skiareas/view/' . rawurlencode($ids['skimap'])];
        }
        if (!empty($wd['wikipedia']) && preg_match('#^https://#', $wd['wikipedia'])) {
            $links[] = ['Wikipedia', $wd['wikipedia']];
        }
        if (!$facts && !$links && !$trails && !$lifts) {
            return null;
        }
        $sources = array_filter([
            !empty($profile['skiArea']) ? 'OpenStreetMap (via OpenSkiMap)' : null,
            $wd && count($wd) > 2 ? 'Wikidata' : null,
            !empty($ids['skimap']) ? 'Skimap.org' : null,
        ]);
        $checked = max(array_filter([$profile['skiArea']['checked'] ?? null, $wd['checked'] ?? null]) ?: [null]);
        return [
            'trails' => $trails,
            'lifts' => $lifts,
            'facts' => $facts,
            'links' => $links,
            'sources' => $sources ? self::listWords(array_values($sources)) : null,
            'checked' => $checked,
        ];
    }

    /** "A", "A and B", "A, B and C". */
    public static function listWords(array $words, string $and = 'and'): string
    {
        return count($words) > 1 ? implode(', ', array_slice($words, 0, -1)) . " {$and} " . end($words) : (string) ($words[0] ?? '');
    }

    /**
     * Douglas–Peucker: drop points within $toleranceM metres of the line
     * between their neighbours. Points are [lon, lat] or [lon, lat, elevation].
     */
    public static function simplify(array $points, float $toleranceM = 5.0): array
    {
        $n = count($points);
        if ($n < 3) {
            return $points;
        }
        // Metres per degree near these points, for a flat approximation.
        $lat0 = deg2rad((float) $points[0][1]);
        $mx = 111320 * cos($lat0);
        $my = 110540;
        $keep = array_fill(0, $n, false);
        $keep[0] = $keep[$n - 1] = true;
        $stack = [[0, $n - 1]];
        while ($stack) {
            [$a, $b] = array_pop($stack);
            $ax = $points[$a][0] * $mx; $ay = $points[$a][1] * $my;
            $bx = $points[$b][0] * $mx; $by = $points[$b][1] * $my;
            $dx = $bx - $ax; $dy = $by - $ay;
            $len = sqrt($dx * $dx + $dy * $dy) ?: 1e-9;
            $far = 0.0;
            $index = null;
            for ($i = $a + 1; $i < $b; $i++) {
                $px = $points[$i][0] * $mx; $py = $points[$i][1] * $my;
                $d = abs($dy * $px - $dx * $py + $bx * $ay - $by * $ax) / $len;
                if ($d > $far) {
                    $far = $d;
                    $index = $i;
                }
            }
            if ($index !== null && $far > $toleranceM) {
                $keep[$index] = true;
                $stack[] = [$a, $index];
                $stack[] = [$index, $b];
            }
        }
        $out = [];
        foreach ($points as $i => $p) {
            if ($keep[$i]) {
                $out[] = $p;
            }
        }
        return $out;
    }

    /** A line's coordinates, simplified and rounded: [lon, lat, elevation m]. */
    public static function compactLine(array $coordinates): array
    {
        return array_map(fn ($p) => [round((float) $p[0], 5), round((float) $p[1], 5), isset($p[2]) ? (int) round((float) $p[2]) : null], self::simplify($coordinates));
    }
}
