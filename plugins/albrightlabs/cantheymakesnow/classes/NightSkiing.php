<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

use Carbon\Carbon;

/**
 * Night skiing, from data/night-skiing.json: which nights each resort runs lit, lift-served
 * skiing and when it closes, researched from the resorts' own sites with the source for each
 * (checked once a year, with the other resort facts; see open work). Resorts that publish no
 * night skiing have no entry. "Should I go?" rates the evening (4 PM to closing) on those nights.
 *
 * File: {"checked": "Y-m-d", "resorts": {slug: {schedule: [{days: ["wed", ...], close: "21:00"}],
 * extra: [{from, to, days, close}], except: ["Y-m-d"] (nights it doesn't run), season: {from, to}
 * or null, partial: true when only these nights are posted yet, waiting: "Y-m-d" (the day its
 * site said the regular nights hadn't started and gave no date; believed for
 * SeasonStatus::WAITING_DAYS), off: "Y-m-d" (the day it said night skiing was off for now, planned
 * dates and all; believed as long), source, note}}}
 */
class NightSkiing
{
    const DAYS = ['sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat'];

    protected static ?array $data = null;

    public static function all(): array
    {
        if (self::$data === null) {
            $json = json_decode((string) @file_get_contents(dirname(__DIR__) . '/data/night-skiing.json'), true);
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
     * When a resort's night skiing closes on a date, as ['hour' => 21, 'minute' => 0,
     * 'label' => '9 PM'], or null when it doesn't run that night. Extra dates (holiday weeks)
     * come first, then the regular nights within the season.
     */
    public static function closeOn(?array $entry, Carbon $date): ?array
    {
        if (!$entry) {
            return null;
        }
        $day = self::DAYS[$date->dayOfWeek];
        $ymd = $date->format('Y-m-d');
        if (in_array($ymd, $entry['except'] ?? [], true) || self::off($entry, $ymd)) {
            return null;
        }
        foreach ($entry['extra'] ?? [] as $x) {
            if (($x['from'] ?? '') <= $ymd && $ymd <= ($x['to'] ?? '') && in_array($day, $x['days'] ?? self::DAYS, true)) {
                return self::time($x['close'] ?? null);
            }
        }
        if (self::waiting($entry, $ymd)) {
            return null;
        }
        $season = $entry['season'] ?? null;
        if ($season && ((!empty($season['from']) && $ymd < $season['from']) || (!empty($season['to']) && $ymd > $season['to']))) {
            return null;
        }
        foreach ($entry['schedule'] ?? [] as $s) {
            if (in_array($day, $s['days'] ?? [], true)) {
                return self::time($s['close'] ?? null);
            }
        }
        return null;
    }

    /** Whether its regular nights hadn't started by its last word, recent enough to believe on a date (Y-m-d). */
    public static function waiting(?array $entry, string $ymd): bool
    {
        $since = $entry['waiting'] ?? null;
        return $since && $ymd >= $since && $ymd <= Carbon::parse($since)->addDays(SeasonStatus::WAITING_DAYS)->toDateString();
    }

    /** Whether its night skiing was called off for now, in a word recent enough to believe on a date (Y-m-d). */
    public static function off(?array $entry, string $ymd): bool
    {
        return self::waiting(['waiting' => $entry['off'] ?? null], $ymd);
    }

    /**
     * When night skiing closes on a date, from its own entry or, where that has nothing for the
     * night, from lifts that run to 8 PM or later (LiftHours): the two always agree. Like closeOn().
     */
    public static function closeFor(?array $entry, ?array $lifts, Carbon $date, ?string $region = null): ?array
    {
        $ymd = $date->format('Y-m-d');
        if (in_array($ymd, array_merge($entry['except'] ?? [], $lifts['except'] ?? []), true) || self::off($entry, $ymd)) {
            return null;
        }
        if ($close = self::closeOn($entry, $date)) {
            return $close;
        }
        if (self::waiting($entry, $ymd) && !LiftHours::dated($lifts, $date)) {
            return null;
        }
        // Outside its season, only hours published for that very date count.
        if (!LiftHours::dated($lifts, $date) && ((!empty($entry['season']['to']) && $ymd > $entry['season']['to']) || (!empty($entry['season']['from']) && $ymd < $entry['season']['from']))) {
            return null; // after its last night, or before its first
        }
        $hours = LiftHours::runsOn($lifts, $date, $region) !== false && !LiftHours::mayOpen($lifts, $date, $region) ? LiftHours::on($lifts, $date) : null;
        return $hours && $hours['close'][0] >= 20 ? self::time(sprintf('%d:%02d', $hours['close'][0] % 24, $hours['close'][1])) : null;
    }

    /**
     * What a resort page says about night skiing, as of a date there ($today); worked out night by
     * night from closeFor(), which "Should I go?" uses, like LiftHours::summary():
     *  now: "Until 9 PM tonight", "Until 10 PM nightly through Jan 2", "None tonight", "Over for
     *       this season", or null;
     *  text: the usual nights ("Wed to Sat until 9 PM"), or the next ones of a hill with only a few;
     *  dates: what differs in the next two weeks; season; source.
     * $lifts: the resort's LiftHours entry. Null without any night we'd rate.
     */
    public static function summary(?array $entry, ?Carbon $today = null, string $season = 'open', ?array $lifts = null, ?string $region = null): ?array
    {
        $today = Carbon::parse(($today ?? Carbon::now())->format('Y-m-d'));
        if ($season === 'open' && self::off($entry, $today->format('Y-m-d'))) {
            $plan = self::summary(array_diff_key($entry, ['off' => 1, 'waiting' => 1]), $today, 'open', $lifts, $region);
            return $plan ? ['now' => null, 'text' => 'Off for now, as of ' . Carbon::parse($entry['off'])->format('M j') . '. Planned: ' . preg_replace(['/^(Select nights|Nights posted so far): /', '/^Nightly/'], ['', 'nightly'], (string) $plan['text']), 'dates' => null, 'season' => null] + $plan : null;
        }
        $order = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];
        // The usual week: its nights, and the days its lifts usually run late.
        $week = ['weekday' => $lifts['weekday'] ?? null, 'weekend' => $lifts['weekend'] ?? null, 'byDay' => $lifts['byDay'] ?? null, 'days' => $lifts['days'] ?? null];
        $regular = ['schedule' => $entry['schedule'] ?? []];
        $usual = fn (Carbon $d) => self::closeFor($regular, $week, $d)['label'] ?? null;
        $nights = [];
        foreach (range(0, 6) as $i) {
            // A plain week (no holidays) in which to read them.
            $d = Carbon::parse('2026-11-30')->addDays($i);
            if ($label = $usual($d)) {
                $nights[$label][] = $order[$i];
            }
        }
        $parts = [];
        foreach ($nights as $label => $days) {
            $parts[] = (count($days) === 7 ? 'Nightly' : self::daysText($days)) . ' until ' . $label;
        }
        $actual = fn (Carbon $d) => self::closeFor($entry, $lifts, $d, $region)['label'] ?? null;
        $dates = $entry['season'] ?? null;
        // A start that came and went without opening isn't worth repeating.
        $around = ['season' => $season === 'not-yet' && ($dates['from'] ?? '') <= $today->format('Y-m-d') ? null : LiftHours::seasonText($dates), 'source' => $entry['source'] ?? null];
        $prefix = ['open' => '', 'not-yet' => 'Once it opens: ', 'closed' => 'In season: '][$season];
        if (!$parts) {
            // A few nights only: the next ones, however far off, and any day soon its lifts run late.
            $nights = [];
            for ($i = 0; $i <= LiftHours::AHEAD_DAYS; $i++) {
                $d = $today->copy()->addDays($i);
                if ($label = $actual($d)) {
                    $nights[$d->format('Y-m-d')] = $label;
                }
            }
            foreach ($entry['extra'] ?? [] as $x) {
                for ($d = Carbon::parse(max($x['from'], $today->format('Y-m-d'))); $d->format('Y-m-d') <= $x['to']; $d->addDay()) {
                    if ($label = $actual($d)) {
                        $nights[$d->format('Y-m-d')] = $label;
                    }
                }
            }
            ksort($nights);
            $spells = [];
            foreach ($nights as $d => $label) {
                $last = count($spells) - 1;
                if ($last >= 0 && $spells[$last][2] === $label && Carbon::parse($spells[$last][1])->addDay()->format('Y-m-d') === $d) {
                    $spells[$last][1] = $d;
                } else {
                    $spells[] = [$d, $d, $label];
                }
            }
            $text = LiftHours::listed(array_map(fn ($s) => LiftHours::seasonText(['from' => $s[0], 'to' => $s[1]]) . ' until ' . $s[2], $spells), 3);
            // "partial": only these are posted yet, not all there will be (nor when all we have is a few dates' lift hours).
            $lead = !empty($entry['partial']) || (!$entry && empty($lifts['weekday']) && empty($lifts['byDay'])) ? 'nights posted so far' : 'select nights';
            $lead = ['open' => ucfirst($lead), 'not-yet' => "If it's open by then, " . $lead, 'closed' => 'In season, ' . $lead][$season];
            return $text ? ['now' => null, 'text' => $lead . ': ' . $text, 'dates' => null, 'season' => null] + $around : null;
        }
        if ($season === 'open' && self::waiting($entry, $today->format('Y-m-d')) && !$actual($today)) {
            return ['now' => null, 'text' => 'Not started yet, as of ' . Carbon::parse($entry['waiting'])->format('M j') . '. Planned: ' . str_replace('Nightly', 'nightly', implode(', ', $parts)), 'dates' => null, 'season' => null] + $around;
        }
        $runs = $season === 'open' ? LiftHours::runs($today, $actual, $usual, null) : [];
        $now = null;
        if ($runs && $runs[0]['today']) {
            $r = array_shift($runs);
            $lasts = $r['differs'] && $r['to'] !== $today->format('Y-m-d') ? ' through ' . Carbon::parse($r['to'])->format('M j') : null;
            $now = !$r['what'] && !$r['ends'] ? 'Over for this season' : ($r['what'] ? "Until {$r['what']}" . ($lasts ? " nightly{$lasts}" : ' tonight') : ($r['differs'] ? 'None' . ($lasts ?? ' tonight') : null));
            if (!$r['differs'] && $parts === ["Nightly until {$r['what']}"]) {
                $now = null;
            }
        }
        // "None" that runs on into summer is the end of the season, which has its own line.
        $runs = array_values(array_filter($runs, fn ($r) => $r['differs'] && ($r['what'] || $r['ends'])));
        return [
            'now' => $now,
            'text' => $prefix . ($prefix ? str_replace('Nightly', 'nightly', implode(', ', $parts)) : implode(', ', $parts)),
            'dates' => LiftHours::listed(array_map(fn ($r) => $r['what'] ? "{$r['dates']}: until {$r['what']}" : "none {$r['dates']}", $runs), 4),
        ] + $around;
    }

    /** Days of the week in words, from Monday: "Fri to Sun", "Thu to Mon", "Wed, Fri and Sun". */
    public static function daysText(array $days): string
    {
        $order = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];
        $on = array_values(array_intersect($order, $days));
        if ($on === ['mon', 'sun']) {
            return 'Sun and Mon';
        }
        // A run across the week's end (Thursday to Monday) reads better from its first day.
        if (count($on) >= 3 && count($on) < 7) {
            foreach (range(1, 6) as $i) {
                $turned = array_merge(array_slice($order, $i), array_slice($order, 0, $i));
                if (array_slice($turned, 0, count($on)) === array_values(array_intersect($turned, $days))) {
                    return ucfirst($turned[0]) . ' to ' . ucfirst($turned[count($on) - 1]);
                }
            }
        }
        return $on ? str_replace('Nightly', 'daily', self::days($on, $order)) : '';
    }

    /** "Nightly", "Wed to Sat", "Tue, Thu and Sat". */
    protected static function days(array $days, array $order): string
    {
        if (count($days) === 7) {
            return 'Nightly';
        }
        $label = fn ($d) => ucfirst($d);
        $idx = array_map(fn ($d) => array_search($d, $order, true), $days);
        $run = count($days) >= 3 && max($idx) - min($idx) === count($days) - 1;
        if ($run) {
            return $label($days[0]) . ' to ' . $label(end($days));
        }
        // Three or more in a row read as a run: "Mon to Thu and Sat".
        $parts = [];
        for ($i = 0; $i < count($days); $i = $j) {
            for ($j = $i + 1; $j < count($days) && $idx[$j] === $idx[$j - 1] + 1; $j++);
            $parts = array_merge($parts, $j - $i >= 3 ? [$label($days[$i]) . ' to ' . $label($days[$j - 1])] : array_map($label, array_slice($days, $i, $j - $i)));
        }
        return count($parts) > 1 ? implode(', ', array_slice($parts, 0, -1)) . ' and ' . end($parts) : $parts[0];
    }

    /**
     * "21:00" → ['hour' => 21, 'minute' => 0, 'label' => '9 PM'], or null for anything before 7 PM
     * (twilight sessions). Midnight is "00:00" and 1 AM "01:00": rated to the end of the evening.
     */
    protected static function time(?string $close): ?array
    {
        if (!$close || !preg_match('/^(\d{1,2}):(\d{2})$/', $close, $m)) {
            return null;
        }
        $hour = (int) $m[1];
        $minute = (int) $m[2];
        $past = $minute ? ':' . $m[2] : '';
        if ($hour <= 4 || ($hour === 23 && $minute === 59)) {
            return ['hour' => 23, 'minute' => 59, 'label' => $hour === 23 || ($hour === 0 && !$minute) ? 'midnight' : ($hour ?: 12) . $past . ' AM'];
        }
        return $hour < 19 || $hour > 23 ? null : ['hour' => $hour, 'minute' => $minute, 'label' => ($hour - 12) . $past . ' PM'];
    }
}
