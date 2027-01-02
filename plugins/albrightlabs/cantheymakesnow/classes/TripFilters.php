<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

use Carbon\Carbon;

/**
 * The trip planner's must-haves: night skiing, a train or bus, sleeping in the lot, uphill skiing and a
 * smallest vertical. Takes the ranked results (TripPlanner::rank) and what we know about each resort
 * (ResortLists::facts()), and keeps the ones we know have it all. A resort we know nothing about is left
 * out too, and counted apart: never as one that hasn't got it.
 */
class TripFilters
{
    /** ?has[]= => the tick box, and how it reads in a sentence after "without" or "with". */
    const HAS = [
        'night' => ['name' => 'Night skiing', 'text' => 'night skiing'],
        'train' => ['name' => 'Train or bus', 'text' => 'a train or bus'],
        'lot' => ['name' => 'Sleep in the lot', 'text' => 'sleeping in the lot'],
        'uphill' => ['name' => 'Uphill skiing', 'text' => 'uphill skiing'],
    ];

    /** Researched for the US and Canada only (SkiCulture). */
    const NORTH_AMERICA = ['lot', 'uphill'];

    /** ?vert= in feet => the same in round meters. */
    const VERTICAL = [500 => 150, 1000 => 300, 2000 => 600];

    /** Real choices only, each once, in our order. */
    public static function has($asked): array
    {
        return array_values(array_intersect(array_keys(self::HAS), array_filter((array) $asked, 'is_string')));
    }

    public static function vertical($asked): int
    {
        return is_string($asked) && ctype_digit($asked) && isset(self::VERTICAL[(int) $asked]) ? (int) $asked : 0;
    }

    /**
     * $results: rank()'s, each with verticalFt (null when we don't know) and timeZone. $facts: ResortLists::facts().
     * Returns ['results' => those that fit, each with 'asked' (what it has of what was asked for, in words),
     * 'left' => how many don't: ['no' => it hasn't got one of them, 'ask' => the resort says to ask first,
     * 'unknown' => we don't know]]. One that fails on several counts once, as the surest of them.
     */
    public static function apply(array $results, array $has, int $vertical, array $facts, ?Carbon $now = null): array
    {
        $left = ['no' => 0, 'ask' => 0, 'unknown' => 0];
        $kept = [];
        foreach ($results as $r) {
            $answers = [];
            if ($vertical) {
                $ft = $r['verticalFt'] ?? null;
                $answers[] = [$ft === null ? 'unknown' : ($ft >= $vertical ? 'yes' : 'no'), null];
            }
            foreach ($has as $key) {
                $answers[] = self::{$key}($r, $facts[$r['slug']] ?? [], $now ?? Carbon::now());
            }
            $said = array_column($answers, 0);
            $fails = array_values(array_intersect(['no', 'ask', 'unknown'], $said));
            if ($fails) {
                $left[$fails[0]]++;
                continue;
            }
            $kept[] = $r + ['asked' => array_values(array_filter(array_column($answers, 1)))];
        }
        return ['results' => $kept, 'left' => $left];
    }

    /** Lifts running on one of the chosen nights, by the same rules as the ratings: not just "has night skiing". */
    protected static function night(array $r, array $facts, Carbon $now): array
    {
        $entry = NightSkiing::forSlug($r['slug']);
        $local = $now->copy()->setTimezone(($r['timeZone'] ?? null) ?: TripPlanner::TIME_ZONE);
        $nights = [];
        $sure = false;
        foreach ($r['days'] as $d) {
            if (($d['rating'] ?? null) === 'closed' || !empty($d['blackedOut'])) {
                continue;
            }
            $close = NightSkiing::closeFor($entry, LiftHours::forSlug($r['slug']), Carbon::parse($d['date']), $r['state']);
            // (Tonight's still counts until it's over.)
            if (!$close || $d['date'] < $local->toDateString()
                || ($d['date'] === $local->toDateString() && $local->hour * 60 + $local->minute >= $close['hour'] * 60 + $close['minute'])) {
                continue;
            }
            $nights[$close['label']][] = $d['date'];
            $sure = $sure || empty($d['check']);
        }
        if ($nights) {
            $parts = array_map(fn ($dates, $label) => self::dayNames($dates) . " until {$label}", $nights, array_keys($nights));
            return ['yes', 'Night skiing ' . implode(', ', $parts) . ($sure ? '' : ", if it's open")];
        }
        // Nights still to be posted, or to start, aren't a no.
        $open = !empty($entry['partial']) || array_filter($r['days'], fn ($d) => NightSkiing::waiting($entry, $d['date']));
        return [$entry ? ($open ? 'unknown' : 'no') : (!empty($facts['noNight']) ? 'no' : 'unknown'), null];
    }

    /** Dates in order, by day: "Sat", "Sat and Mon", "Fri to Sun", "Fri to Sun and Tue". */
    protected static function dayNames(array $dates): string
    {
        $runs = [];
        foreach ($dates as $date) {
            $last = array_key_last($runs);
            if ($last !== null && Carbon::parse(end($runs[$last]))->addDay()->toDateString() === $date) {
                $runs[$last][] = $date;
            } else {
                $runs[] = [$date];
            }
        }
        $name = fn ($d) => Carbon::parse($d)->format('D');
        return ResortHub::listWords(array_merge(...array_map(fn ($run) => count($run) > 2 ? [$name($run[0]) . ' to ' . $name(end($run))] : array_map($name, $run), $runs)));
    }

    protected static function train(array $r, array $facts, Carbon $now): array
    {
        if (empty($facts['way'])) {
            return [GettingThere::train($r['slug']) === 'none' ? 'no' : 'unknown', null];
        }
        return ['yes', ResortLists::WAYS[$facts['train'] ?? 'bus']];
    }

    /** The resort's own yes only, with who it's for: an RV rule says nothing about cars. */
    protected static function lot(array $r, array $facts, Carbon $now): array
    {
        $rule = $facts['lot'] ?? null;
        return match ($rule['lot'] ?? null) {
            'yes' => ['yes', 'Overnight in the lot: ' . preg_replace('/^an? /', '', SkiCulture::who($rule)) . (($rule['booking'] ?? null) === true ? ', booked ahead' : '')],
            'no' => ['no', null],
            null => ['unknown', null],
            default => ['ask', null],
        };
    }

    /** A policy, never "open": its routes close without notice. */
    protected static function uphill(array $r, array $facts, Carbon $now): array
    {
        $rule = $facts['skin'] ?? null;
        return match (true) {
            !$rule => ['unknown', null],
            $rule['allowed'] === 'no' => ['no', null],
            $rule['allowed'] === 'ask' || !empty($rule['paused']) => ['ask', null],
            ($rule['only'] ?? null) === 'season' => ['yes', 'Uphill for season pass holders only'],
            $rule['allowed'] === 'limited' => ['yes', 'Uphill with limits'],
            default => ['yes', !empty($rule['pass']) ? 'Uphill with a pass or ticket' : 'Uphill allowed'],
        };
    }
}
