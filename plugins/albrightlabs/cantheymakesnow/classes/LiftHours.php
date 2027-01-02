<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

use Carbon\Carbon;

/**
 * Each resort's regular lift hours, from data/lift-hours.json: when the lifts open and close
 * on weekdays and, where they differ, on weekends, with the season when published. Researched
 * from the resorts' own sites with the source for each (checked once a year, with night
 * skiing; see open work). Resorts that publish nothing have no entry, and "Should I go?"
 * assumes 9 AM to 4 PM for them.
 *
 * File: {"checked": "Y-m-d", "resorts": {slug: {weekday: {open: "09:00", close: "16:00"} or null,
 * weekend: {open, close} or null, season: {from, to} or null, periods: [{from, to, weekday,
 * weekend}] (dated hours: a holiday week, early or late season; these come first), days: ["fri",
 * "sat", "sun"] (the days of the week the lifts run; left out when it's all of them, and a period
 * can have its own), byDay: {"mon": {open, close}, ...} (days whose hours differ from the weekday
 * or weekend ones; a period can have its own), also: [["Y-m-d", "Y-m-d"], ...] (dates they run
 * whatever the day), except: ["Y-m-d", ...] (dates they don't run at all), source, note}}}. An
 * entry with days but no times is a resort that publishes only the days it opens. A private club
 * has access: a line saying who can ski when, and members: true when its closed days are for them.
 */
class LiftHours
{
    protected static ?array $data = null;

    public static function all(): array
    {
        if (self::$data === null) {
            $json = json_decode((string) @file_get_contents(dirname(__DIR__) . '/data/lift-hours.json'), true);
            self::$data = is_array($json) ? $json + ['resorts' => [], 'checked' => null] : ['resorts' => [], 'checked' => null];
        }
        return self::$data;
    }

    /** Tests: use this data instead of the file (null goes back to the file). */
    public static function use(?array $data): void
    {
        self::$data = $data === null ? null : $data + ['resorts' => [], 'checked' => null];
    }

    /** A resort's entry, or null. */
    public static function forSlug(?string $slug): ?array
    {
        return self::all()['resorts'][$slug ?? ''] ?? null;
    }

    /**
     * A day's lift hours as ['open' => [hour, minute], 'close' => [hour, minute]]: the weekend
     * hours on Saturdays and Sundays where they differ. Null without an entry, outside the
     * published season, or for times that don't make sense.
     */
    public static function on(?array $entry, Carbon $date): ?array
    {
        if (!$entry) {
            return null;
        }
        $ymd = $date->format('Y-m-d');
        // Dated hours first (a holiday week, early or late season), then the regular ones.
        foreach ($entry['periods'] ?? [] as $period) {
            if (($period['from'] ?? '') <= $ymd && $ymd <= ($period['to'] ?? '')) {
                $entry = $period + ['season' => null];
                break;
            }
        }
        $season = $entry['season'] ?? null;
        if ($season && ((!empty($season['from']) && $ymd < $season['from']) || (!empty($season['to']) && $ymd > $season['to']))) {
            return null;
        }
        $times = $entry['byDay'][NightSkiing::DAYS[$date->dayOfWeek]]
            ?? ($date->isWeekend() && !empty($entry['weekend']) ? $entry['weekend'] : ($entry['weekday'] ?? null));
        $open = self::time($times['open'] ?? null);
        $close = self::closing($times['close'] ?? null);
        if (!$open || !$close || $open[0] < 5 || $open[0] * 60 + $open[1] >= $close[0] * 60 + $close[1]) {
            return null;
        }
        return ['open' => $open, 'close' => $close];
    }

    /**
     * Whether the lifts run on a day: false on a date or a day of the week the resort says it
     * doesn't open (a hill that skis Friday to Sunday), null when it says nothing or on a public
     * holiday, when those hills often open.
     */
    public static function runsOn(?array $entry, Carbon $date, ?string $region = null): ?bool
    {
        $ymd = $date->format('Y-m-d');
        if (in_array($ymd, $entry['except'] ?? [], true)) {
            return false;
        }
        $days = self::daysOn($entry, $ymd);
        if (!$days) {
            return null;
        }
        foreach ($entry['also'] ?? [] as [$from, $to]) {
            if ($from <= $ymd && $ymd <= $to) {
                return true;
            }
        }
        return in_array(NightSkiing::DAYS[$date->dayOfWeek], $days, true) ?: (empty($entry['members']) && Holidays::on($ymd, $region) ? null : false);
    }

    /** A public holiday on a day of the week it's usually shut: it may well open, but it doesn't say. */
    public static function mayOpen(?array $entry, Carbon $date, ?string $region = null): bool
    {
        return $entry && self::daysOn($entry, $date->format('Y-m-d')) && self::runsOn($entry, $date, $region) === null;
    }

    /** "Usually runs Sat and Sun: check it's open", for such a day. */
    public static function checkText(array $entry, Carbon $date): string
    {
        return 'Usually runs ' . NightSkiing::daysText(self::daysOn($entry, $date->format('Y-m-d'))) . ": check it's open";
    }

    /** The days of the week that apply on a date: its dated hours' (every day when they name none), else the usual ones; null when it doesn't say. */
    protected static function daysOn(?array $entry, string $ymd): ?array
    {
        foreach ($entry['periods'] ?? [] as $period) {
            if (($period['from'] ?? '') <= $ymd && $ymd <= ($period['to'] ?? '')) {
                return $period['days'] ?? NightSkiing::DAYS;
            }
        }
        return $entry['days'] ?? null;
    }

    /** "Not open on Tuesdays: runs Fri to Sun", or "Not open on Jan 1". */
    public static function closedText(array $entry, Carbon $date): string
    {
        $ymd = $date->format('Y-m-d');
        if (!empty($entry['members'])) {
            return 'Members only on ' . (in_array($ymd, $entry['except'] ?? [], true) ? $date->format('M j') : $date->format('l') . 's');
        }
        if (in_array($ymd, $entry['except'] ?? [], true)) {
            return 'Not open on ' . $date->format('M j');
        }
        $period = collect($entry['periods'] ?? [])->first(fn ($p) => ($p['from'] ?? '') <= $ymd && $ymd <= ($p['to'] ?? ''));
        return 'Not open on ' . $date->format('l') . 's: runs ' . NightSkiing::daysText($period['days'] ?? $entry['days'] ?? []);
    }

    /** "8:30 AM to 4 PM" for a date (Y-m-d) at a resort; null when it's shut that day, may be, or publishes no times. */
    public static function dayText(?string $slug, string $date, ?string $region = null): ?string
    {
        $entry = self::forSlug($slug);
        $day = Carbon::parse($date);
        $hours = $entry && self::runsOn($entry, $day, $region) !== false && !self::mayOpen($entry, $day, $region) ? self::on($entry, $day) : null;
        return $hours ? self::label($hours['open']) . ' to ' . self::label($hours['close']) : null;
    }

    /** "8:30 AM", "4 PM". */
    public static function label(array $time): string
    {
        [$h, $m] = $time;
        if (($h === 23 && $m === 59) || ($h === 24 && !$m)) {
            return 'midnight';
        }
        $h %= 24; // past midnight
        $suffix = $h >= 12 ? 'PM' : 'AM';
        $h12 = $h % 12 === 0 ? 12 : $h % 12;
        return $h12 . ($m ? ':' . str_pad((string) $m, 2, '0', STR_PAD_LEFT) : '') . ' ' . $suffix;
    }

    /** How far ahead a page names the dates that differ from the usual week. */
    const AHEAD_DAYS = 13;

    /**
     * What a resort page says about its lifts, as of a date there ($today). $season: 'open',
     * 'not-yet' or 'closed' (SeasonStatus). Worked out day by day from on() and runsOn(), which
     * "Should I go?" uses, so the two always agree:
     *  now: "9 AM to 3 PM daily through Dec 31", "8 AM to 4 PM today", "Closed today"; null when
     *       it's simply the usual hours, or not open for the season;
     *  text: the usual week ("9 AM to 4 PM, Fri to Sun"), or null;
     *  dates: what differs in the next two weeks ("Jan 1: 12 PM to 4 PM; closed Jan 5 to Jan 6");
     *  season: "Dec 19 to Mar 22"; access: who can ski there, at a private club; source.
     * Null without an entry, or with nothing to say.
     */
    public static function summary(?array $entry, ?Carbon $today = null, string $season = 'open', ?string $region = null, ?string $opened = null, ?string $closes = null): ?array
    {
        if (!$entry) {
            return null;
        }
        $today = Carbon::parse(($today ?? Carbon::now())->format('Y-m-d'));
        $usual = array_diff_key($entry, ['periods' => 1, 'also' => 1, 'except' => 1, 'season' => 1]);
        $text = self::week($usual);
        // A day as "closed", "open" (no times published), "9 AM to 4 PM", or null when we can't say.
        $hours = function (array $e, Carbon $d) {
            $t = self::on($e, $d);
            return $t ? self::label($t['open']) . ' to ' . self::label($t['close']) : (!empty($e['days']) && empty($e['weekday']) && empty($e['byDay']) ? 'open' : null);
        };
        $normal = fn (Carbon $d) => !empty($usual['days']) && !in_array(NightSkiing::DAYS[$d->dayOfWeek], $usual['days'], true) ? 'closed' : $hours($usual, $d);
        $actual = function (Carbon $d) use ($entry, $region, $hours) {
            $runs = self::runsOn($entry, $d, $region);
            return $runs === false ? 'closed' : (self::mayOpen($entry, $d, $region) ? 'maybe' : $hours($entry, $d));
        };
        $runs = $season === 'open' ? self::runs($today, $actual, $normal, 'closed') : [];
        $shut = !empty($entry['members']) ? 'members only' : 'closed';
        $say = fn (array $r) => match ($r['what']) {
            'closed' => "{$shut} {$r['dates']}",
            'maybe' => "{$r['dates']}: may open for the holidays, check first",
            default => "{$r['dates']}: {$r['what']}",
        };
        $now = null;
        if ($runs && $runs[0]['today']) {
            $r = array_shift($runs);
            $lasts = $r['differs'] && $r['to'] !== $today->format('Y-m-d') ? ' through ' . Carbon::parse($r['to'])->format('M j') : null;
            $now = match (true) {
                $r['what'] === 'closed' => ucfirst($shut) . ($lasts ?? ' today'),
                $r['what'] === 'maybe' => 'May open' . ($lasts ?? ' today') . ' for the holidays: check first',
                $r['what'] === 'open' => $lasts ? "Open daily{$lasts}" : 'Open today',
                default => $r['what'] . ($lasts ? " daily{$lasts}" : ' today'),
            };
            // The same hours every day of the week: nothing "today" adds.
            if (!$r['differs'] && $r['what'] === $text) {
                $now = null;
            }
        }
        $runs = array_values(array_filter($runs, fn ($r) => $r['differs']));
        // Only dated hours, and none soon: the next ones.
        $dated = !$text && !$now && !$runs;
        if ($dated) {
            $next = collect($entry['periods'] ?? [])->filter(fn ($p) => ($p['to'] ?? '') >= $today->format('Y-m-d') && self::week($p))->sortBy('from')->first();
            $began = $next && $next['from'] < $today->format('Y-m-d');
            $text = !$next ? null : ($began ? self::week($next) . ' through ' . Carbon::parse($next['to'])->format('M j') : self::seasonText(['from' => $next['from'], 'to' => $next['to']]) . ': ' . self::week($next));
            if (!$text) {
                return null;
            }
        }
        // Its season from the day it really opened, where we have it ($opened, from data/seasons.json).
        // And to its closing day there: the main lift's timetable can stop sooner (La Plagne).
        $dates = !empty($entry['season']) ? array_filter(['from' => $opened, 'to' => $closes]) + $entry['season'] : ($entry['season'] ?? null);
        return [
            'now' => $now,
            'text' => $text && $season !== 'open' ? ($season === 'closed' ? 'In season: ' : ($dated ? (!empty($began) ? "If it's open: " : "If it's open by then: ") : 'Once it opens: ')) . $text : $text,
            'dates' => self::listed(array_map($say, $runs), 4),
            // A planned start that came and went without opening isn't worth repeating.
            'season' => $season === 'not-yet' && ($dates['from'] ?? '') <= $today->format('Y-m-d') ? null : self::seasonText($dates),
            'access' => $entry['access'] ?? null,
            'source' => $entry['source'] ?? null,
        ];
    }

    /**
     * The coming days as runs of the same answer: [['what', 'dates' => "Jan 1" or "Jan 2 to Jan 4",
     * 'to' => Y-m-d, 'today' => starts today, 'differs' => not what's usual on some day of it,
     * 'ends' => false when it goes on past the end of the winter]].
     * Runs that start within AHEAD_DAYS, followed to their end. A run of $none (closed) starts and
     * ends on a day that isn't usually so (or starts today).
     */
    public static function runs(Carbon $today, callable $actual, callable $usual, ?string $none): array
    {
        $runs = [];
        for ($i = 0; $i < 200; $i++) {
            $d = $today->copy()->addDays($i);
            $what = $actual($d);
            $last = count($runs) - 1;
            if ($last < 0 || $runs[$last]['what'] !== $what) {
                if ($i > self::AHEAD_DAYS) {
                    break;
                }
                $runs[] = ['what' => $what, 'days' => []];
                $last++;
            }
            $runs[$last]['days'][$d->format('Y-m-d')] = $what !== $usual($d);
        }
        $out = [];
        $limit = $today->copy()->addDays(199)->format('Y-m-d');
        foreach ($runs as $i => $r) {
            if ($r['what'] === null && $none !== null) {
                continue; // nothing we can say
            }
            $days = array_keys($r['days']);
            $differs = array_keys(array_filter($r['days']));
            if ($differs && $r['what'] === $none) {
                $days = array_values(array_filter($days, fn ($d) => $d <= end($differs) && ($i === 0 || $d >= $differs[0])));
            }
            $out[] = ['what' => $r['what'], 'to' => end($days), 'today' => $i === 0, 'differs' => (bool) $differs, 'ends' => !isset($r['days'][$limit]),
                'dates' => self::seasonText(['from' => $days[0], 'to' => end($days)])];
        }
        return $out;
    }

    /** "a; b; and 2 more", starting with a capital, or null for none. */
    public static function listed(array $items, int $most): ?string
    {
        $more = count($items) - $most;
        return $items ? ucfirst(implode('; ', array_slice($items, 0, $most))) . ($more > 0 ? "; and {$more} more" : '') : null;
    }

    /** A week's hours: "9 AM to 4 PM, Fri to Sun"; "8:30 AM to 4 PM weekdays, 8 AM to 4 PM weekends"; each day's where they differ more; or null. */
    protected static function week(array $e): ?string
    {
        $span = function ($t) {
            $open = self::time($t['open'] ?? null);
            $close = self::closing($t['close'] ?? null);
            return $open && $close ? self::label($open) . ' to ' . self::label($close) : null;
        };
        $weekday = $span($e['weekday'] ?? []);
        $weekend = !empty($e['weekend']) ? $span($e['weekend']) : null;
        $days = !empty($e['days']) ? NightSkiing::daysText($e['days']) : null;
        if (!empty($e['byDay']) || ($days && $weekday && $weekend && $weekend !== $weekday)) {
            $groups = [];
            foreach (['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'] as $d) {
                $text = $span($e['byDay'][$d] ?? (in_array($d, ['sat', 'sun'], true) && !empty($e['weekend']) ? $e['weekend'] : ($e['weekday'] ?? [])));
                if ($text && (!$days || in_array($d, $e['days'], true))) {
                    $groups[$text][] = $d;
                }
            }
            return implode(', ', array_map(fn ($text, $on) => NightSkiing::daysText($on) . ' ' . $text, array_keys($groups), $groups)) ?: null;
        }
        // Weekend times only, on a hill that opens other days too.
        if (!$weekday && $weekend && $days) {
            $other = array_values(array_diff($e['days'], ['sat', 'sun']));
            return NightSkiing::daysText(array_values(array_intersect($e['days'], ['sat', 'sun']))) . " {$weekend}" . ($other ? '; ' . NightSkiing::daysText($other) . ', times not published' : '');
        }
        $text = $weekday ? ($weekend && $weekend !== $weekday ? "{$weekday} weekdays, {$weekend} weekends" : $weekday) : ($weekend ? "{$weekend} weekends" : null);
        // Days without times: say so, rather than show times nobody published.
        return $text ? $text . ($days ? ", {$days}" : '') : ($days ? "{$days}; times not published" : null);
    }

    /** Its usual week as [[days ('mon'...), 'opens' => "09:00", 'closes' => "16:00"]], one entry for each different span, for search engines; empty without times. */
    public static function usualWeek(?array $entry): array
    {
        $usual = array_diff_key($entry ?? [], ['periods' => 1, 'also' => 1, 'except' => 1, 'season' => 1]);
        $spans = [];
        foreach (range(0, 6) as $i) {
            $d = Carbon::parse('2026-11-30')->addDays($i); // a plain week, from Monday
            $key = NightSkiing::DAYS[$d->dayOfWeek];
            if (($t = self::on($usual, $d)) && (empty($usual['days']) || in_array($key, $usual['days'], true))) {
                $spans[sprintf('%02d:%02d', ...$t['open']) . '-' . sprintf('%02d:%02d', $t['close'][0] % 24, $t['close'][1])][] = $key;
            }
        }
        return array_map(fn ($span, $days) => ['days' => $days, 'opens' => explode('-', $span)[0], 'closes' => explode('-', $span)[1]], array_keys($spans), $spans);
    }

    /** "Nov 27 to Apr 11", or null. */
    public static function seasonText(?array $season): ?string
    {
        if (empty($season['from']) || empty($season['to'])) {
            return null;
        }
        $from = Carbon::parse($season['from'])->format('M j');
        return $season['from'] === $season['to'] ? $from : $from . ' to ' . Carbon::parse($season['to'])->format('M j');
    }

    /** A closing time: midnight to 4:59 AM is the next day's ([25, 0] for 1 AM). */
    protected static function closing(?string $t): ?array
    {
        $time = self::time($t);
        return $time && $time[0] <= 4 ? [$time[0] + 24, $time[1]] : $time;
    }

    /** The earliest hour its usual week opens, or null when none is published. */
    public static function earliest(?array $entry): ?int
    {
        $opens = array_filter(array_map(fn ($t) => self::time($t['open'] ?? null)[0] ?? null, array_merge([$entry['weekday'] ?? [], $entry['weekend'] ?? []], array_values($entry['byDay'] ?? []))), fn ($h) => $h !== null);
        return $opens ? min($opens) : null;
    }

    /** Whether a date's hours were published for that date (a holiday week), rather than the usual week's. */
    public static function dated(?array $entry, Carbon $date): bool
    {
        $ymd = $date->format('Y-m-d');
        return (bool) array_filter($entry['periods'] ?? [], fn ($p) => ($p['from'] ?? '') <= $ymd && $ymd <= ($p['to'] ?? ''));
    }

    /** "09:00" → [9, 0], or null. */
    protected static function time(?string $t): ?array
    {
        return $t && preg_match('/^(\d{1,2}):(\d{2})$/', $t, $m) ? [(int) $m[1], (int) $m[2]] : null;
    }
}
