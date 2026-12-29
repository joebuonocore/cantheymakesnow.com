<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * A resort's lifts counted the way skiers count them, and named as specifically as the
 * data allows ("2 gondolas, 1 aerial tram, 6 high-speed quads, 3 fixed-grip triples").
 *
 * From the lifts on the terrain map (OpenSkiMap, from OpenStreetMap; operating lifts only):
 * - the stages of one lift are one lift ("Skyeship Stage I" and "Stage II"; "Lower" and
 *   "Upper" when the two lines meet);
 * - a lift the map draws in pieces, laid end to end, is one lift (the Raschötz
 *   funicular in Val Gardena is 26 pieces); two side by side, or in a row with a gap, stay two;
 * - an unnamed aerial "lift" shorter than 150 m is a mapping leftover (a station track), and so is a
 *   gondola or tram shorter than 50 m, whatever its name;
 * - chairlifts get their seats (aerialway:occupancy) and, where OpenStreetMap or the
 *   resort's Wikipedia lift table says so, high-speed (detachable) or fixed-grip. Nothing is
 *   guessed from names: "Express" usually means detachable, but not always.
 */
class LiftCensus
{
    const ARTIFACT_M = 150;
    const MEET_M = 150;
    /** Pieces of one lift share a point; across a mid-station they can be a little apart. */
    const TOUCH_M = 2;
    const JOIN_M = 30;
    const MID_STATION_M = 50;
    const STATION_TRACK_M = 50;
    const SEATS = [1 => 'single', 2 => 'double', 3 => 'triple', 4 => 'quad', 6 => 'six-pack', 8 => 'eight-pack'];

    /** Lift types (OpenSkiMap's liftType) as people say them, in the order they're listed. */
    const KINDS = [
        'cable_car' => ['aerial tram', 'tram'],
        'gondola' => ['gondola', 'gondola'],
        'mixed_lift' => ['chondola', 'gondola'],
        'funicular' => ['funicular', 'funicular'],
        'chair_lift' => ['chairlift', 'chair'],
        't-bar' => ['T-bar', 'surface'],
        'j-bar' => ['J-bar', 'jbar'],
        'platter' => ['platter lift', 'platter'],
        'drag_lift' => ['surface lift', 'surface'],
        'rope_tow' => ['rope tow', 'rope'],
        'magic_carpet' => ['magic carpet', 'carpet'],
    ];

    /** For a resort page: the census from its terrain lifts, cached until they're re-imported. */
    public static function forResort(int $resortId, string $slug): ?array
    {
        $row = DB::table(Terrain::TABLE)->where('resort_id', $resortId)->first(['lifts', 'imported_at']);
        if (!$row) {
            return null;
        }
        return Cache::remember("ctms:lift-census:4:{$resortId}:" . md5((string) $row->imported_at . (LiftHistory::all()['checked'] ?? '')), 86400 * 7, function () use ($row, $slug) {
            return self::count(json_decode((string) $row->lifts, true) ?: [], LiftHistory::forSlug($slug)['lifts'] ?? []);
        });
    }

    /**
     * $lifts: terrain lifts (n name, t type, l line [[lon, lat, ele]], o seats, d detachable,
     * b bubble). $wiki: the resort's Wikipedia lift table rows (name, type).
     * Returns ['total', 'byType' => [['key' (icon), 'label', 'n', 'bubbles']]] or null.
     */
    public static function count(array $lifts, array $wiki = []): ?array
    {
        $kept = [];
        foreach (self::joinPieces($lifts) as $lift) {
            $type = $lift['t'] ?? null;
            if (!isset(self::KINDS[$type])) {
                continue;
            }
            $aerial = in_array(self::KINDS[$type][1], ['chair', 'gondola', 'tram'], true);
            $leftover = !empty($lift['n']) ? ($aerial && self::KINDS[$type][1] !== 'chair' ? self::STATION_TRACK_M : 0) : ($aerial ? self::ARTIFACT_M : 0);
            if ($leftover && self::length($lift['l'] ?? []) < $leftover) {
                continue;
            }
            $kept[] = $lift;
        }
        $kept = self::mergeStages($kept);
        if (!$kept) {
            return null;
        }

        $groups = [];
        foreach ($kept as $lift) {
            [$label, $key, $rank, $seats] = self::describe($lift, self::wikiType($lift['n'] ?? null, $wiki));
            $groups[$label] ??= ['key' => $key, 'label' => $label, 'n' => 0, 'bubbles' => 0, 'rank' => $rank, 'names' => [], 'unnamed' => 0, 'seats' => $seats];
            $groups[$label]['n']++;
            if (!empty($lift['n'])) {
                $groups[$label]['names'][] = $lift['n'];
            } else {
                $groups[$label]['unnamed']++;
            }
            // Bubbles only mean something on chairs (gondola cabins are closed anyway).
            $groups[$label]['bubbles'] += !empty($lift['b']) && $lift['t'] === 'chair_lift' ? 1 : 0;
        }
        usort($groups, fn ($a, $b) => [$a['rank'], $a['label']] <=> [$b['rank'], $b['label']]);
        return [
            'total' => count($kept),
            'byType' => array_map(fn ($g) => [
                'key' => $g['key'],
                'label' => $g['n'] === 1 ? $g['label'] : self::plural($g['label']),
                'n' => $g['n'],
                'bubbles' => $g['bubbles'],
                // Chairs: seats per chair (null when unknown), for the icon's width.
                'seats' => $g['seats'],
                // The lifts' names as mapped (the terrain map's labels), and how many have none.
                'names' => self::sortNames(array_values(array_unique($g['names']))),
                'unnamed' => $g['unnamed'],
            ], $groups),
        ];
    }

    /** One lift's label, icon key and sort rank. A Wikipedia type, where it names the lift, wins. */
    protected static function describe(array $lift, ?string $wiki): array
    {
        $type = $lift['t'];
        [$word, $key] = self::KINDS[$type];
        $rank = array_search($type, array_keys(self::KINDS), true) * 100;
        if ($type !== 'chair_lift') {
            // Wikipedia names the gondola kind more exactly ("pulse gondola", "chondola").
            if ($wiki && in_array($wiki, ['pulse gondola', 'chondola', 'aerial tram', 'funicular'], true)) {
                return [$wiki, $key, $rank, null];
            }
            return [$word, $key, $rank, null];
        }
        $seats = isset($lift['o']) ? (int) $lift['o'] : null;
        $speed = isset($lift['d']) ? ($lift['d'] ? 'high-speed' : 'fixed-grip') : null;
        if ($wiki) {
            if (str_starts_with($wiki, 'high-speed')) {
                $speed = 'high-speed';
            } elseif (str_starts_with($wiki, 'fixed-grip')) {
                $speed = 'fixed-grip';
            }
            foreach (self::SEATS as $n => $name) {
                if (str_contains($wiki, $name) || ($n === 6 && str_contains($wiki, ' six')) || ($n === 8 && str_contains($wiki, ' eight'))) {
                    $seats ??= $n;
                }
            }
        }
        $seatWord = self::SEATS[$seats] ?? null;
        // High-speed first, then fixed-grip, then unknown; more seats first within each.
        $rank += ($speed === 'high-speed' ? 0 : ($speed === 'fixed-grip' ? 20 : 40)) + (10 - min(9, $seats ?? 0));
        $label = match (true) {
            $speed !== null && $seatWord !== null => "{$speed} {$seatWord}",
            $speed !== null => "{$speed} chairlift",
            $seatWord !== null => "{$seatWord} chairlift",
            default => 'chairlift',
        };
        return [$label, $key, $rank, isset(self::SEATS[$seats]) ? $seats : null];
    }

    /** Natural order, so "Lift 2" comes before "Lift 10". */
    protected static function sortNames(array $names): array
    {
        natcasesort($names);
        return array_values($names);
    }

    protected static function plural(string $label): string
    {
        return $label . 's';
    }

    /**
     * Stages of one lift become one: same type and the same name once "Stage 2", "Section II"
     * and the like are taken off (always), or once "Lower"/"Upper" are (only when the lines meet).
     */
    protected static function mergeStages(array $lifts): array
    {
        $out = [];
        foreach ($lifts as $lift) {
            $name = (string) ($lift['n'] ?? '');
            $staged = self::stageless($name);
            $tiered = trim(preg_replace('/\s*[-–,]?\s*\b(lower|upper|bottom|top)\b\s*/i', ' ', $staged));
            $merged = false;
            foreach ($out as &$prev) {
                if ($name === '' || $prev['t'] !== $lift['t']) {
                    continue;
                }
                $prevName = (string) ($prev['n'] ?? '');
                $prevStaged = self::stageless($prevName);
                $prevTiered = trim(preg_replace('/\s*[-–,]?\s*\b(lower|upper|bottom|top)\b\s*/i', ' ', $prevStaged));
                $byStage = $staged !== $name && strcasecmp(trim($staged), trim($prevStaged)) === 0;
                $byTier = $tiered !== trim($staged) && strcasecmp($tiered, $prevTiered) === 0 && self::meet($prev['l'] ?? [], $lift['l'] ?? []);
                if ($byStage || $byTier) {
                    $prev['n'] = trim($byStage ? $staged : $tiered);
                    $prev['b'] = !empty($prev['b']) || !empty($lift['b']);
                    $merged = true;
                    break;
                }
            }
            unset($prev);
            if (!$merged) {
                $out[] = $lift;
            }
        }
        return $out;
    }

    /** Pieces of one lift, end to end, as one from its lowest end to its highest. */
    protected static function joinPieces(array $lifts): array
    {
        $lifts = array_values($lifts);
        // A funicular's pieces are often only partly named: one that meets a named piece is that railway too.
        do {
            $found = false;
            foreach ($lifts as $i => $lift) {
                if (($lift['t'] ?? '') !== 'funicular' || !empty($lift['n'])) {
                    continue;
                }
                foreach ($lifts as $other) {
                    if (($other['t'] ?? '') === 'funicular' && !empty($other['n']) && self::follows($lift, $other)) {
                        $lifts[$i]['n'] = $other['n'];
                        $found = true;
                        break;
                    }
                }
            }
        } while ($found);
        $groups = [];
        foreach ($lifts as $i => $lift) {
            if (count($lift['l'] ?? []) >= 2) {
                $groups[($lift['t'] ?? '') . '|' . mb_strtolower($lift['n'] ?? '')][] = $i;
            }
        }
        $drop = [];
        foreach ($groups as $members) {
            while (count($members) > 1) {
                // Everything reached from the first piece, end to end.
                $chain = [array_shift($members)];
                for ($k = 0; $k < count($chain); $k++) {
                    foreach ($members as $m => $i) {
                        if (self::follows($lifts[$chain[$k]], $lifts[$i])) {
                            $chain[] = $i;
                            unset($members[$m]);
                        }
                    }
                }
                if (count($chain) > 1) {
                    $ends = array_merge(...array_map(fn ($i) => [$lifts[$i]['l'][0], $lifts[$i]['l'][count($lifts[$i]['l']) - 1]], $chain));
                    usort($ends, fn ($a, $b) => ($a[2] ?? 0) <=> ($b[2] ?? 0));
                    $whole = array_reduce($chain, fn ($all, $i) => $all + $lifts[$i], []);
                    $lifts[$chain[0]] = ['l' => [$ends[0], end($ends)]] + $whole;
                    $drop += array_flip(array_slice($chain, 1));
                }
            }
        }
        return array_values(array_diff_key($lifts, $drop));
    }

    /**
     * Whether one piece carries on where the other ends (two of one type and one name, or both
     * unnamed). From how every touching pair on the maps lies: the pieces of one lift share the very
     * same point and go on in line; separate lifts start side by side, or leave a gap between them.
     */
    protected static function follows(array $a, array $b): bool
    {
        $type = $a['t'] ?? '';
        $named = !empty($a['n']) && !empty($b['n']);
        if ($type === 'funicular' && $named) {
            return true; // one railway, however the map cuts it up
        }
        [$p, $q] = [[$a['l'][0], $a['l'][count($a['l']) - 1]], [$b['l'][0], $b['l'][count($b['l']) - 1]]];
        [$gap, $i, $j] = min(array_map(fn ($e) => [self::metres($p[$e[0]], $q[$e[1]]), ...$e], [[0, 0], [0, 1], [1, 0], [1, 1]]));
        if ($type === 'funicular') {
            // (Or a passing loop, part-way along the other.)
            return min($gap, self::toLine($p[0], $b['l']), self::toLine($p[1], $b['l']), self::toLine($q[0], $a['l']), self::toLine($q[1], $a['l'])) <= self::JOIN_M;
        }
        $kind = self::KINDS[$type][1] ?? null;
        $touch = $gap <= self::TOUCH_M;
        // A gap (a mid-station) only in a lift with a name. Carpets and rope tows with one are two in a row.
        if (!$touch && ($gap > (in_array($kind, ['gondola', 'tram'], true) ? self::MID_STATION_M : self::JOIN_M) || !$named || in_array($kind, ['carpet', 'rope'], true))) {
            return false;
        }
        // In line, or turning at a mid-station.
        $turn = self::angle($p[$i], $p[1 - $i], $q[1 - $j]);
        // The same line drawn twice, from the very same point: twins stand a few metres apart.
        if ($named && $gap < 0.5 && $turn < 10) {
            return true;
        }
        if ($turn < ($touch ? 60 : 120)) {
            return false;
        }
        // A chairlift can dip or cross a crest on its way, and a T-bar a crest. Two surface lifts that both climb from one point are two.
        $up = ($p[1 - $i][2] ?? 0) - ($p[$i][2] ?? 0);
        $on = ($q[1 - $j][2] ?? 0) - ($q[$j][2] ?? 0);
        return in_array($kind, ['chair', 'gondola', 'tram'], true) || !(($up > 10 && $on > 10) || (!$touch && $up < -10 && $on < -10));
    }

    /** Metres from a point to the nearest part of a line. */
    protected static function toLine(array $p, array $line): float
    {
        $cos = cos(deg2rad($p[1]));
        $best = INF;
        for ($i = 1; $i < count($line); $i++) {
            [$a, $b] = [$line[$i - 1], $line[$i]];
            [$dx, $dy] = [($b[0] - $a[0]) * $cos, $b[1] - $a[1]];
            $along = $dx || $dy ? max(0, min(1, ((($p[0] - $a[0]) * $cos) * $dx + ($p[1] - $a[1]) * $dy) / ($dx ** 2 + $dy ** 2))) : 0;
            $best = min($best, self::metres($p, [$a[0] + $along * ($b[0] - $a[0]), $a[1] + $along * ($b[1] - $a[1])]));
        }
        return $best;
    }

    /** The angle at $at between the ways to $a and $b, in degrees: 180 is straight on, 0 side by side. */
    protected static function angle(array $at, array $a, array $b): float
    {
        $cos = cos(deg2rad($at[1]));
        [$ax, $ay, $bx, $by] = [($a[0] - $at[0]) * $cos, $a[1] - $at[1], ($b[0] - $at[0]) * $cos, $b[1] - $at[1]];
        $length = sqrt($ax ** 2 + $ay ** 2) * sqrt($bx ** 2 + $by ** 2);
        return $length ? rad2deg(acos(max(-1, min(1, ($ax * $bx + $ay * $by) / $length)))) : 0.0;
    }

    /** A lift's name without "Stage 2", "Section II", "Sektion 1 (Unterterzen - Oberterzen)" or "1. Sektion". */
    protected static function stageless(string $name): string
    {
        return preg_replace('/\s*[-–,]?\s*\(?\b(?:(?:stage|section|phase|sektion)\s*(?:\d+|i{1,3}|iv|one|two|three)|\d\.\s*sektion)\b\)?(?:\s*\([^)]*\))?/iu', '', $name);
    }

    /** Do two lines meet (an end of one within MEET_M of an end of the other)? */
    protected static function meet(array $a, array $b): bool
    {
        if (!$a || !$b) {
            return false;
        }
        foreach ([$a[0], end($a)] as $p) {
            foreach ([$b[0], end($b)] as $q) {
                if (self::metres($p, $q) <= self::MEET_M) {
                    return true;
                }
            }
        }
        return false;
    }

    protected static function length(array $line): float
    {
        $m = 0.0;
        for ($i = 1; $i < count($line); $i++) {
            $m += self::metres($line[$i - 1], $line[$i]);
        }
        return $m;
    }

    protected static function metres(array $p, array $q): float
    {
        $lat = deg2rad(($p[1] + $q[1]) / 2);
        $dx = deg2rad($q[0] - $p[0]) * cos($lat) * 6371000;
        $dy = deg2rad($q[1] - $p[1]) * 6371000;
        return sqrt($dx * $dx + $dy * $dy);
    }

    /** The Wikipedia lift type for a lift name, when one row clearly names the same lift. */
    protected static function wikiType(?string $name, array $wiki): ?string
    {
        if (!$name || !$wiki) {
            return null;
        }
        // The same name (punctuation aside) first: "Snowdon Six" is the Snowdon Six, not the Snowdon quad.
        $plain = fn (string $s) => trim(preg_replace('/[^a-z0-9]+/', ' ', str_replace(["'", '’'], '', strtolower($s))));
        $exact = array_values(array_unique(array_filter(array_map(fn ($row) => $plain((string) ($row['name'] ?? '')) === $plain($name) && isset($row['type']) ? strtolower((string) $row['type']) : null, $wiki))));
        if (count($exact) === 1) {
            return $exact[0];
        }
        $key = self::nameKey($name);
        if ($key === '') {
            return null;
        }
        $found = [];
        foreach ($wiki as $row) {
            $other = self::nameKey((string) ($row['name'] ?? ''));
            if ($other !== '' && ($other === $key || str_starts_with($other . ' ', $key . ' ') || str_starts_with($key . ' ', $other . ' '))) {
                $found[] = isset($row['type']) ? strtolower((string) $row['type']) : null;
            }
        }
        $found = array_values(array_unique(array_filter($found)));
        return count($found) === 1 ? $found[0] : null;
    }

    /** "K-1 Express Gondola" and "K-I Gondola" both become "k 1". */
    protected static function nameKey(string $name): string
    {
        $s = str_replace(["'", '’'], '', strtolower($name));
        $s = preg_replace('/\b(stage|section|phase)\s*(\d+|i{1,3}|iv)\b/', '', $s);
        $s = preg_replace_callback('/\b(iv|i{1,3})\b/', fn ($m) => (string) ['i' => 1, 'ii' => 2, 'iii' => 3, 'iv' => 4][$m[1]], $s);
        $s = preg_replace('/\b(the|express|high[- ]speed|detachable|fixed[- ]grip|quad|triple|double|single|six|sixpack|six-pack|eight|chair|chairlift|lift|gondola|tram|aerial|t-bar|tbar|j-bar|platter|surface|carpet|magic|tow|rope|superchair|super)\b/', ' ', $s);
        $s = preg_replace('/[^a-z0-9]+/', ' ', $s);
        return trim(preg_replace('/\s+/', ' ', $s));
    }
}
