<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

use Carbon\Carbon;

/**
 * What a resort says about sleeping in its lot, camping, parking, uphill skiing, dogs, your own
 * lunch, grills, its pond skim and cheap places to stay, from data/ski-culture.json (researched and
 * read twice: docs/resort-facts/RUN-CULTURE.md). US and Canada so far.
 *
 * A wrong answer can get someone towed, turned away or hurt, so (tests keep these):
 *  - who a "yes" is for is always said, and an RV rule never reads as one for cars;
 *  - nothing published reads "ask the resort first", never as a yes or a no;
 *  - uphill is a policy, never "open";
 *  - a price names its season and goes after 12 months without a recheck, the whole fact after 18;
 *  - a pond skim goes the day after it.
 *
 * File: {"looked": {slug: the day its site was read}, "resorts": {slug: {overnight, camp: [...], parking, uphill, dogs, lunch, grills, skim, stays: [...]}}},
 * each with its source and checked (Y-m-d); fields as in RUN-CULTURE.md. Hostels from OpenStreetMap are
 * apart, in data/map-hostels.json (ctms:import-hostels): nobody has checked those.
 */
class SkiCulture
{
    const PRICE_MONTHS = 12;
    const FACT_MONTHS = 18;
    const ASK = 'No published rule that we could find. Ask the resort first.';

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
            if (empty($f['source']) || ($f['checked'] ?? '') < $facts || (!empty($f['date']) && $f['date'] < $today)) {
                return null;
            }
            if ($f['checked'] < $prices && ($f['cost'] ?? 'free') !== 'free') {
                $f['cost'] = null;
                $f['paid'] = true;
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

    /** Whether we've read this resort's site for these lately enough to say it publishes nothing. */
    public static function looked(?string $slug, ?Carbon $today = null): bool
    {
        return (self::all()['looked'][$slug ?? ''] ?? '') >= ($today ?? Carbon::now('America/New_York'))->copy()->subMonthsNoOverflow(self::FACT_MONTHS)->toDateString();
    }

    /**
     * The resort page's list, or null when we have nothing at all: rows of ['key', 'name', 'answer', 'text',
     * 'links' => [['name', 'url', 'text']], 'source', 'checked'], and 'map' (hostels nobody has checked).
     */
    public static function summary(?string $slug, ?Carbon $today = null): ?array
    {
        $f = self::facts($slug, $today);
        $map = array_slice(self::hostels()['resorts'][$slug ?? ''] ?? [], 0, 3);
        // (A place we've confirmed isn't listed again as one we haven't.)
        $sure = array_map(fn ($s) => mb_strtolower($s['name']), $f['stays'] ?? []);
        $map = array_values(array_filter($map, fn ($h) => !in_array(mb_strtolower($h['name']), $sure, true)));
        if (!$f && !$map) {
            return null;
        }
        $row = fn (string $key, string $name, ?array $say, array $fact) => $say ? $say + ['key' => $key, 'name' => $name, 'links' => [], 'source' => $fact['source'], 'checked' => $fact['checked']] : null;
        // (Only where we read its site: one that refused us may well publish a rule.)
        $ask = fn (string $key, string $name) => !self::looked($slug, $today) ? null : ['key' => $key, 'name' => $name, 'answer' => null, 'text' => self::ASK, 'links' => [], 'source' => null, 'checked' => null];
        $places = fn (string $key, string $name, array $list, callable $say) => $list ? ['key' => $key, 'name' => $name, 'answer' => null, 'text' => null, 'source' => null, 'checked' => min(array_column($list, 'checked')),
            'links' => array_map(fn ($p) => ['name' => $p['name'], 'url' => $p['source'], 'text' => $say($p)], $list)] : null;
        $rows = array_values(array_filter([
            isset($f['overnight']) ? $row('overnight', 'Sleeping in the lot', self::overnight($f['overnight']), $f['overnight']) : $ask('overnight', 'Sleeping in the lot'),
            $places('camp', 'Winter camping', $f['camp'] ?? [], [self::class, 'campText']),
            isset($f['parking']) ? $row('parking', 'Parking', self::parking($f['parking']), $f['parking']) : null,
            isset($f['uphill']) ? $row('uphill', 'Uphill skiing', self::uphill($f['uphill']), $f['uphill']) : $ask('uphill', 'Uphill skiing'),
            isset($f['dogs']) ? $row('dogs', 'Dogs', self::allowed($f['dogs'], ['yes' => 'Allowed', 'limited' => 'With limits', 'no' => 'Not allowed']), $f['dogs']) : null,
            isset($f['lunch']) ? $row('lunch', 'Your own lunch', self::allowed($f['lunch'], ['yes' => 'Fine to eat inside', 'limited' => 'With limits', 'no' => 'Not inside']), $f['lunch']) : null,
            isset($f['grills']) ? $row('grills', 'Grills and tailgating', self::allowed($f['grills'], ['yes' => 'Allowed', 'limited' => 'With limits', 'no' => 'Not allowed']), $f['grills']) : null,
            isset($f['skim']) ? $row('skim', 'Spring tradition', self::skim($f['skim']), $f['skim']) : null,
            $places('stays', 'Cheap stays', $f['stays'] ?? [], [self::class, 'stayText']),
        ]));
        $rows = array_map(fn ($r) => $r + ['host' => $r['source'] ? preg_replace('/^www\./', '', (string) parse_url($r['source'], PHP_URL_HOST)) : null], $rows);
        $map = array_map(fn ($h) => $h + ['url' => null, 'away' => 'About ' . self::miles($h['miles']) . ' away'], $map);
        return ['rows' => $rows, 'map' => $map, 'mapChecked' => self::hostels()['checked'], 'known' => (bool) $f];
    }

    /** ['answer' => "Yes, in an RV or van, with a booking", 'text' => the rest]. */
    public static function overnight(array $f): array
    {
        if ($f['lot'] !== 'yes') {
            return ['answer' => 'No', 'text' => self::join([$f['detail'] ?? null, self::season($f)])];
        }
        return ['answer' => 'Yes, in ' . self::who($f) . (($f['booking'] ?? null) === true ? ', with a booking' : ''), 'text' => self::join([
            self::whoNot($f), self::cost($f), !empty($f['nights']) ? 'Up to ' . $f['nights'] . ($f['nights'] === 1 ? ' night' : ' nights') : null,
            $f['detail'] ?? null, self::comforts($f), self::season($f)])];
    }

    /** "an RV or van", "a car, RV or van", "a car or a tent". */
    public static function who(array $f): string
    {
        $rv = ($f['rv'] ?? null) === true;
        $car = ($f['car'] ?? null) === true;
        $tent = ($f['tent'] ?? null) === true;
        $rv = $rv ? (!empty($f['vanOnly']) ? 'camper van' : 'RV or van') : null;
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
        return self::join([$car === null ? (!empty($f['vanOnly']) ? "It doesn't mention RVs or ordinary cars, so ask first" : "It doesn't mention sleeping in an ordinary car, so ask first")
            : (($f['rv'] ?? null) === null && $car === true ? "It doesn't mention RVs, so ask first" : null), $tents]);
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
        foreach (['toilets', 'showers', 'hookups'] as $k) {
            if (($f[$k] ?? null) === true) {
                $with[] = $k;
            } elseif (($f[$k] ?? null) === false) {
                $without[] = $k;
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

    public static function campText(array $p): string
    {
        $who = self::who($p);
        return self::join([
            ($p['by'] === 'resort' ? 'At the resort' : (!empty($p['miles']) ? 'About ' . self::miles($p['miles']) . ' away' : 'Nearby')) . ($who ? ", for {$who}" : '') . (($p['booking'] ?? null) === true ? ', with a booking' : ''),
            self::cost($p), $p['detail'] ?? null, self::comforts($p), self::season($p)]);
    }

    public static function stayText(array $p): string
    {
        return self::join([ucfirst($p['kind']) . ($p['by'] === 'resort' ? ', run by the resort' : (!empty($p['miles']) ? ', about ' . self::miles($p['miles']) . ' away' : '')), self::cost($p), $p['detail'] ?? null, self::season($p)]);
    }

    /** "4 miles (6 km)". */
    public static function miles(int|float $miles): string
    {
        $n = max(1, (int) round($miles));
        return $n . ($n === 1 ? ' mile' : ' miles') . ' (' . max(1, (int) round($miles * 1.609)) . ' km)';
    }

    public static function parking(array $f): ?array
    {
        $reserve = ['always' => 'reservation needed', 'some' => 'reservation needed on some days or in some lots', 'none' => 'no reservation needed'][$f['reserve'] ?? ''] ?? null;
        $cost = self::cost($f);
        $answer = $cost && $reserve ? "{$cost}, {$reserve}" : ($cost ?? ($reserve ? ucfirst($reserve) : null));
        $text = self::join([$f['detail'] ?? null, self::season($f)]);
        return $answer || $text ? ['answer' => $answer, 'text' => $text] : null;
    }

    public static function uphill(array $f): array
    {
        if ($f['allowed'] === 'no') {
            return ['answer' => 'Not allowed', 'text' => self::join([$f['detail'] ?? null, self::season($f)])];
        }
        $status = $f['status'] ?? null;
        $link = $status && str_starts_with($status, 'http') ? $status : null;
        return [
            'answer' => self::uphillAnswer($f),
            'text' => self::join([self::cost($f, 'No charge'), $f['when'] ?? null, $f['detail'] ?? null, self::season($f),
                'Routes close for grooming and avalanche work, so check before every trip' . ($status && !$link ? ": {$status}" : '')]),
            'links' => $link ? [['name' => "Today's status", 'url' => $link, 'text' => null]] : [],
        ];
    }

    public static function uphillAnswer(array $f): string
    {
        return ['yes' => 'Allowed', 'limited' => 'Allowed with limits', 'no' => 'Not allowed'][$f['allowed']]
            . ($f['allowed'] === 'no' ? '' : [1 => ', with a pass or ticket', 0 => ', no pass needed'][isset($f['pass']) ? (int) $f['pass'] : -1] ?? '');
    }

    /** A row of the list pages (ResortLists' lot, camp and skin), in words: who, cars (the part of a yes people get wrong), cost, text, no and camps, and up's pass, cost and text. */
    public static function listed(array $row): array
    {
        $out = ['camps' => array_map(fn ($p) => ['name' => $p['name'], 'url' => $p['source'], 'text' => self::campText($p)], $row['camp'] ?? [])];
        if ($f = $row['lot'] ?? null) {
            $out += $f['lot'] === 'no' ? ['no' => self::overnight($f)['text']] : ['who' => ucfirst(self::who($f)), 'cars' => !empty($f['vanOnly']) ? 'ask about RVs and cars' : ['' => 'ask about cars', 0 => 'not in a car', 1 => null][isset($f['car']) ? (int) $f['car'] : ''], 'cost' => self::cost($f), 'text' => self::join([
                ($f['booking'] ?? null) === true ? 'Book ahead' : null, !empty($f['nights']) ? 'Up to ' . $f['nights'] . ($f['nights'] === 1 ? ' night' : ' nights') : null,
                ($f['tent'] ?? null) === false ? 'No tents' : null, $f['detail'] ?? null, self::comforts($f), self::season($f)])];
        }
        if ($f = $row['skin'] ?? null) {
            $out['up'] = ['pass' => isset($f['pass']) ? ($f['pass'] ? 'Needed' : 'Not needed') : null, 'cost' => self::cost($f), 'text' => self::join([$f['when'] ?? null, $f['detail'] ?? null, self::season($f)])];
        }
        return $out;
    }

    protected static function allowed(array $f, array $words): array
    {
        return ['answer' => $words[$f['allowed']], 'text' => self::join([$f['detail'] ?? null, self::season($f)])];
    }

    protected static function skim(array $f): array
    {
        return ['answer' => $f['name'] . (!empty($f['date']) ? ', ' . Carbon::parse($f['date'])->format('M j, Y') : ''),
            'text' => self::join([empty($f['date']) ? 'Usually ' . $f['usual'] . ". This year's date isn't out yet" : null, $f['detail'] ?? null])];
    }

    /** Sentences from the parts there are, or null. */
    protected static function join(array $parts): ?string
    {
        $parts = array_filter($parts);
        return $parts ? implode(' ', array_map(fn ($p) => ucfirst(preg_match('/[.!?]$/', $p) ? $p : $p . '.'), $parts)) : null;
    }
}
