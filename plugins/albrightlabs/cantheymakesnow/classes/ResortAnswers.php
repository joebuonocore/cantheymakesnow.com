<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

use Carbon\Carbon;

/**
 * Questions people ask about a resort's season, answered from SeasonFacts in one or two dated
 * sentences that can be quoted as they are: is it open today, its lifts' hours, its season, night
 * skiing, getting there without a car and how big it is. Each is null when we hold nothing that
 * answers it: never a guess, and never "no" for want of a fact. SnowReport::resortFaq() puts
 * them on the page.
 */
class ResortAnswers
{
    /** Every answer we have: [key => ['q' => question, 'a' => answer]]. $size: see size(). */
    public static function all(string $name, string $slug, array $facts, array $size = []): array
    {
        return array_filter([
            'open' => self::pair("Is {$name} open today?", self::open($name, $facts)),
            'hours' => self::pair("What time do the lifts run at {$name}?", self::hours($name, $facts)),
            'season' => self::pair("When does {$name} open and close for the season?", self::season($name, $facts)),
            'night' => self::pair("Does {$name} have night skiing?", self::night($name, $slug, $facts)),
            'transport' => self::pair("How do you get to {$name} without a car?", self::transport($facts)),
            'size' => self::pair("How big is {$name}?", self::size($name, $size)),
        ]);
    }

    protected static function pair(string $q, ?string $a): ?array
    {
        return $a === null ? null : ['q' => $q, 'a' => $a];
    }

    /** "Yes. 14 of 22 lifts were running at 9:05 AM, by its own lift report. (As of Dec 30, 2026.)" */
    public static function open(string $name, array $facts): ?string
    {
        $kind = SeasonFacts::open($facts);
        $day = Carbon::parse($facts['date']);
        $on = $facts['on'];
        $entry = $facts['entry'];
        $text = match ($kind) {
            null => null,
            'running' => "Yes. {$facts['status']['liftsOpen']} of {$facts['status']['liftsTotal']} lifts at {$name} were running at {$facts['status']['at']}, by its own lift report.",
            'open' => match ($on['basis']) {
                'feed' => "Yes. {$name} is open for the season, by its own lift report.",
                'seen' => 'It should be open: ' . self::seenBy($name, $on['source']) . ' showed it open on ' . self::date($on['seen']) . '.',
                default => self::openByDates($name, $facts),
            },
            'maybe' => "It may be. {$name} usually" . substr(rtrim(LiftHours::checkText($entry, $day), '.'), strlen('Usually')) . '.',
            'shut' => 'Not today. ' . LiftHours::closedText($entry, $day) . ". {$name} is open for the season.",
            'unsure' => "We can't confirm it. {$name} had given no opening day" . (preg_match('/as of (\w{3} \d+)/', $on['check'], $m) ? " as of {$m[1]}" : '') . ', so check with the resort first.',
            'not-yet' => !empty($on['opens']) && $on['opens'] > $facts['date'] ? "Not yet. {$name} plans to open on " . Carbon::parse($on['opens'])->format('l, M j, Y') . '.'
                : (preg_match('/as of (\w{3} \d+)$/', (string) $on['text'], $m) ? "Not yet. {$name} had given no opening day as of {$m[1]}." : "Not yet. {$name} hasn't opened for the season."),
            'closed' => str_contains((string) $on['text'], 'usually opens') ? "No. {$name} is closed for the season, and usually opens in June or July." : "No. {$name} is closed for the season.",
        };
        if ($text === null) {
            return null;
        }
        if (in_array($kind, ['running', 'open'], true) && ($today = LiftHours::on($entry, $day))) {
            $text .= ' Its lifts run ' . LiftHours::label($today['open']) . ' to ' . LiftHours::label($today['close']) . ' today.';
        }
        return $text . ' (As of ' . $day->format('M j, Y') . '.)';
    }

    /** Ski reports that stand in where a resort's own site says nothing or can't be read. */
    const REPORTS = ['skicentral.com' => "SkiCentral's ski report", 'onthesnow.com' => "OnTheSnow's ski report", 'skiidaho.us' => 'Ski Idaho', 'skiutah.com' => "Ski Utah's report"];

    /** Who showed it open: "OnTheSnow's ski report for Pats Peak", or "Pats Peak's own site". */
    protected static function seenBy(string $name, ?string $source): string
    {
        $host = preg_replace('/^www\./', '', (string) parse_url((string) $source, PHP_URL_HOST));
        return isset(self::REPORTS[$host]) ? self::REPORTS[$host] . " for {$name}" : "{$name}'s own site";
    }

    protected static function openByDates(string $name, array $facts): string
    {
        ['opens' => $opens, 'closes' => $closes] = SeasonFacts::dates($facts);
        return 'It should be open: ' . match (true) {
            $opens && $closes => "{$name}'s published season is " . self::date($opens) . ' to ' . self::date($closes),
            (bool) $opens => "{$name}'s published opening day was " . self::date($opens),
            (bool) $closes => "{$name}'s published closing day is " . self::date($closes),
            default => "{$name} is in season",
        } . '.';
    }

    /** "Lifts at Vail usually run 8:30 AM to 4 PM. 8 AM to 4 PM daily through Jan 3. (Checked Dec 27, 2026.)" */
    public static function hours(string $name, array $facts): ?string
    {
        $h = $facts['hours'];
        if (!$h || !$h['text']) {
            return null;
        }
        [$lead, $rest] = str_contains($h['text'], ': ') ? explode(': ', $h['text'], 2) : [null, $h['text']];
        $text = match (true) {
            $lead === 'Once it opens' => "Once {$name} opens, its lifts run {$rest}",
            $lead === 'In season' => "In season, {$name}'s lifts run {$rest}",
            $lead !== null => "Published lift hours at {$name}: " . lcfirst($h['text']), // dated ones only
            $h['now'] === null && preg_match('/ through [A-Z][a-z]{2} \d+$/', $h['text']) => "Lifts at {$name} run {$h['text']}",
            default => "Lifts at {$name} usually run {$h['text']}",
        };
        // "Today: 9 AM to 4 PM", or "Right now: 8 AM to 4 PM daily through Jan 3".
        $now = $h['now'] && ctype_digit($h['now'][0]) ? (str_ends_with($h['now'], ' today') ? 'Today: ' . substr($h['now'], 0, -6) : "Right now: {$h['now']}") : $h['now'];
        return self::sentences([$text, $now, $h['dates'], $h['access']]) . self::checked($facts['entry']['checked'] ?? null);
    }

    /** "Niseko United's published season is Nov 28, 2026 to May 5, 2027. Dates can move with the snow." */
    public static function season(string $name, array $facts): ?string
    {
        ['opens' => $opens, 'closes' => $closes] = SeasonFacts::dates($facts);
        if (!$opens && !$closes) {
            return null;
        }
        $today = $facts['date'];
        // Its planned day came, and by its lift report it hasn't opened.
        $late = $opens && $opens <= $today && ($facts['on']['state'] ?? null) === 'not-yet';
        $text = match (true) {
            $late => "{$name} planned to open on " . self::date($opens) . ', and by its lift report it hasn\'t yet.' . ($closes ? ' Its published closing day is ' . self::date($closes) . '.' : ''),
            $opens && $closes && $opens > $today => "{$name} plans to open on " . self::date($opens) . ' and close on ' . self::date($closes) . '.',
            $opens && $closes => "{$name}'s published season is " . self::date($opens) . ' to ' . self::date($closes) . '.',
            $opens && $opens > $today => "{$name} plans to open on " . self::date($opens) . ". We haven't found a closing day.",
            (bool) $opens => "{$name}'s published opening day was " . self::date($opens) . ". We haven't found a closing day.",
            $closes < $today => "{$name}'s published closing day was " . self::date($closes) . '.',
            default => "{$name}'s published closing day is " . self::date($closes) . '.',
        };
        return $text . (!$closes || $closes >= $today ? ' Dates can move with the snow.' : '') . self::checked($facts['season']['planned']['checked'] ?? null);
    }

    /** "Yes. Camelback Resort has night skiing nightly until 9 PM." Or "No" where we looked and found none; null where we don't know. */
    public static function night(string $name, string $slug, array $facts): ?string
    {
        $n = $facts['night'];
        if (!$n) {
            $none = NightSkiing::all()['none'][$slug] ?? null;
            return $none ? "No. We found no night skiing listed for {$name}." . self::checked($none['checked'] ?? null) : null;
        }
        $checked = self::checked(NightSkiing::forSlug($slug)['checked'] ?? null);
        if ($n['now'] === 'Over for this season') {
            return "Yes, but {$name}'s night skiing is over for this season.{$checked}";
        }
        $text = (string) $n['text'];
        $nights = fn (string $t) => preg_replace('/^Nightly\b/', 'nightly', $t);
        $lead = match (true) {
            str_starts_with($text, 'Once it opens: ') => "Yes. Once it opens, {$name} has night skiing " . $nights(substr($text, strlen('Once it opens: '))),
            str_starts_with($text, 'In season: ') => "Yes. In season, {$name} has night skiing " . $nights(substr($text, strlen('In season: '))),
            str_starts_with($text, 'Select nights: ') => "Yes. {$name} has night skiing on select nights: " . substr($text, strlen('Select nights: ')),
            (bool) preg_match('/^(Nights posted|If it|In season|Not started)/', $text) => "Yes. {$name} has night skiing. {$text}",
            default => "Yes. {$name} has night skiing " . $nights($text),
        };
        return self::sentences([$lead, $n['now'], $n['dates'], $n['season'] ? "Regular nights run {$n['season']}" : null]) . $checked;
    }

    public static function transport(array $facts): ?string
    {
        $t = $facts['transport'];
        return $t ? self::sentences([$t['text'], $t['total']]) : null;
    }

    /** $size: ['vertical' => "1,891 ft (576 m)", 'base' => ..., 'summit' => ..., 'lifts' => 21, 'trails' => 155, 'runs' => "73 miles (117 km)"], each where we have it. */
    public static function size(string $name, array $size): ?string
    {
        $parts = array_filter([
            !empty($size['vertical']) ? "{$size['vertical']} of vertical" : null,
            !empty($size['lifts']) ? $size['lifts'] . ($size['lifts'] === 1 ? ' lift' : ' lifts') : null,
            !empty($size['trails']) ? $size['trails'] . ($size['trails'] === 1 ? ' trail' : ' trails') : null,
            !empty($size['runs']) ? "{$size['runs']} of runs" : null,
        ]);
        // Its height alone is on the page already; "how big" takes lifts or runs.
        if (empty($size['lifts']) && empty($size['trails']) && empty($size['runs'])) {
            return null;
        }
        return "{$name} has " . ResortHub::listWords(array_values($parts)) . '.'
            . (!empty($size['base']) && !empty($size['summit']) ? " Its base is at {$size['base']} and its summit at {$size['summit']}." : '');
    }

    protected static function sentences(array $parts): string
    {
        return implode(' ', array_map(fn ($p) => rtrim(ucfirst($p), '.') . '.', array_filter($parts)));
    }

    /** "Dec 30, 2026". */
    protected static function date(string $ymd): string
    {
        return Carbon::parse($ymd)->format('M j, Y');
    }

    /** " (Checked Dec 27, 2026.)", the day we last read it at the source, where we noted it. */
    protected static function checked(?string $ymd): string
    {
        return $ymd ? ' (Checked ' . self::date($ymd) . '.)' : '';
    }
}
