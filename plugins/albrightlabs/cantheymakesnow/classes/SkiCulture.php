<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

use Carbon\Carbon;

/**
 * What a resort says about sleeping in its lot, camping, parking, uphill skiing, dogs, your own
 * lunch, grills, its pond skim and cheap places to stay, from data/ski-culture.json (researched and
 * read twice: docs/resort-facts/RUN-CULTURE.md). US and Canada so far.
 *
 * A wrong answer can get someone towed, turned away or hurt, so (tests keep these):
 *  - who a "yes" is for is always said, and an RV rule never reads as one for cars;
 *  - no rule reads "ask the resort first", never as a yes or a no (and never as "they publish none":
 *    some sites refuse us, some rules were too old to use), and overnight parking that
 *    says nothing about sleeping ('park') isn't a yes;
 *  - uphill is a policy, never "open";
 *  - a price names its season and goes after 12 months without a recheck, the whole fact after 18;
 *  - a pond skim goes the day after it ('ends', when it runs for days).
 *
 * File: {"resorts": {slug: {overnight, camp: [...], parking, uphill, dogs, lunch, grills, skim, stays: [...]}}},
 * each with its source and checked (Y-m-d); fields as in RUN-CULTURE.md. Hostels from OpenStreetMap are
 * apart, in data/map-hostels.json (ctms:import-hostels): nobody has checked those.
 */
class SkiCulture
{
    /** How long "suspended" leads the answer: after that the policy does, and the text still gives the day it was suspended. */
    const PAUSED_DAYS = 21;
    const PRICE_MONTHS = 12;
    const FACT_MONTHS = 18;
    const SILENT = ['overnight' => 'sleeping in the lot', 'uphill' => 'uphill skiing'];

    protected static ?array $data = null;
    protected static ?array $hostels = null;

    public static function all(): array
    {
        return self::$data ??= self::read('ski-culture');
    }

    public static function hostels(): array
    {
        return self::$hostels ??= self::read('map-hostels');
    }

    protected static function read(string $file): array
    {
        $json = json_decode((string) @file_get_contents(dirname(__DIR__) . "/data/{$file}.json"), true);
        return (is_array($json) ? $json : []) + ['resorts' => [], 'checked' => null];
    }

    /** Tests: use this data instead of the files (null goes back to them). */
    public static function use(?array $data, ?array $hostels = null): void
    {
        self::$data = $data === null ? null : $data + ['resorts' => []];
        self::$hostels = $data === null ? null : ($hostels ?? []) + ['resorts' => [], 'checked' => null];
    }

    /** A resort's facts that are still good on a day: too old ones left out, and old prices. */
    public static function facts(?string $slug, ?Carbon $today = null): array
    {
        $today = ($today ?? Carbon::now('America/New_York'))->toDateString();
        $since = fn (int $months) => Carbon::parse($today)->subMonthsNoOverflow($months)->toDateString();
        [$prices, $facts] = [$since(self::PRICE_MONTHS), $since(self::FACT_MONTHS)];
        $keep = function (array $f) use ($prices, $facts, $today) {
            if (empty($f['source']) || ($f['checked'] ?? '') < $facts || (!empty($f['date']) && ($f['ends'] ?? $f['date']) < $today)) {
                return null;
            }
            if (!empty($f['paused']) && $f['checked'] < Carbon::parse($today)->subDays(self::PAUSED_DAYS)->toDateString()) {
                $f['paused'] = false;
                $f['was'] = $f['checked'];
            }
            if ($f['checked'] < $prices) {
                if (($f['cost'] ?? 'free') !== 'free') {
                    $f['cost'] = null;
                    $f['paid'] = true;
                }
                // (And the sentences that name one.)
                foreach (['detail', 'when'] as $k) {
                    $f[$k] = trim(implode(' ', preg_grep('/\$\d/', preg_split('/(?<=[.;])\s+/', $f[$k] ?? ''), PREG_GREP_INVERT)), ' ;') ?: null;
                }
            }
            return $f;
        };
        $out = [];
        foreach (self::all()['resorts'][$slug ?? ''] ?? [] as $key => $f) {
            $f = array_is_list($f) ? array_values(array_filter(array_map($keep, $f))) : $keep($f);
            if ($f) {
                $out[$key] = $f;
            }
        }
        return $out;
    }

    /**
     * The resort page's list, or null when we have nothing at all: rows of ['key', 'name', 'answer', 'text',
     * 'links' => [['name', 'url', 'text']], 'source', 'checked'], and 'map' (hostels nobody has checked).
     */
    public static function summary(?string $slug, ?Carbon $today = null): ?array
    {
        $f = self::facts($slug, $today);
        // (A place we've confirmed isn't listed again as one we haven't.)
        $seen = array_map(fn ($s) => self::plainName($s['name']), $f['stays'] ?? []);
        $map = [];
        foreach (self::hostels()['resorts'][$slug ?? ''] ?? [] as $h) {
            if (!in_array($plain = self::plainName($h['name']), $seen, true) && count($map) < 3) {
                $map[] = $h;
                $seen[] = $plain;
            }
        }
        if (!$f && !$map) {
            return null;
        }
        $row = fn (string $key, string $name, ?array $say, array $fact) => $say ? $say + ['key' => $key, 'name' => $name, 'links' => [], 'source' => $fact['source'], 'checked' => $fact['checked']] : null;
        $places = fn (string $key, string $name, array $list, callable $say) => $list ? ['key' => $key, 'name' => $name, 'answer' => null, 'text' => null, 'source' => null, 'checked' => min(array_column($list, 'checked')),
            'links' => array_map(fn ($p) => ['name' => $p['name'], 'url' => $p['source'], 'text' => $say($p)], $list)] : null;
        $rows = array_values(array_filter([
            isset($f['overnight']) ? $row('overnight', 'Sleeping in the lot', self::overnight($f['overnight']), $f['overnight']) : null,
            $places('camp', 'Winter camping', $f['camp'] ?? [], [self::class, 'campText']),
            isset($f['parking']) ? $row('parking', 'Parking', self::parking($f['parking']), $f['parking']) : null,
            isset($f['uphill']) ? $row('uphill', 'Uphill skiing', self::uphill($f['uphill']), $f['uphill']) : null,
            isset($f['dogs']) ? $row('dogs', 'Dogs', self::allowed($f['dogs'], ['yes' => 'Allowed', 'limited' => 'With limits', 'no' => 'Not allowed']), $f['dogs']) : null,
            isset($f['lunch']) ? $row('lunch', 'Your own lunch', self::allowed($f['lunch'], ['yes' => 'Fine to eat inside', 'limited' => 'With limits', 'no' => 'Not inside']), $f['lunch']) : null,
            isset($f['grills']) ? $row('grills', 'Grills and tailgating', self::allowed($f['grills'], ['yes' => 'Allowed', 'limited' => 'With limits', 'no' => 'Not allowed']), $f['grills']) : null,
            isset($f['skim']) ? $row('skim', 'Yearly event', self::skim($f['skim']), $f['skim']) : null,
            $places('stays', 'Cheap stays', $f['stays'] ?? [], [self::class, 'stayText']),
        ]));
        // What we have no rule on, in one line at the end.
        $silent = array_diff_key(self::SILENT, $f);
        if ($rows && $silent) {
            $rows[] = ['key' => 'silent', 'name' => 'Ask first', 'answer' => null, 'text' => "We don't have a current rule we're sure of for " . implode(' or ', $silent) . '. Ask the resort.', 'links' => [], 'source' => null, 'checked' => null];
        }
        $rows = array_map(fn ($r) => $r + ['host' => $r['source'] ? preg_replace('/^www\./', '', (string) parse_url($r['source'], PHP_URL_HOST)) : null], $rows);
        $map = array_map(fn ($h) => $h + ['url' => null, 'away' => 'about ' . self::miles($h['miles']) . ' away'], $map);
        return ['rows' => $rows, 'map' => $map, 'mapChecked' => self::hostels()['checked'], 'known' => (bool) $f];
    }

    /** ['answer' => "Yes, in an RV or camper van, with a booking", 'text' => the rest]. */
    public static function overnight(array $f): array
    {
        $rest = [self::cost($f), !empty($f['nights']) ? 'Up to ' . self::nights($f['nights']) : null, $f['detail'] ?? null, self::comforts($f), self::season($f)];
        return match ($f['lot']) {
            'yes' => ['answer' => 'Yes, in ' . self::who($f) . (($f['booking'] ?? null) === true ? ', with a booking' : ''), 'text' => self::join([self::whoNot($f), ...$rest])],
            'ask' => ['answer' => 'Only with permission', 'text' => self::join($rest)],
            'park' => ['answer' => 'Ask first', 'text' => self::join(["You can leave a vehicle overnight, but the resort doesn't say you may sleep in it", ...$rest])],
            default => self::lead('No', self::join([$f['detail'] ?? null, self::season($f)])),
        };
    }

    protected static function nights(int $n): string
    {
        return $n . ($n === 1 ? ' night' : ' nights');
    }

    /**
     * An answer and its text, without saying it twice: "No" and "No overnight parking in any lot. Towed if you do."
     * become "No overnight parking in any lot" and "Towed if you do."
     */
    protected static function lead(?string $answer, ?string $text): array
    {
        $same = ['No' => self::SAYS_NO, 'Not allowed' => self::SAYS_NO, 'Not inside' => self::SAYS_NO, 'Free' => '/^Free (in|at|on|for|all|except|parking|day|with|until|after|lots?|everywhere)\b|^[^.;]*\b([Ll]ots?|[Pp]arking)\b[^.;]*\b(is|are) free\b/',
            'Allowed' => '/^[^.;]*\b(is|are) (allowed|welcome|permitted)\b/i'][strtok((string) $answer, ',(') ?: ''] ?? null;
        if ($same && $text && !str_contains($answer, ',') && preg_match($same, $text)) {
            [$first, $rest] = self::firstSentence($text);
            return ['answer' => rtrim($first, '.'), 'text' => $rest];
        }
        return ['answer' => $answer, 'text' => $text];
    }

    /** A sentence that is a no by itself. */
    const SAYS_NO = '/^(No(ne|t|)\b|[^.;]*(\bnot|\bnever|n\'t) (allowed|permitted)\b|[^.;]*\b(banned|prohibited|prohibits|forbidden|barred)\b)/i';

    /** [the first sentence, the rest or null]; "Dec. 25", "Mt. Abram" and "St. Mary" don't end one. */
    protected static function firstSentence(string $text): array
    {
        $parts = preg_split('/(?<=[.!?])(?<!\bMt\.)(?<!\bSt\.)(?<!\bDec\.)(?<!\bJan\.)(?<!\bFeb\.)(?<!\bMar\.)(?<!\bApr\.)(?<!\bNov\.)(?<!\bOct\.)\s+(?=[\p{Lu}\d])/u', $text, 2);
        return [$parts[0], $parts[1] ?? null];
    }

    /** "an RV or camper van", "a car, RV or camper van", "a car, or a tent", "a camper van" (vanOnly). */
    public static function who(array $f): string
    {
        $rv = ($f['rv'] ?? null) === true;
        $car = ($f['car'] ?? null) === true;
        $tent = ($f['tent'] ?? null) === true;
        $rv = $rv ? (!empty($f['vanOnly']) ? 'camper van' : 'RV or camper van') : null;
        $in = $rv ? ($car ? "a car" . ($rv === 'camper van' ? " or {$rv}" : ", {$rv}") : ($rv === 'camper van' ? "a {$rv}" : "an {$rv}")) : ($car ? 'a car' : '');
        return $tent ? ($in ? $in . ', or a tent' : 'a tent') : $in;
    }

    /** Who a yes isn't for, or doesn't mention: the part people get wrong. */
    protected static function whoNot(array $f): ?string
    {
        $car = $f['car'] ?? null;
        $tents = ($f['tent'] ?? null) === false ? 'No tents' : null;
        if ($car === false) {
            return $tents ? 'Not in an ordinary car or a tent' : 'Not in an ordinary car';
        }
        return self::join([$car === null ? (!empty($f['vanOnly']) ? "The rule doesn't mention RVs or ordinary cars, so ask first" : "The rule doesn't say you can sleep in an ordinary car, so ask first")
            : (($f['rv'] ?? null) === null && $car === true ? "The rule doesn't mention RVs, so ask first" : null), $tents]);
    }

    /** "$49 a night (2026–27)", or that it costs something once the price is too old to give. */
    protected static function cost(array $f, string $free = 'Free'): ?string
    {
        if (!empty($f['paid'])) {
            return 'It charges for this, so check the price';
        }
        $cost = $f['cost'] ?? null;
        return $cost === null ? null : ($cost === 'free' ? $free : ucfirst($cost) . ' (' . self::years($f['costSeason']) . ')');
    }

    /** "Toilets and showers, no hookups". */
    protected static function comforts(array $f): ?string
    {
        $with = $without = [];
        $said = ['toilets' => '/toilet|restroom|washroom|bathroom|outhouse/i', 'showers' => '/shower/i', 'hookups' => '/hookup|power|electric|\bamp\b/i'];
        foreach ($said as $k => $already) {
            if (isset($f[$k]) && !preg_match($already, $f['detail'] ?? '')) {
                $f[$k] ? $with[] = $k : $without[] = $k;
            }
        }
        $no = $without ? 'no ' . ResortHub::listWords($without, 'or') : null;
        return $with ? ucfirst(ResortHub::listWords($with)) . ($no ? ", {$no}" : '') : ($no ? ucfirst($no) : null);
    }

    /** When the page is an older winter's: said, so nobody takes it for this one's. */
    protected static function season(array $f): ?string
    {
        return !empty($f['page']) && $f['page'] < self::winterOf($f['checked']) ? 'From its ' . self::years($f['page']) . ' page' : null;
    }

    /** The winter a day belongs to: "2026-27" from August on. */
    protected static function winterOf(string $ymd): string
    {
        $y = (int) substr($ymd, 0, 4) - ((int) substr($ymd, 5, 2) < 8 ? 1 : 0);
        return $y . '-' . substr((string) ($y + 1), 2);
    }

    protected static function years(string $season): string
    {
        return str_replace('-', '–', $season);
    }

    /** After its name and a colon: "at the resort, for an RV or camper van, with a booking. $20 a night (2026–27). ..." */
    public static function campText(array $p): string
    {
        $who = self::who($p);
        return self::afterName(self::join([
            ($p['by'] === 'resort' ? 'At the resort' : (!empty($p['miles']) ? 'About ' . self::miles($p['miles']) . ' away' : 'Nearby')) . ($who ? ", for {$who}" : '') . (($p['booking'] ?? null) === true ? ', with a booking' : ''),
            self::cost($p), $p['detail'] ?? null, self::comforts($p), self::season($p)]));
    }

    public static function stayText(array $p): string
    {
        // ("Hostel" only when neither its name nor the rest says so.)
        $kind = preg_match('/\b' . $p['kind'] . '|\bhostel|\bauberge/iu', $p['name'] . ' ' . ($p['detail'] ?? '')) ? null : $p['kind'];
        $where = $p['by'] === 'resort' ? 'run by the resort' : (!empty($p['miles']) ? 'about ' . self::miles($p['miles']) . ' away' : null);
        return self::afterName((string) self::join([implode(', ', array_filter([$kind, $where])) ?: null, self::cost($p), $p['detail'] ?? null, self::season($p)]));
    }

    /** After a colon: our own opening words in lower case; anything else may start with a name. */
    protected static function afterName(string $text): string
    {
        return preg_match('/^(At the resort|Nearby|About \d|Run by the resort|Hostel|Bunkhouse|Dorm|Lodge)\b/', $text) ? lcfirst($text) : $text;
    }

    /** A hostel's name without what varies: "The Urban Retreat Hostel" and "Urban Retreat Hostel" are one. */
    protected static function plainName(string $name): string
    {
        $words = preg_split('/[^a-z0-9]+/', \Illuminate\Support\Str::ascii(mb_strtolower($name)), -1, PREG_SPLIT_NO_EMPTY);
        $words = array_filter($words, fn ($w) => !preg_match('/^(the|hi|hostel|hostels|hostelling|internation+ale?|auberge|de|la|le|jeunesse|lodge|inn|and|backpackers?|wilderness|alpine|centre|center)$/', $w));
        return implode(' ', $words) ?: mb_strtolower($name);
    }

    /** "4 miles (6 km)". */
    public static function miles(int|float $miles): string
    {
        $n = max(1, (int) round($miles));
        return $n . ($n === 1 ? ' mile' : ' miles') . ' (' . (int) round($n * 1.609) . ' km)';
    }

    public static function parking(array $f): ?array
    {
        $reserve = ['always' => 'reservation needed', 'some' => 'reservation needed on some days or in some lots', 'none' => 'no reservation needed'][$f['reserve'] ?? ''] ?? null;
        $cost = self::cost($f);
        // (A long price takes the bold alone; the reservation starts the text.)
        $apart = $cost && $reserve && mb_strlen($cost) > 40;
        $said = $apart && preg_match('/reserv|\bbook/i', $f['detail'] ?? '');
        $answer = $cost && $reserve && !$apart ? "{$cost}, {$reserve}" : ($cost ?? ($reserve ? ucfirst($reserve) : null));
        $text = self::join([$apart && !$said ? ['always' => 'You need a reservation', 'some' => 'Some days or lots need a reservation', 'none' => 'No reservation needed'][$f['reserve']] : null, $f['detail'] ?? null, self::season($f)]);
        return $answer || $text ? self::lead($answer, $text) : null;
    }

    public static function uphill(array $f): array
    {
        if (in_array($f['allowed'], ['no', 'ask'], true)) {
            return self::lead(self::uphillAnswer($f), self::join([$f['allowed'] === 'ask' ? $f['when'] ?? null : null, $f['detail'] ?? null, self::season($f)]));
        }
        $status = $f['status'] ?? null;
        $link = $status && str_starts_with($status, 'http') ? $status : null;
        return [
            'answer' => self::uphillAnswer($f),
            // (Its hours and price say nothing while it's suspended.)
            'text' => self::join([...(!empty($f['paused']) ? [] : [self::freePass($f) ? null : self::cost($f, 'No charge'), $f['when'] ?? null]), $f['detail'] ?? null, self::season($f),
                self::CLOSES . ($status && !$link && !str_contains($f['detail'] ?? '', $status) ? ": {$status}" : '')]),
            'links' => $link ? [['name' => "Today's status", 'url' => $link, 'text' => null]] : [],
        ];
    }

    const CLOSES = 'Routes close for grooming and avalanche work, so check before every trip';

    protected static function freePass(array $f): bool
    {
        return ($f['pass'] ?? null) === true && ($f['cost'] ?? null) === 'free' && empty($f['only']);
    }

    /** "Allowed with limits, for season pass holders only". ('only': 'season', or 'uphill' where a lift ticket doesn't count; 'paused': true while the policy page says nobody may.) */
    public static function uphillAnswer(array $f): string
    {
        if (!empty($f['paused'])) {
            return 'Suspended when we checked, on ' . Carbon::parse($f['checked'])->format('M j, Y');
        }
        $with = match (true) {
            in_array($f['allowed'], ['no', 'ask'], true) => '',
            ($f['only'] ?? null) === 'season' => ', for season pass holders only',
            ($f['only'] ?? null) === 'uphill' => ", with an uphill ticket (a lift ticket doesn't count)",
            self::freePass($f) => ', with a free uphill pass',
            isset($f['pass']) => $f['pass'] ? ', with a pass or ticket' : ', no pass needed',
            default => '',
        };
        return ['yes' => 'Allowed', 'limited' => 'Allowed with limits', 'ask' => 'Only with permission', 'no' => 'Not allowed'][$f['allowed']] . $with;
    }

    /**
     * The quick answer, in a sentence or two that name the resort. The section above it has the rest.
     * $key: 'overnight' or 'uphill'.
     */
    public static function quick(string $key, array $f, string $name): string
    {
        $first = !empty($f['detail']) ? self::firstSentence($f['detail'])[0] : null;
        // Not a second plain "no", but always the exception, wherever the text gives it; else by whose rule.
        $why = $first && !preg_match(self::SAYS_NO, $first) ? $first : null;
        for ($rest = $f['detail'] ?? null; !$why && $rest;) {
            [$one, $rest] = self::firstSentence($rest);
            $why = preg_match('/\b(except|only|unless|apart from|limited to|case by case|guests|canyon|rule)\b/i', $one) ? $one : null;
        }
        if ($key === 'overnight') {
            return self::join(match ($f['lot']) {
                'yes' => ["Yes. {$name} lets you stay overnight in " . self::who($f) . (($f['booking'] ?? null) === true ? ', with a booking' : '') . (!empty($f['nights']) ? ', for up to ' . self::nights($f['nights']) : ''),
                    ($cost = self::cost($f)) ? (preg_match('/^(C?\$)/', $cost) ? "It costs {$cost}" : $cost) : null, self::whoNot($f)],
                'ask' => ["Only with permission from {$name}", $why],
                'park' => ["Ask first. {$name} lets you leave a vehicle overnight, but doesn't say you may sleep in it", self::cost($f), $first],
                default => ["No, {$name} doesn't allow it", $why],
            });
        }
        if (!empty($f['paused'])) {
            return self::join(["Not when we checked, on " . Carbon::parse($f['checked'])->format('M j, Y') . ": {$name} had suspended it", 'Check its policy page before every trip']);
        }
        return self::join(match ($f['allowed']) {
            'no' => ["No, {$name} doesn't allow uphill skiing", $why],
            'ask' => ["Only with permission from {$name}", $f['when'] ?? null, $why],
            default => [($f['allowed'] === 'yes' ? 'Yes' : 'Yes, with limits') . ". {$name} allows uphill skiing" . substr(self::uphillAnswer($f), strlen($f['allowed'] === 'yes' ? 'Allowed' : 'Allowed with limits')), $f['when'] ?? null, !empty($f['was']) ? 'It was suspended when we checked, on ' . Carbon::parse($f['was'])->format('M j, Y') : null, self::CLOSES],
        });
    }

    /** A row of the list pages (ResortLists' lot, camp and skin), in words: who, cars (the part of a yes people get wrong), cost, text, says (no, or ask first) and camps, and up's pass, cost, text and says. */
    public static function listed(array $row): array
    {
        $says = fn (array $say) => self::join([$say['answer'], $say['text']]);
        $out = ['camps' => array_map(fn ($p) => ['name' => $p['name'], 'url' => $p['source'], 'text' => self::campText($p)], $row['camp'] ?? [])];
        if ($f = $row['lot'] ?? null) {
            $out += $f['lot'] !== 'yes' ? ['says' => $f['lot'] === 'park' ? self::overnight($f)['text'] : $says(self::overnight($f))] : ['who' => ucfirst(self::who($f)), 'cars' => !empty($f['vanOnly']) ? 'ask about RVs and cars' : (($f['car'] ?? null) === true && ($f['rv'] ?? null) === null ? 'ask about RVs' : null) ?? ['' => 'ask about cars', 0 => 'not in a car', 1 => null][isset($f['car']) ? (int) $f['car'] : ''], 'cost' => self::cost($f), 'text' => self::join([
                ($f['booking'] ?? null) === true ? 'Book ahead' : null, !empty($f['nights']) ? 'Up to ' . self::nights($f['nights']) : null,
                ($f['tent'] ?? null) === false ? 'No tents' : null, $f['detail'] ?? null, self::comforts($f), self::season($f)])];
        }
        if ($f = $row['skin'] ?? null) {
            $pass = match (true) {
                !empty($f['paused']) => 'Suspended',
                $f['allowed'] === 'ask' => 'Permission',
                ($f['only'] ?? null) === 'season' => 'Season pass only',
                ($f['only'] ?? null) === 'uphill' => 'Uphill ticket',
                self::freePass($f) => 'Free pass',
                default => ['' => 'Not stated', 1 => 'Needed', 0 => 'Not needed'][isset($f['pass']) ? (int) $f['pass'] : ''],
            };
            $out['up'] = $f['allowed'] === 'no' ? ['says' => $says(self::uphill($f))]
                : ['pass' => $pass, 'cost' => self::freePass($f) || !empty($f['paused']) ? null : self::cost($f), 'text' => self::join([!empty($f['paused']) ? null : $f['when'] ?? null, $f['detail'] ?? null, self::season($f)])];
        }
        return $out;
    }

    protected static function allowed(array $f, array $words): array
    {
        return self::lead($words[$f['allowed']], self::join([$f['detail'] ?? null, self::season($f)]));
    }

    protected static function skim(array $f): array
    {
        // "Slush Cup, Mar 20, 2027", "Spring Carnival, Mar 19 to 21, 2027".
        $from = !empty($f['date']) ? Carbon::parse($f['date']) : null;
        $to = !empty($f['ends']) ? Carbon::parse($f['ends']) : null;
        return ['answer' => $f['name'] . ($from ? ', ' . $from->format('M j') . ($to ? ' to ' . $to->format($to->isSameMonth($from) ? 'j' : 'M j') : '') . $from->format(', Y') : ''),
            'text' => self::join([empty($f['date']) ? 'Usually ' . $f['usual'] : null, $f['detail'] ?? null])];
    }

    /** Sentences from the parts there are, or null. */
    protected static function join(array $parts): ?string
    {
        $parts = array_filter($parts);
        return $parts ? self::units(implode(' ', array_map(fn ($p) => ucfirst(preg_match('/[.!?]$/', $p) ? $p : $p . '.'), $parts))) : null;
    }

    /** Lengths in feet get metres too ("27 ft (8 m)", "10 by 20 ft (3 by 6 m)"), and times read "5 PM". */
    protected static function units(string $text): string
    {
        $m = fn (string $ft) => ($v = (float) $ft * 0.3048) < 3 ? rtrim(rtrim(number_format($v, 1), '0'), '.') : (string) round($v);
        $text = preg_replace_callback('/(?<![\d.,])(?:(\d+) by )?(\d+)([ -])(ft|feet|foot)\b(?! ?[()])/', fn ($x) => $x[0] . ' (' . ($x[1] !== '' ? $m($x[1]) . ' by ' : '') . $m($x[2]) . ' m)', $text);
        // ("7 a.m. for grooming" keeps no full stop; "by 7 a.m. Dogs stay home" does.)
        $text = preg_replace_callback('/\b(\d{1,2}(?::\d\d)?) ?([ap])\.m\.(?=(\s+\p{Lu}|\s*$)?)/u', fn ($x) => $x[1] . ' ' . strtoupper($x[2]) . 'M' . (isset($x[3]) ? '.' : ''), $text);
        return preg_replace_callback('/\b(\d{1,2}(?::\d\d)?) ?([ap])m\b/i', fn ($x) => $x[1] . ' ' . strtoupper($x[2]) . 'M', $text);
    }
}
