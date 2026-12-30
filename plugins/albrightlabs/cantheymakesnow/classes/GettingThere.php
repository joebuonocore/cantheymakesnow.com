<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

/**
 * How visitors reach a resort, from data/getting-there.json. In Japan, by train and bus:
 * the city most come from (Tokyo, Sapporo or New Chitose Airport), the train and the station
 * to get off at, the last leg (shuttle bus, local bus, taxi, walk) and the times the
 * resort's own access page gives, with that page as the source. Researched once a year with
 * the other resort facts (see open work). Resorts without an entry show nothing.
 *
 * Elsewhere a sentence or two in 'text'. In the US and Canada, the scheduled train or bus the
 * public can take there this winter (no entry where there's none), from the resort's or the
 * transit agency's page. In Australia and New Zealand, the ski bus or train, and the chain rule
 * or 4WD-only road, as the resort states them.
 *
 * 'train' sorts each one for the lists: 'resort' (a station in the village, at the lifts or a short
 * walk away), 'near' (a train, then a bus or shuttle), 'taxi' (a train, then a taxi: no bus listed),
 * 'none' (no public transport named: only what a car needs), or absent (a bus or shuttle all the way).
 *
 * File: {"checked": "Y-m-d", "resorts": {slug: {from, rail: {line, station, minutes} or null,
 * last: {mode, minutes} or null, total, source} or {text, source}}}
 */
class GettingThere
{
    protected static ?array $data = null;

    public static function all(): array
    {
        if (self::$data === null) {
            $json = json_decode((string) @file_get_contents(dirname(__DIR__) . '/data/getting-there.json'), true);
            self::$data = is_array($json) ? $json + ['resorts' => [], 'checked' => null] : ['resorts' => [], 'checked' => null];
        }
        return self::$data;
    }

    /** Tests: use this data instead of the file (null goes back to the file). */
    public static function use(?array $data): void
    {
        self::$data = $data === null ? null : $data + ['resorts' => [], 'checked' => null];
    }

    /**
     * What a resort page says: "Hokuriku Shinkansen from Tokyo to Iiyama (1 h 45 min), then
     * shuttle bus (25 min)", "about 2 h 10 min in all", and the source. Null without an entry.
     */
    public static function summary(?string $slug): ?array
    {
        $e = self::all()['resorts'][$slug ?? ''] ?? null;
        if (!$e || empty($e['source'])) {
            return null;
        }
        if (!empty($e['text'])) {
            return ['text' => $e['text'], 'total' => null, 'source' => $e['source'], 'train' => $e['train'] ?? null, 'public' => self::public($e['text'], $e['train'] ?? null)];
        }
        $from = $e['from'] ?? null;
        $rail = $e['rail'] ?? null;
        $last = $e['last'] ?? null;
        $parts = [];
        if (!empty($rail['line']) && !empty($rail['station'])) {
            $parts[] = $rail['line'] . ($from ? " from {$from}" : '') . " to {$rail['station']}" . (!empty($rail['minutes']) ? ' (' . self::time((int) $rail['minutes']) . ')' : '');
        }
        if (!empty($last['mode'])) {
            $leg = $last['mode'] . (!empty($last['minutes']) ? ' (' . self::time((int) $last['minutes']) . ')' : '');
            $parts[] = $parts ? 'then ' . $leg : ucfirst($leg) . ($from ? " from {$from}" : '');
        }
        if (!$parts) {
            return null;
        }
        // The total only when it says something the legs don't.
        $legs = array_filter([(int) ($rail['minutes'] ?? 0), (int) ($last['minutes'] ?? 0)]);
        $total = (int) ($e['total'] ?? 0);
        $sameAsLegs = $total && (count($legs) === (int) !empty($rail['line']) + (int) !empty($last['mode'])) && array_sum($legs) === $total;
        $text = implode(', ', $parts);
        $total = $total && !$sameAsLegs ? 'About ' . self::time($total) . ($from ? " from {$from}" : '') . ' in all' : null;
        // A last leg alone, from who knows where, gets nobody there.
        $whole = $from || $rail || str_contains($last['mode'] ?? '', ' from ');
        return ['text' => $text, 'total' => $total, 'source' => $e['source'], 'train' => $e['train'] ?? null,
            'public' => $whole ? self::public($text . '.' . ($total ? " {$total}." : ''), $e['train'] ?? null) : null];
    }

    /**
     * The way there without a car, in sentences, or null when the text only says what a car needs: without
     * its lines on chains, winter tires and parking, and saying so when no bus is listed on from the station.
     */
    protected static function public(string $text, ?string $train): ?string
    {
        if ($train === 'none') {
            return null;
        }
        $keep = array_filter(preg_split('/(?<=[.!?])\s+(?=[\p{Lu}])/u', trim($text)), fn ($s) => !preg_match('/\b(chains?|(snow|winter) (tires|gear)|4WD|Drivers|parking lot)\b/i', $s) || preg_match('/\b(bus(es)?|shuttles?|trains?|coach(es)?)\b/i', $s));
        $text = rtrim(implode(' ', $keep), '.') . '.';
        return $text === '.' ? null : $text . ($train === 'taxi' && !preg_match('/taxi/i', $text) ? ' We found no bus on from there.' : '');
    }

    /** By train: 'resort', 'near', 'taxi', 'none' or null (a bus or shuttle only); see above. */
    public static function train(?string $slug): ?string
    {
        return self::all()['resorts'][$slug ?? '']['train'] ?? null;
    }

    /** "45 min", "1 h 45 min", "2 h". */
    public static function time(int $minutes): string
    {
        $h = intdiv($minutes, 60);
        $m = $minutes % 60;
        return $h ? $h . ' h' . ($m ? " {$m} min" : '') : "{$m} min";
    }
}
