<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

use Carbon\Carbon;
use AlbrightLabs\CanTheyMakeSnow\Models\Resort;

/**
 * Questions people ask about a resort's season, answered from SeasonFacts in one or two dated
 * sentences that can be quoted as they are: is it open today, its lifts' hours, its season, night
 * skiing, getting there without a car, sleeping in the lot, uphill skiing and how big it is. Each is null when we hold nothing that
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
            'overnight' => self::pair("Can you sleep in the parking lot at {$name}?", self::culture('overnight', $slug, $facts)),
            'uphill' => self::pair("Can you ski uphill at {$name}?", self::culture('uphill', $slug, $facts)),
            'size' => self::pair("How big is {$name}?", self::size($name, $size)),
        ]);
    }

    /** Its name in questions and answers: "Crystal Mountain (Michigan)" where two hills share one. */
    public static function name(string $name, ?string $state): string
    {
        return in_array($name, self::SHARED, true) ? $name . ' (' . (Resort::SUBDIVISION_NAMES[$state ?? ''] ?? $state) . ')' : $name;
    }

    /** Names two resorts share (a test keeps this right). */
    const SHARED = ['Crystal Mountain', 'Powder Ridge'];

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
        $say = SeasonFacts::dates($facts)['say'];
        $text = match ($kind) {
            null => null,
            'running' => "Yes. {$facts['status']['liftsOpen']} of {$facts['status']['liftsTotal']} lifts at {$name} " . ($facts['status']['liftsOpen'] === 1 ? 'was' : 'were') . " running at {$facts['status']['at']}, by its own lift report.",
            'idle' => "Not right now. No lifts at {$name} were running at {$facts['status']['at']}, by its own lift report. It's open for the season, so check with the resort.",
            'open' => match ($on['basis']) {
                'feed' => "Yes. {$name} is open for the season, by its own lift report.",
                'seen' => 'It should be open: ' . self::seenBy($name, $on['source'], $facts['season']['planned']['source'] ?? null) . ' showed it open on ' . self::date($on['seen']) . '.',
                default => self::openByDates($name, $facts),
            },
            'maybe' => "It may be. {$name} usually" . substr(rtrim(LiftHours::checkText($entry, $day), '.'), strlen('Usually')) . '.',
            'shut' => ($shut = LiftHours::closedText($entry, $day)) === 'Not open on ' . $day->format('M j') ? "Not today. {$name} is in season, but its lifts aren't running on " . $day->format('M j') . '.' : "Not today. {$shut}. {$name} is in season.",
            'unsure' => "We can't confirm it. " . self::unsure($name, $facts),
            'not-yet' => !empty($on['opens']) && $on['opens'] > $facts['date'] ? "Not yet. {$name} " . ($say['opens'] === 'tentative' ? 'tentatively plans' : 'plans') . ' to open on ' . Carbon::parse($on['opens'])->format('l, M j, Y') . '.'
                : (preg_match('/^(Closed for now|Not open yet).* as of (\w{3} \d+)$/', (string) $on['text'], $m)
                    ? ($m[1] === 'Closed for now' ? "Not today. {$name} opened this season and has closed again. As of {$m[2]} we found no reopening day." : "Not yet. {$name} hadn't opened as of {$m[2]}, and we found no opening day still to come.")
                    : "Not yet. {$name} hasn't opened for the season."),
            'closed' => match (true) {
                str_contains((string) $on['text'], 'usually opens') => "No. {$name} is closed for the season, and usually opens in June or July.",
                $on['text'] === 'Not running this winter' => "No. {$name} isn't running this winter, by a notice on its own site.",
                default => "No. {$name} is closed for the season.",
            },
        };
        if ($text === null) {
            return null;
        }
        if (in_array($kind, ['running', 'open'], true) && SeasonFacts::eveningOnly($facts)) {
            $text .= ' It runs in the evening only today.';
        } elseif (in_array($kind, ['running', 'open'], true) && LiftHours::dated($entry, $day) && ($today = LiftHours::on($entry, $day))) {
            // (Only hours posted for this very day: the usual ones are the next question's.)
            $text .= ' Its posted lift hours today are ' . LiftHours::label($today['open']) . ' to ' . LiftHours::label($today['close']) . '.';
        }
        return $text . ' (As of ' . $day->format('M j, Y') . '.)';
    }

    /** Ski reports that stand in where a resort's own site says nothing or can't be read. */
    const REPORTS = ['skicentral.com' => "SkiCentral's ski report", 'onthesnow.com' => "OnTheSnow's ski report", 'skiidaho.us' => 'Ski Idaho', 'skiutah.com' => "Ski Utah's report",
        'hauteurdeneige.com' => "Hauteur de Neige's ski report", 'uptravel.com' => "the Upper Peninsula tourism office's ski report"];

    /** Who showed it open: "OnTheSnow's ski report for Pats Peak", or "Pats Peak's own site". */
    protected static function seenBy(string $name, ?string $source, ?string $datesFrom = null): string
    {
        $of = fn (?string $url) => preg_replace('/^www\./', '', (string) parse_url((string) $url, PHP_URL_HOST));
        $host = $of($source);
        // (Another site than its dates', and none we know: a newspaper, say.)
        return isset(self::REPORTS[$host]) ? self::REPORTS[$host] . " for {$name}" : ($datesFrom && $of($datesFrom) !== $host ? "a report on {$name}" : "{$name}'s own site");
    }

    protected static function openByDates(string $name, array $facts): string
    {
        return 'It should be open: ' . self::when($name, $facts) . '.';
    }

    /** Why we can't say it's open. */
    protected static function unsure(string $name, array $facts): string
    {
        $check = (string) ($facts['on']['check'] ?? '');
        $d = SeasonFacts::dates($facts);
        return match (true) {
            (bool) preg_match('/found (no \w+ day) as of (\w{3} \d+)/', $check, $m) => "As of {$m[2]} we found {$m[1]} for {$name}, so check with the resort first.",
            str_contains($check, 'no lifts reported') => "{$name} planned to open on " . self::date($facts['season']['planned']['opens']) . ", and its lift report hasn't shown a lift running yet.",
            str_contains($check, 'closing day') => self::when($name, $facts) . ", and we haven't found its closing day.",
            !$d['closes'] => "We found nothing that says {$name} has opened, so check with the resort first.",
            default => 'We found ' . ($d['say']['closes'] === 'hours' ? "the end of {$name}'s posted lift hours" : "{$name}'s closing day") . ', ' . self::date($d['closes']) . ', but nothing that says it has opened.',
        };
    }

    /**
     * Its season as it's known, without a full stop: "Vail's published season is Nov 13, 2026 to Apr 18, 2027",
     * "Vail plans to open on ...", "Vail's posted lift hours run from ... to ...". Only days the resort gives
     * as its opening or closing day are called that.
     */
    protected static function when(string $name, array $facts): string
    {
        ['opens' => $opens, 'closes' => $closes, 'say' => $say] = SeasonFacts::dates($facts);
        [$from, $to] = [$opens ? self::date($opens) : null, $closes ? self::date($closes) : null];
        $ahead = $opens && $opens > $facts['date'];
        $over = $closes && $closes < $facts['date'];
        $end = match ($say['closes']) {
            'hours' => "posted lift hours run to {$to}",
            default => "{$say['closes']} closing day " . ($over ? 'was' : 'is') . " {$to}",
        };
        if (!$opens) {
            return "{$name}'s {$end}";
        }
        if ($closes && $say['opens'] === $say['closes']) {
            return match (true) {
                $say['opens'] === 'hours' => "{$name}'s posted lift hours run from {$from} to {$to}",
                $ahead && $say['opens'] === 'published' => "{$name} plans to open on {$from} and close on {$to}",
                default => "{$name}'s {$say['opens']} season is {$from} to {$to}",
            };
        }
        $start = match (true) {
            $say['opens'] === 'hours' => "{$name}'s posted lift hours start on {$from}",
            $ahead => "{$name} " . ($say['opens'] === 'tentative' ? 'tentatively ' : '') . "plans to open on {$from}",
            default => "{$name}'s {$say['opens']} opening day was {$from}",
        };
        return $start . ($closes ? ", and its {$end}" : '');
    }

    /** "Lifts at Vail usually run 8:30 AM to 4 PM. 8 AM to 4 PM daily through Jan 3. (Checked Dec 27, 2026.)" */
    public static function hours(string $name, array $facts): ?string
    {
        $h = $facts['hours'];
        if (!$h || !$h['text']) {
            return null;
        }
        $kind = SeasonFacts::open($facts);
        $today = Carbon::parse($facts['date']);
        [$lead, $rest] = preg_match("/^(Once it (?:re)?opens|In season|If it's open by then|If it's open): (.*)$/", $h['text'], $m) ? [$m[1], $m[2]] : [null, $h['text']];
        // Days without times: "daily through Jan 10 (times not published)".
        $rest = preg_replace('/^(.*?); times not published(.*)$/', '$1$2 (times not published)', $rest);
        // Hours for a few dates only: "Mar 5 to Mar 7: 9 AM to 4 PM".
        [$dates, $rest] = str_contains($rest, ': ') ? explode(': ', $rest, 2) : [null, $rest];
        $text = match (true) {
            $dates !== null => "{$name}'s lift hours for {$dates}" . ($lead && $lead !== 'In season' ? ", if it's open by then" : '') . ": {$rest}",
            str_starts_with((string) $lead, 'Once it') => 'Once ' . $name . substr($lead, strlen('Once it')) . ", its lifts run {$rest}",
            $lead === 'In season' => "In season, {$name}'s lifts run {$rest}",
            $lead !== null => "If {$name} is open, its lifts run {$rest}",
            $h['now'] === null && preg_match('/ through [A-Z][a-z]{2} \d+( \(|$)/', $rest) => "Lifts at {$name} run {$rest}",
            default => "Lifts at {$name} usually run {$rest}",
        };
        // (Nothing about today where we can't say it's open, unless these are its hours for this very day.)
        $now = in_array($kind, [null, 'unsure'], true) && !LiftHours::dated($facts['entry'], $today) ? null : self::dated($h['now'], $today);
        // (One lift can start later or stop sooner, and few resorts date every holiday week.)
        $care = !$dates ? 'Single lifts and holiday weeks can differ' : null;
        return self::sentences([$text, $now, $h['dates'], $h['access'], $care]) . self::checked($facts['entry']['checked'] ?? null);
    }

    /** Today's line with its date, so it stays true when it's quoted: "9 AM to 4 PM today" as "On Dec 30: 9 AM to 4 PM". */
    protected static function dated(?string $now, Carbon $today): ?string
    {
        if (!$now) {
            return null;
        }
        $day = $today->format('M j');
        return match (true) {
            (bool) preg_match('/^(\d.*) today$/', $now, $m) => "On {$day}: {$m[1]}",
            (bool) preg_match('/^(\d.*) daily through (.+)$/', $now, $m) => "{$day} to {$m[2]}: {$m[1]} daily",
            (bool) preg_match('/^Until (.*) tonight$/', $now, $m) => "On {$day}: until {$m[1]}",
            (bool) preg_match('/^Until (.*) nightly through (.+)$/', $now, $m) => "{$day} to {$m[2]}: until {$m[1]} nightly",
            default => preg_replace('/ (today|tonight)\b/', " on {$day}", $now),
        };
    }

    /** "Niseko United's published season is Nov 28, 2026 to May 5, 2027. Dates can move with the snow." */
    public static function season(string $name, array $facts): ?string
    {
        ['opens' => $opens, 'closes' => $closes] = SeasonFacts::dates($facts);
        if (!$opens && !$closes) {
            return null;
        }
        $kind = SeasonFacts::open($facts);
        $today = $facts['date'];
        $text = match (true) {
            // Ahead of its planned day.
            $opens && $opens > $today && $kind === 'running' => "{$name} planned to open on " . self::date($opens) . ' and is open already' . ($closes ? ', to ' . self::date($closes) : ''),
            default => self::when($name, $facts),
        } . '.';
        return $text . (!$closes ? " We haven't found a closing day." : '') . (!$closes || $closes >= $today ? ' Dates can move with the snow.' : '') . self::checked($facts['season']['planned']['checked'] ?? null);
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
        $now = in_array(SeasonFacts::open($facts), [null, 'unsure'], true) ? null : self::dated($n['now'], Carbon::parse($facts['date']));
        $nights = fn (string $t) => preg_replace('/^Nightly\b/', 'nightly', $t);
        $lead = match (true) {
            (bool) preg_match('/^(Once it (?:re)?opens): (.*)$/', $text, $m) => "Yes. {$m[1]}, {$name} has night skiing " . $nights($m[2]),
            (bool) preg_match('/^(Off for now|Not started yet), as of (\w{3} \d+)\. (.*)$/', $text, $m) => "Yes, but {$name}'s night skiing " . ($m[1] === 'Off for now' ? 'was off for now' : "hadn't started") . " as of {$m[2]}. {$m[3]}",
            str_starts_with($text, 'In season: ') => "Yes. In season, {$name} has night skiing " . $nights(substr($text, strlen('In season: '))),
            str_starts_with($text, 'Select nights: ') => "Yes. {$name} has night skiing on select nights: " . substr($text, strlen('Select nights: ')),
            (bool) preg_match('/^(Nights posted|If it|In season|Not started)/', $text) => "Yes. {$name} has night skiing. {$text}",
            default => "Yes. {$name} has night skiing " . $nights($text),
        };
        return self::sentences([$lead, $now, $n['dates'], $n['season'] ? "Regular nights run {$n['season']}" . self::notOn(NightSkiing::forSlug($slug), $facts['date']) : null]) . $checked;
    }

    /** ", except Jan 23, Jan 30 and Feb 6": the nights still to come that it won't run, when they're few enough to name. */
    protected static function notOn(?array $entry, string $today): string
    {
        $off = array_values(array_filter($entry['except'] ?? [], fn ($d) => $d >= $today));
        return $off && count($off) <= 6 ? ', except ' . ResortHub::listWords(array_map(fn ($d) => Carbon::parse($d)->format('M j'), $off)) : '';
    }

    public static function transport(array $facts): ?string
    {
        $t = $facts['transport'];
        // (Some entries only say what a car needs on the road up, or name a bus and not where it leaves from.)
        return $t && $t['public'] ? $t['public'] : null;
    }

    /** Sleeping in the lot or skiing uphill: the resort's own rule in the words of the page's list (SkiCulture), only where there is one. */
    protected static function culture(string $key, string $slug, array $facts): ?string
    {
        $f = SkiCulture::facts($slug, Carbon::parse($facts['date']))[$key] ?? null;
        if (!$f) {
            return null;
        }
        $say = SkiCulture::{$key}($f);
        return rtrim($say['answer'], '.') . '.' . ($say['text'] ? ' ' . $say['text'] : '') . self::checked($f['checked']);
    }

    /**
     * $size: ['vertical' => "1,891 ft (576 m)", 'base' => ..., 'summit' => ..., 'lifts' => 21, 'trails' => 155 (null in the Alps,
     * where runs are mapped in pieces), 'miles' => 73, 'runs' => "73 miles (117 km)"], each where we have it. The counts are OpenStreetMap's, and say so: volunteers map them, some hills barely.
     */
    public static function size(string $name, array $size): ?string
    {
        $lifts = $size['lifts'] ?? null;
        // Fewer runs than lifts, or hardly any length, is a map nobody has finished.
        $trails = $size['trails'] ?? null;
        $mapped = ($trails === null || $trails > max(1, $lifts ?? 0)) && ($size['miles'] ?? 0) >= 0.3 * max(1, $lifts ?? 0);
        $parts = array_filter([
            $lifts ? $lifts . ($lifts === 1 ? ' lift' : ' lifts') : null,
            $mapped && !empty($size['runs']) ? ($trails ? "{$trails} runs" : "{$size['runs']} of runs") : null,
        ]);
        if (!$parts) {
            return null;
        }
        // (Heights are the map's at the two points we forecast for: a resort's own vertical drop can be more.)
        $height = !empty($size['vertical']) && !empty($size['base']) && !empty($size['summit']) ? "By map elevations, {$name} rises {$size['vertical']}, from {$size['base']} at the base to {$size['summit']} at the summit. " : '';
        return $height . "OpenStreetMap shows " . ResortHub::listWords(array_values($parts))
            . ' there' . ($trails && $mapped && !empty($size['runs']) ? ", with {$size['runs']} of runs in all" : '') . '. The resort may give other figures.';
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
