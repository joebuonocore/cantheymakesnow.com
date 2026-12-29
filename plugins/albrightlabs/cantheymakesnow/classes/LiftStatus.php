<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Live lift and trail status from the free JSON feeds resorts publish
 * (R5; ctms:refresh-status). Each resort's feed is in data/resort-ids.json
 * as "status": {"source", "id"}:
 *
 * - mtnpowder: mtnpowder.com/feed?resortId=N (Alterra and others; lifts and
 *   trails with update times; an id list merges several feeds);
 * - boyne: Boyne Resorts' feed service (lifts and trails, no times);
 * - powdr: Powdr's api.{domain}/api/v1/dor/drupal/{lifts,trails};
 * - aspen: Aspen Snowmass's lift status and grooming report (trails open);
 * - yukiyama: Japanese ski areas' lift and run status from the yukiyama service
 *   (web-api.yukiyama.biz), the feed the resorts' own sites show (Niseko, Hakuba Valley and many
 *   more); the id is the area's yukiyama id, or a list of them merged (Niseko United's four).
 *   Names are English where the resort gives them, else Japanese. Runs nobody has updated for
 *   YUKIYAMA_RUN_DAYS are left out.
 *
 * These feeds are public but undocumented: they can change or go. A failed
 * fetch keeps the last report, which shows as stale after STALE_HOURS.
 * Statuses are normalised to open, closed, hold, scheduled, season (closed
 * for the season).
 */
class LiftStatus
{
    const TABLE = 'albrightlabs_cantheymakesnow_resort_status';
    const OPENINGS = 'albrightlabs_cantheymakesnow_resort_openings';
    const TIMEOUT = 20;
    const STALE_HOURS = 6;
    const OLD_HOURS = 36;
    const MAX_NAME = 80;
    const MAX_ITEMS = 500;
    const MAX_BYTES = 8 * 1024 * 1024;
    const YUKIYAMA_RUN_DAYS = 10;

    /** The credit line's ending: "From Mammoth Mountain's own status feed (via MtnPowder)." */
    const SOURCE_NAMES = [
        'mtnpowder' => 'status feed (via MtnPowder)', 'boyne' => 'status feed (via Boyne Resorts)', 'powdr' => 'status feed (via Powdr)', 'aspen' => 'status feed (via Aspen Snowmass)',
        'yukiyama' => 'status feed (via yukiyama)',
        // Single resorts: their own feed or page.
        'jackson' => 'status feed', 'propsnow' => 'status feed', 'shawnee' => 'status feed', 'bridger' => 'status feed',
        'resorts-interactive' => 'trail map', 'alta' => 'status page', 'bogus' => 'status page', 'killington' => 'status page',
        'red' => 'mountain report', 'whistler' => 'lift feed', 'liftie' => 'status page',
        'shiga' => 'status feed', 'rusutsu' => 'status feed', 'cardrona' => 'snow report', 'charlotte-pass' => 'status page',
    ];

    /** Slug => ['source', 'id'] from data/resort-ids.json. */
    public static function sources(): array
    {
        $ids = json_decode((string) @file_get_contents(dirname(__DIR__) . '/data/resort-ids.json'), true) ?: [];
        return array_filter(array_map(fn ($r) => $r['status'] ?? null, $ids));
    }

    /** Fetch one resort's status: ['lifts' => [...], 'trails' => [...], 'reportedAt' => ?Carbon]. */
    public static function fetch(array $source): array
    {
        return self::clean(self::read($source));
    }

    /**
     * Names from outside feeds and pages, made safe to show and email: no tags or links,
     * whitespace collapsed, at most MAX_NAME characters; at most MAX_ITEMS lifts and trails.
     */
    public static function clean(array $status): array
    {
        foreach (['lifts', 'trails'] as $list) {
            $items = array_slice(array_values((array) ($status[$list] ?? [])), 0, self::MAX_ITEMS);
            foreach ($items as &$item) {
                foreach (['n', 'a'] as $key) {
                    if (isset($item[$key]) && is_string($item[$key])) {
                        $name = preg_replace('#\b(?:https?://|www\.)\S+#i', '', strip_tags(html_entity_decode($item[$key], ENT_QUOTES | ENT_HTML5, 'UTF-8')));
                        $item[$key] = mb_substr(trim(preg_replace('/\s+/u', ' ', $name)), 0, self::MAX_NAME);
                    }
                }
            }
            unset($item);
            $status[$list] = $items;
        }
        // A lift listed twice under the same name (Whistler's feed has Peak 2 Peak twice) is one
        // lift; it keeps the more open of its two statuses.
        $rank = ['open' => 0, 'hold' => 1, 'scheduled' => 2, 'closed' => 3, 'season' => 4];
        $byName = [];
        foreach ($status['lifts'] ?? [] as $item) {
            $name = mb_strtolower(trim((string) ($item['n'] ?? '')));
            $key = 'n:' . $name;
            if ($name === '') {
                $byName[] = $item;
            } elseif (!isset($byName[$key])) {
                $byName[$key] = $item;
            } elseif (($rank[$item['s'] ?? ''] ?? 9) < ($rank[$byName[$key]['s'] ?? ''] ?? 9)) {
                $byName[$key]['s'] = $item['s'];
            }
        }
        $status['lifts'] = array_values($byName);
        return $status;
    }

    protected static function read(array $source): array
    {
        return match ($source['source']) {
            'mtnpowder' => self::mtnpowder(array_map(fn ($id) => self::json("https://mtnpowder.com/feed?resortId={$id}"), (array) $source['id'])),
            // English names where the resort gives them, else its Japanese ones (as on its signs).
            'yukiyama' => self::yukiyama(
                array_map(fn ($id) => self::json(self::yukiyamaUrl('lift', 'en', (int) $id)), (array) $source['id']),
                self::yukiyamaNames('lift', (array) $source['id']),
                array_map(fn ($id) => self::json(self::yukiyamaUrl('slope', 'en', (int) $id)), (array) $source['id']),
                self::yukiyamaNames('slope', (array) $source['id'])
            ),
            'shiga' => self::shiga(self::json('https://system.shigakogen.gr.jp/api/lift')),
            'rusutsu' => self::rusutsu(self::json('https://rusutsu.com/assets/partial/ajax/trail-and-lift/get-front.php')),
            // Cardrona and Treble Cone share a report; "id" is which of the two.
            'cardrona' => self::cardrona(self::postJson('https://cardrona-treblecone.com/api/snowreport/get-snow-report', ['contentId' => '4E93afTKIKb69sHrooX8AM']), (string) $source['id']),
            'charlotte-pass' => self::charlottePass(self::text($source['id'])),
            'boyne' => self::boyne(
                self::json('https://apim-marketing-001.azure-api.net/FeedService/v1/Feed/Facilities/Areas/Lifts/All?resortName=' . rawurlencode($source['id'])),
                self::json('https://apim-marketing-001.azure-api.net/FeedService/v1/Feed/Facilities/Areas/Trails/All?resortName=' . rawurlencode($source['id']))
            ),
            'powdr' => self::powdr(
                self::json("https://{$source['id']}/api/v1/dor/drupal/lifts"),
                self::json("https://{$source['id']}/api/v1/dor/drupal/trails")
            ),
            'aspen' => self::aspen(
                self::json('https://www.aspensnowmass.com/AspenSnowmass/LiftStatus/Feed?mountain=' . rawurlencode($source['id'])),
                self::json('https://www.aspensnowmass.com/AspenSnowmass/GroomingReport/Feed?mountain=' . rawurlencode($source['id']))
            ),
            // Single resorts: "id" is the feed or page URL.
            'jackson' => self::jackson(self::json($source['id'])),
            'propsnow' => self::propsnow(self::text($source['id'])),
            'shawnee' => self::shawnee(self::json($source['id'])),
            'resorts-interactive' => self::resortsInteractive(self::json($source['id'])),
            'alta' => self::alta(self::text($source['id'])),
            'bogus' => self::bogus(self::text($source['id'])),
            'killington' => self::killington(self::text($source['id'])),
            'red' => self::red(self::json($source['id'])),
            'whistler' => self::whistler(self::text($source['id'])),
            'bridger' => self::bridger(self::postJson($source['id'], ['query' => 'query Query { lift_status { display_name status } }'])),
            // Status pages read with recipes (most ported from Liftie); "id" is our slug.
            'liftie' => LiftieScrape::status($source['id'], self::text(LiftieScrape::RECIPES[$source['id']]['url'] ?? '')),
            default => throw new \InvalidArgumentException("Unknown status source {$source['source']}"),
        };
    }

    /**
     * Requests to outside feeds and pages: short timeouts, at most 3 redirects and only to
     * https (never to plain http or an internal address by way of a redirect), and at most
     * MAX_BYTES of body.
     */
    public static function http(array $headers = []): \Illuminate\Http\Client\PendingRequest
    {
        return Http::withHeaders($headers + ['User-Agent' => NoaaClient::USER_AGENT])
            ->connectTimeout(5)
            ->timeout(self::TIMEOUT)
            ->withOptions([
                'allow_redirects' => ['max' => 3, 'protocols' => ['https']],
                'curl' => [CURLOPT_MAXFILESIZE_LARGE => self::MAX_BYTES],
            ]);
    }

    protected static function checkSize(\Illuminate\Http\Client\Response $response, string $url): void
    {
        if (strlen($response->body()) > self::MAX_BYTES) {
            throw new \RuntimeException('Response too large from ' . parse_url($url, PHP_URL_HOST));
        }
    }

    /** A page or feed as text. */
    protected static function text(string $url): string
    {
        $response = self::http()->get($url);
        if (!$response->successful()) {
            throw new \RuntimeException("HTTP {$response->status()} from " . parse_url($url, PHP_URL_HOST));
        }
        self::checkSize($response, $url);
        return $response->body();
    }

    protected static function postJson(string $url, array $body): array
    {
        $response = self::http(['Accept' => 'application/json'])->post($url, $body);
        if (!$response->successful() || !is_array($response->json())) {
            throw new \RuntimeException("HTTP {$response->status()} from " . parse_url($url, PHP_URL_HOST));
        }
        self::checkSize($response, $url);
        return $response->json();
    }

    protected static function json(string $url): array
    {
        $response = self::http(['Accept' => 'application/json'])->get($url);
        if (!$response->successful()) {
            throw new \RuntimeException("HTTP {$response->status()} from " . parse_url($url, PHP_URL_HOST));
        }
        self::checkSize($response, $url);
        $json = $response->json();
        if (!is_array($json)) {
            throw new \RuntimeException('Not JSON from ' . parse_url($url, PHP_URL_HOST));
        }
        return $json;
    }

    protected static function yukiyamaUrl(string $type, string $lang, int $id): string
    {
        return "https://web-api.yukiyama.biz/web-api/latest-facility/backward?facilityType={$type}&lang={$lang}&skiareaId={$id}";
    }

    /** The Japanese names, which don't change: asked once a day per area, so runs cost no extra requests. */
    protected static function yukiyamaNames(string $type, array $ids): array
    {
        return array_map(fn ($id) => OpenMeteoBudget::store()->remember("yukiyama:names:{$type}:" . (int) $id, 86400, fn () => ['results' => array_map(
            fn ($i) => ['id' => $i['id'] ?? null, 'name' => $i['name'] ?? ''],
            array_values(array_filter((array) (self::json(self::yukiyamaUrl($type, 'ja', (int) $id))['results'] ?? []), 'is_array'))
        )]), $ids);
    }

    /** A status as one of open, closed, hold, scheduled, season. */
    public static function normalise(?string $status): string
    {
        $s = strtolower(trim((string) $status));
        return match (true) {
            in_array($s, ['open', 'open_ski_ride_school_only', 'open_ski_school_only', 'lower_open', 'upper_open', 'groomers_choice'], true) => 'open',
            in_array($s, ['hold', 'on_hold', 'wind_hold', 'standby'], true) => 'hold',
            in_array($s, ['scheduled', 'expected', 'forecast'], true) => 'scheduled',
            in_array($s, ['closed_for_season', 'season'], true) => 'season',
            default => 'closed',
        };
    }

    /** Trail ratings as ours: easy, intermediate, advanced, expert, park (or null). */
    public static function difficulty(?string $value): ?string
    {
        $v = strtolower((string) $value);
        return match (true) {
            $v === '' || $v === 'n/a' => null,
            str_contains($v, '最上級') || str_contains($v, '超上級') => 'expert',
            str_contains($v, '上級') => 'advanced',
            str_contains($v, '中級') => 'intermediate',
            str_contains($v, '初級') => 'easy',
            str_contains($v, 'park') => 'park',
            (str_contains($v, 'double') && str_contains($v, 'black')) || str_contains($v, 'expert') || str_contains($v, 'extreme') || str_contains($v, 'exposure') => 'expert',
            str_contains($v, 'blueblack') || str_contains($v, 'blue_black') || str_contains($v, 'double_blue') || str_contains($v, 'double blue') || str_contains($v, 'advanced-intermediate') || str_contains($v, 'advanced intermediate') => 'advanced',
            str_contains($v, 'black') || str_contains($v, 'advanced') || str_contains($v, 'most') => 'advanced',
            str_contains($v, 'blue') || str_contains($v, 'intermediate') || str_contains($v, 'more') => 'intermediate',
            str_contains($v, 'green') || str_contains($v, 'easy') || str_contains($v, 'easiest') || str_contains($v, 'beginner') || str_contains($v, 'novice') => 'easy',
            default => null,
        };
    }

    /** MtnPowder feeds (one or several merged, e.g. Big Bear's two mountains). */
    public static function mtnpowder(array $feeds): array
    {
        $lifts = $trails = [];
        $latest = null;
        foreach ($feeds as $feed) {
            foreach ($feed['MountainAreas'] ?? [] as $area) {
                foreach ($area['Lifts'] ?? [] as $l) {
                    $lifts[] = ['n' => trim((string) ($l['Name'] ?? '')), 's' => self::normalise($l['StatusEnglish'] ?? $l['Status'] ?? null), 't' => $l['LiftType'] ?? null, 'a' => $area['Name'] ?? null];
                    $latest = self::later($latest, $l['UpdateDate'] ?? null);
                }
                foreach ($area['Trails'] ?? [] as $t) {
                    $trails[] = ['n' => trim((string) ($t['Name'] ?? '')), 's' => self::normalise($t['StatusEnglish'] ?? $t['Status'] ?? null), 'd' => self::difficulty($t['TrailIcon'] ?? $t['Difficulty'] ?? null), 'a' => $area['Name'] ?? null];
                    $latest = self::later($latest, $t['UpdateDate'] ?? null);
                }
            }
        }
        return ['lifts' => $lifts, 'trails' => $trails, 'reportedAt' => $latest];
    }

    public static function boyne(array $lifts, array $trails): array
    {
        return [
            'lifts' => array_map(fn ($l) => ['n' => trim((string) ($l['name'] ?? '')), 's' => self::normalise($l['statusIcon'] ?? $l['status'] ?? null), 't' => $l['type'] ?? null, 'a' => null], array_values(array_filter($lifts, 'is_array'))),
            'trails' => array_map(fn ($t) => ['n' => trim((string) ($t['name'] ?? '')), 's' => self::normalise($t['statusIcon'] ?? $t['status'] ?? null), 'd' => self::difficulty($t['difficultyIcon'] ?? $t['difficulty'] ?? null), 'a' => $t['area'] ?? null], array_values(array_filter($trails, 'is_array'))),
            'reportedAt' => null,
        ];
    }

    public static function powdr(array $lifts, array $trails): array
    {
        $latest = null;
        $outLifts = [];
        foreach ($lifts as $l) {
            // Tubing carpets and children's rides (Woodward, Soda Springs) aren't ski lifts.
            if (!is_array($l) || preg_match('/\btub(e|ing)\b|carousel|sleigh/i', (string) ($l['name'] ?? ''))) {
                continue;
            }
            $outLifts[] = ['n' => trim((string) ($l['name'] ?? '')), 's' => self::normalise($l['status'] ?? null), 't' => $l['type'] ?? null, 'a' => $l['sector']['name'] ?? null];
            $latest = self::later($latest, isset($l['updated']) ? Carbon::createFromTimestamp((int) $l['updated'])->toIso8601String() : null);
        }
        $outTrails = [];
        foreach ($trails as $t) {
            if (!is_array($t) || ($t['season'] ?? 'winter') !== 'winter' || !in_array($t['type'] ?? 'alpine_trail', ['alpine_trail', 'terrain_park_trail'], true)) {
                continue;
            }
            $outTrails[] = ['n' => trim((string) ($t['name'] ?? '')), 's' => self::normalise($t['status'] ?? null), 'd' => ($t['type'] ?? '') === 'terrain_park_trail' ? 'park' : self::difficulty($t['difficulty'] ?? null), 'a' => $t['sector']['name'] ?? null];
        }
        return ['lifts' => $outLifts, 'trails' => $outTrails, 'reportedAt' => $latest];
    }

    public static function aspen(array $lifts, array $grooming): array
    {
        $trails = [];
        foreach ($grooming['areas'] ?? [] as $area) {
            foreach ($area['trails'] ?? [] as $t) {
                $trails[] = ['n' => trim((string) ($t['name'] ?? '')), 's' => !empty($t['isOpen']) ? 'open' : 'closed', 'd' => self::difficulty($t['difficulty'] ?? null), 'a' => $area['name'] ?? null];
            }
        }
        return [
            'lifts' => array_map(fn ($l) => ['n' => trim((string) ($l['liftName'] ?? '')), 's' => self::normalise($l['status'] ?? null), 't' => null, 'a' => $l['area'] ?? null], array_values(array_filter($lifts['liftStatuses'] ?? [], 'is_array'))),
            'trails' => $trails,
            'reportedAt' => null,
        ];
    }

    /** Jackson Hole's api/all.json (Lumiplan-style: OPEN, CLOSED, FORECAST). */
    /**
     * yukiyama: one {results: [{id, name, status, updateDate}]} per area id, merged; $japanese
     * (the same feeds in Japanese) names the lifts that have no English name. $runs and
     * $runNames: the same for its runs.
     */
    public static function yukiyama(array $feeds, array $japanese = [], array $runs = [], array $runNames = [], ?Carbon $now = null): array
    {
        [$lifts, $at] = self::yukiyamaItems($feeds, $japanese);
        [$trails, $runsAt] = self::yukiyamaItems($runs, $runNames);
        $current = $runsAt && $runsAt->gte(($now ?? Carbon::now())->copy()->subDays(self::YUKIYAMA_RUN_DAYS));
        return [
            'lifts' => array_map(fn ($i) => $i + ['t' => null, 'a' => null], $lifts),
            'trails' => $current ? array_map(fn ($i) => $i + ['d' => null, 'a' => null], $trails) : [],
            'reportedAt' => $at,
        ];
    }

    /** The named items of some feeds as [['n', 's'], ...], and their newest update. */
    protected static function yukiyamaItems(array $feeds, array $japanese): array
    {
        $jaNames = [];
        foreach ($japanese as $feed) {
            foreach ((array) ($feed['results'] ?? []) as $i) {
                if (is_array($i) && isset($i['id'])) {
                    $jaNames[$i['id']] = trim((string) ($i['name'] ?? ''));
                }
            }
        }
        $items = [];
        $at = null;
        foreach ($feeds as $feed) {
            foreach ((array) ($feed['results'] ?? []) as $i) {
                $name = is_array($i) ? (trim((string) ($i['name'] ?? '')) ?: ($jaNames[$i['id'] ?? ''] ?? '')) : '';
                // "（非表示）" (not displayed): the resort keeps it off its own list.
                if ($name === '' || str_contains($name . ($jaNames[$i['id'] ?? ''] ?? ''), '非表示')) {
                    continue;
                }
                $items[] = ['n' => $name, 's' => self::yukiyamaStatus($i['status'] ?? null)];
                $at = self::later($at, $i['updateDate'] ?? null);
            }
        }
        return [$items, $at];
    }

    /**
     * yukiyama's status codes as ours: OPERATING (running), OPERATION_TEMPORARILY_SUSPENDED (a
     * hold: wind, a fault), TODAY_CLOSED (done for the day), SUSPENDED (not running: before the
     * season or out of service). Runs: OPEN, HOLD, CLOSED. Seen on 2026-12-26 across 68 areas;
     * anything else is closed.
     */
    public static function yukiyamaStatus(?string $status): string
    {
        return match (strtoupper((string) $status)) {
            'OPERATING', 'OPEN' => 'open',
            'OPERATION_TEMPORARILY_SUSPENDED', 'HOLD' => 'hold',
            default => 'closed',
        };
    }

    public static function jackson(array $json): array
    {
        $lifts = array_map(fn ($l) => ['n' => trim((string) ($l['name'] ?? '')), 's' => self::normalise($l['openingStatus'] ?? null), 't' => $l['liftType'] ?? null, 'a' => null], array_values((array) ($json['lifts'] ?? [])));
        $trails = array_map(fn ($t) => ['n' => trim((string) ($t['name'] ?? '')), 's' => self::normalise($t['openingStatus'] ?? null), 'd' => self::difficulty($t['trailLevel'] ?? null), 'a' => null],
            array_values(array_filter((array) ($json['trails'] ?? []), fn ($t) => in_array($t['trailType'] ?? 'DOWNHILL_SKIING', ['DOWNHILL_SKIING', 'TERRAIN_PARK'], true))));
        return ['lifts' => $lifts, 'trails' => $trails, 'reportedAt' => self::later(null, $json['lastModified'] ?? null)];
    }

    /** Propeller propSNOW (Bolton Valley): JSON with stray commas, so tidied first. */
    public static function propsnow(string $body): array
    {
        // Stray commas: before a closing bracket, and doubled or leading ones ("[ , {").
        $clean = preg_replace('/,(\s*[}\]])/', '$1', $body);
        do {
            $before = $clean;
            $clean = preg_replace('/([\[{,])\s*,/', '$1', $clean);
        } while ($clean !== $before);
        $json = json_decode($clean, true) ?: [];
        $report = $json['report'] ?? [];
        // Statuses come as a list ("Groomed", "Open"): open when any says so.
        $status = fn (array $i) => in_array('open', array_map('strtolower', (array) ($i['statuses'] ?? [$i['status'] ?? ''])), true) ? 'open' : self::normalise($i['statuses'][0] ?? $i['status'] ?? null);
        $map = fn (array $items, bool $trail) => array_map(fn ($i) => ['n' => trim((string) ($i['name'] ?? '')), 's' => $status($i)]
            + ($trail ? ['d' => self::difficulty($i['difficulty'] ?? null), 'a' => null] : ['t' => $i['type'] ?? null, 'a' => null]),
            array_values(array_filter($items, fn ($i) => is_array($i) && empty($i['excluded']))));
        return [
            'lifts' => $map((array) ($report['facilities']['lifts'] ?? []), false),
            'trails' => $map((array) ($report['facilities']['trails'] ?? []), true),
            'reportedAt' => self::later(null, $report['updated'] ?? null),
        ];
    }

    /** Shawnee Mountain (PA): its weather widget's lifts and trails, by easy, medium, hard. */
    public static function shawnee(array $json): array
    {
        $addtl = $json['addtl'] ?? [];
        $lifts = array_map(fn ($l) => ['n' => trim((string) ($l['friendly'] ?? '')), 's' => !empty($l['open']) ? 'open' : 'closed', 't' => null, 'a' => null], array_values(array_filter((array) ($addtl['lifts'] ?? []), 'is_array')));
        $trails = [];
        foreach (['easy' => 'easy', 'medium' => 'intermediate', 'hard' => 'advanced'] as $group => $rating) {
            foreach ((array) ($addtl['trails'][$group] ?? []) as $t) {
                if (is_array($t)) {
                    $trails[] = ['n' => trim((string) ($t['friendly'] ?? '')), 's' => !empty($t['open']) ? 'open' : 'closed', 'd' => $rating, 'a' => null];
                }
            }
        }
        return ['lifts' => $lifts, 'trails' => $trails, 'reportedAt' => self::later(null, $addtl['last_updated'] ?? null)];
    }

    /** Resorts Interactive trail-map API (King Pine). */
    public static function resortsInteractive(array $json): array
    {
        $map = fn (array $items, bool $trail) => array_map(fn ($i) => ['n' => trim((string) ($i['name'] ?? '')), 's' => self::normalise($i['status'] ?? null)]
            + ($trail ? ['d' => null, 'a' => null] : ['t' => null, 'a' => null]), array_values(array_filter($items, 'is_array')));
        return ['lifts' => $map((array) ($json['lifts'] ?? []), false), 'trails' => $map((array) ($json['trails'] ?? []), true), 'reportedAt' => null];
    }

    /** Alta's status page: the window.Alta data in it (lifts, each with its runs). */
    public static function alta(string $html): array
    {
        $start = strpos($html, 'window.Alta = ');
        $end = $start === false ? false : strpos($html, '</script>', $start);
        $data = $start === false || $end === false ? [] : (json_decode(rtrim(trim(substr($html, $start + 14, $end - $start - 14)), ';'), true) ?: []);
        $lifts = $trails = [];
        foreach ((array) ($data['liftStatus']['lifts'] ?? []) as $l) {
            $lifts[] = ['n' => trim((string) ($l['name'] ?? '')), 's' => !empty($l['open']) ? 'open' : 'closed', 't' => null, 'a' => null];
            foreach ((array) ($l['runs'] ?? []) as $r) {
                $trails[$r['name'] ?? ''] = ['n' => trim((string) ($r['name'] ?? '')), 's' => !empty($r['open']) ? 'open' : 'closed', 'd' => self::difficulty($r['difficulty'] ?? null), 'a' => $l['name'] ?? null];
            }
        }
        return ['lifts' => $lifts, 'trails' => array_values($trails), 'reportedAt' => null];
    }

    /** Bogus Basin's grooming page: the data-data JSON on its status component. */
    public static function bogus(string $html): array
    {
        preg_match("/x-filterable-lift-trail-status[^>]*data-data='([^']*)'/", $html, $m);
        $data = json_decode(html_entity_decode($m[1] ?? '', ENT_QUOTES | ENT_HTML5), true) ?: [];
        $lifts = $trails = [];
        foreach ((array) ($data['lifts'] ?? []) as $l) {
            $lifts[] = ['n' => trim((string) ($l['title'] ?? '')), 's' => self::normalise($l['openingStatus'] ?? null), 't' => $l['liftType'] ?? null, 'a' => null];
            foreach ((array) ($l['trails'] ?? []) as $t) {
                if (($t['trailType'] ?? 'DOWNHILL_SKIING') === 'DOWNHILL_SKIING' && empty($t['doNotCountInTotals'])) {
                    $trails[$t['title'] ?? ''] = ['n' => trim((string) ($t['title'] ?? '')), 's' => self::normalise($t['openingStatus'] ?? null), 'd' => self::difficulty($t['trailLevel'] ?? null), 'a' => $l['title'] ?? null];
                }
            }
        }
        return ['lifts' => $lifts, 'trails' => array_values($trails), 'reportedAt' => null];
    }

    /** Killington's status page: data-lift-status and data-trail-status on each card. */
    public static function killington(string $html): array
    {
        $html = preg_replace('/<svg.*?<\/svg>/s', '', $html);
        $lifts = $trails = [];
        if (preg_match_all('/data-lift-status="([^"]*)"(.*?)(?=data-lift-status=|<h3>Trails<\/h3>|$)/s', $html, $m, PREG_SET_ORDER)) {
            foreach ($m as [, $status, $card]) {
                if (preg_match('/class="lift-name">(.*?)<\/div>/s', $card, $name)) {
                    $n = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($name[1]), ENT_QUOTES | ENT_HTML5)));
                    $lifts[$n] = ['n' => $n, 's' => self::normalise($status), 't' => null, 'a' => null];
                }
            }
        }
        if (preg_match_all('/data-difficulty="([^"]*)" data-trail-status="([^"]*)".*?<span class="trail-name">([^<]*)<\/span>/s', $html, $m, PREG_SET_ORDER)) {
            foreach ($m as [, $difficulty, $status, $name]) {
                $n = trim(html_entity_decode($name, ENT_QUOTES | ENT_HTML5));
                $trails[$n] = ['n' => $n, 's' => self::normalise($status), 'd' => self::difficulty($difficulty), 'a' => null];
            }
        }
        return ['lifts' => array_values($lifts), 'trails' => array_values($trails), 'reportedAt' => null];
    }

    /** RED Mountain's full report (lifts only; status blank before the morning report). */
    public static function red(array $json): array
    {
        $report = $json['MountainReport'] ?? [];
        return [
            'lifts' => array_map(fn ($l) => ['n' => trim((string) ($l['Name'] ?? '')), 's' => self::normalise($l['Status'] ?? null), 't' => null, 'a' => null], array_values(array_filter((array) ($report['Lifts'] ?? []), 'is_array'))),
            'trails' => [],
            'reportedAt' => self::later(null, $report['DateTime'] ?? null),
        ];
    }

    /** Whistler Blackcomb's lift XML (lifts only). */
    public static function whistler(string $xml): array
    {
        $doc = @simplexml_load_string($xml);
        if (!$doc) {
            throw new \RuntimeException('Unreadable XML');
        }
        $lifts = [];
        foreach ($doc->Lift as $l) {
            $lifts[] = ['n' => ucwords(strtolower(trim((string) $l['name']))), 's' => self::normalise((string) $l['status']), 't' => null, 'a' => (string) $l['mountain'] ?: null];
        }
        $updated = (string) ($doc['updated'] ?? '');
        $at = null;
        if ($updated !== '') {
            try {
                $at = Carbon::createFromFormat('n/j/Y g:i:s A', $updated, 'America/Vancouver')->utc();
            } catch (\Throwable $e) {
                $at = null;
            }
        }
        return ['lifts' => $lifts, 'trails' => [], 'reportedAt' => $at];
    }

    /**
     * Shiga Kogen's own feed: 18 linked ski areas, each with its lifts and courses, named in
     * English. Its number codes, from its status page: lifts 1 operating, 2 not operating,
     * 3 opening soon, 4 closed, 5 waiting on the weather; courses 1 open, 2 partly open,
     * 3 waiting on the weather, 4 not open, 5 opening soon, 6 closed.
     */
    public static function shiga(array $areas): array
    {
        $lift = [1 => 'open', 3 => 'scheduled', 5 => 'hold'];
        $course = [1 => 'open', 2 => 'open', 3 => 'hold', 5 => 'scheduled'];
        $level = [1 => 'easy', 2 => 'intermediate', 3 => 'advanced'];
        $name = fn ($i) => trim((string) (($i['name']['en'] ?? '') ?: ($i['name']['ja'] ?? '')));
        $lifts = $trails = [];
        foreach (array_filter($areas, 'is_array') as $area) {
            $place = ucwords(strtolower(trim(preg_replace('/\s+SKI AREA$/i', '', $name($area)))));
            foreach (array_filter((array) ($area['lift'] ?? []), 'is_array') as $l) {
                if ($l['is_show'] ?? true) {
                    // Areas share lift names ("No. 1 Pair Lift"), so each carries its area's.
                    $lifts[] = ['n' => "{$name($l)} ({$place})", 's' => $lift[(int) ($l['status'] ?? 0)] ?? 'closed', 't' => $l['type']['en'] ?? null, 'a' => $place];
                }
            }
            foreach (array_filter((array) ($area['course'] ?? []), 'is_array') as $c) {
                $trails[] = ['n' => $name($c), 's' => $course[(int) ($c['status'] ?? 0)] ?? 'closed', 'd' => $level[(int) ($c['lv'] ?? 0)] ?? null, 'a' => $place];
            }
        }
        return ['lifts' => $lifts, 'trails' => $trails, 'reportedAt' => null];
    }

    /** Rusutsu's own feed (Japanese names): lifts, and trails by mountain. */
    public static function rusutsu(array $json): array
    {
        // 運行中 running, 運行待ち waiting to start, 運休/本日営業終了 not running or done for the day; オープン open, 一部規制あり partly open.
        $status = fn ($s) => match (true) {
            str_contains((string) $s, '運行中') || str_contains((string) $s, 'オープン') || str_contains((string) $s, '一部') => 'open',
            str_contains((string) $s, '待ち') || str_contains((string) $s, '準備') => 'scheduled',
            str_contains((string) $s, '見合') || str_contains((string) $s, '一時') => 'hold',
            default => 'closed',
        };
        $areas = ['west' => 'West Mountain', 'east' => 'East Mountain', 'isola' => 'Mt. Isola', 'spark' => 'park', 'trail' => null];
        $trails = [];
        foreach ($areas as $key => $area) {
            foreach (array_filter((array) ($json['trail'][$key] ?? []), 'is_array') as $t) {
                $trails[] = ['n' => trim((string) ($t['nm'] ?? '')), 's' => $status($t['stat'] ?? ''), 'd' => $area === 'park' ? 'park' : self::difficulty($t['lv'] ?? null), 'a' => $area === 'park' ? null : $area];
            }
        }
        $updated = (int) ($json['other']['update'] ?? 0);
        return [
            'lifts' => array_map(fn ($l) => ['n' => trim((string) ($l['nm'] ?? '')), 's' => $status($l['stat'] ?? ''), 't' => null, 'a' => null], array_values(array_filter((array) ($json['lift'] ?? []), 'is_array'))),
            'trails' => $trails,
            'reportedAt' => $updated > 1700000000 ? Carbon::createFromTimestampUTC($updated) : null,
        ];
    }

    /** Cardrona and Treble Cone's shared snow report: one mountain's lifts (firstTitle/firstStatus, secondTitle...). */
    public static function cardrona(array $json, string $mountain): array
    {
        $lifts = [];
        foreach (array_filter((array) ($json['mountainInformation'] ?? []), 'is_array') as $m) {
            if (($m['mountainId'] ?? null) !== $mountain) {
                continue;
            }
            foreach ((array) ($m['liftStatuses'] ?? []) as $key => $title) {
                if (is_string($title) && preg_match('/^(\w+)Title$/', $key, $k)) {
                    $lifts[] = ['n' => trim($title), 's' => self::normalise(str_replace(' ', '_', trim((string) ($m['liftStatuses'][$k[1] . 'Status'] ?? '')))), 't' => null, 'a' => null];
                }
            }
        }
        return ['lifts' => $lifts, 'trails' => [], 'reportedAt' => null];
    }

    /** Charlotte Pass's on-mountain page: a tab per lift ("Lift Status: OPEN"), each with a table of its runs. */
    public static function charlottePass(string $html): array
    {
        $text = fn (string $h) => trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($h), ENT_QUOTES | ENT_HTML5)));
        $first = strpos($html, 'Lift Status:');
        $tabs = $first === false ? '' : substr($html, 0, $first);
        $tabs = substr($tabs, (int) strrpos($tabs, 'et_pb_tabs_controls'));
        preg_match_all('/<li class="et_pb_tab_\d+[^"]*"><a[^>]*>(.*?)<\/a>/s', $tabs, $names);
        $panels = array_slice(explode('Lift Status:', $html), 1);
        $lifts = $trails = [];
        foreach ($panels as $i => $panel) {
            $name = $text($names[1][$i] ?? '');
            $lifts[] = ['n' => $name, 's' => self::normalise(str_replace(' ', '_', $text(strtok($panel, '<')))), 't' => null, 'a' => null];
            preg_match_all('/dvmd_tm_tcell[^"]*dvmd_tm_col_(\d+) dvmd_tm_row_(\d+)[^"]*"[^>]*>(.*?)(?=<div[^>]*dvmd_tm_tcell|$)/s', $panel, $cells, PREG_SET_ORDER);
            $rows = [];
            foreach ($cells as [, $col, $row, $cell]) {
                $rows[$row][$col] = $text($cell);
            }
            foreach ($rows as $row) {
                // Name, rating, groomed, condition, status; the first row is the headings.
                if (($row[0] ?? '') !== '' && isset($row[4]) && preg_match('/^(open|closed?|hold|on hold)/i', $row[4])) {
                    $trails[$row[0]] ??= ['n' => $row[0], 's' => self::normalise(str_replace(' ', '_', $row[4])), 'd' => self::difficulty($row[1] ?? null), 'a' => $name ?: null];
                }
            }
        }
        return ['lifts' => $lifts, 'trails' => array_values($trails), 'reportedAt' => null];
    }

    /** Bridger Bowl's GraphQL lift status (lifts only). */
    public static function bridger(array $json): array
    {
        return [
            'lifts' => array_map(fn ($l) => ['n' => trim((string) ($l['display_name'] ?? '')), 's' => self::normalise($l['status'] ?? null), 't' => null, 'a' => null], array_values(array_filter((array) ($json['data']['lift_status'] ?? []), 'is_array'))),
            'trails' => [],
            'reportedAt' => null,
        ];
    }

    protected static function later(?Carbon $latest, ?string $iso): ?Carbon
    {
        if (!$iso) {
            return $latest;
        }
        try {
            $t = Carbon::parse($iso)->utc();
        } catch (\Throwable $e) {
            return $latest;
        }
        return !$latest || $t->gt($latest) ? $t : $latest;
    }

    /** Open and total counts (lifts or trails without a name don't count). */
    public static function counts(array $items): array
    {
        $named = array_filter($items, fn ($i) => ($i['n'] ?? '') !== '');
        return [count(array_filter($named, fn ($i) => $i['s'] === 'open')), count($named)];
    }

    /** The season a date falls in: "2026-27" (turning over on July 1), or "2027" in Australia and New Zealand. */
    public static function season(Carbon $local): string
    {
        return Hemisphere::seasonLabel($local, self::south($local));
    }

    /** Whether a local time is an Australian or New Zealand one, by its time zone. */
    public static function south(Carbon $local): bool
    {
        return (bool) preg_match('#^(Australia/|Pacific/Auckland)#', $local->getTimezone()->getName());
    }

    /**
     * A resort's last report for its page: counts, the lists, when, and
     * whether it's stale; null without one.
     */
    public static function forResort(int $resortId, string $timeZone, ?Carbon $now = null): ?array
    {
        $row = DB::table(self::TABLE)->where('resort_id', $resortId)->first();
        if (!$row || $row->lifts_total === null) {
            return null;
        }
        $now = $now ?? Carbon::now();
        $at = Carbon::parse($row->reported_at ?? $row->fetched_at)->setTimezone($timeZone);
        $lifts = json_decode((string) $row->lifts, true) ?: [];
        $trails = json_decode((string) $row->trails, true) ?: [];
        $order = ['open' => 0, 'hold' => 1, 'scheduled' => 2, 'closed' => 3, 'season' => 4];
        $sort = fn (array $list) => collect($list)->filter(fn ($i) => ($i['n'] ?? '') !== '')
            ->sortBy(fn ($i) => sprintf('%d%s', $order[$i['s']] ?? 5, strtolower($i['n'])))->values()->all();
        $opened = DB::table(self::OPENINGS)->where('resort_id', $resortId)->where('season', self::season($now->copy()->setTimezone($timeZone)))->value('opened_on');
        // Trails open by rating (only when the feed rates its trails).
        $byRating = [];
        foreach (ResortHub::RATINGS + ['park' => ['Terrain parks', '▬']] as $key => [$label, $symbol]) {
            $rated = array_filter($trails, fn ($t) => ($t['d'] ?? null) === $key && ($t['n'] ?? '') !== '');
            if ($rated) {
                $open = count(array_filter($rated, fn ($t) => $t['s'] === 'open'));
                $byRating[] = ['key' => $key, 'label' => $label, 'symbol' => $symbol, 'open' => $open, 'total' => count($rated), 'share' => (int) round($open / count($rated) * 100)];
            }
        }
        return [
            'source' => self::SOURCE_NAMES[$row->source] ?? $row->source,
            'liftShare' => $row->lifts_total ? (int) round($row->lifts_open / $row->lifts_total * 100) : 0,
            'trailShare' => $row->trails_total ? (int) round($row->trails_open / $row->trails_total * 100) : 0,
            'byRating' => $byRating,
            'liftsOpen' => $row->lifts_open,
            'liftsTotal' => $row->lifts_total,
            'trailsOpen' => $row->trails_open,
            'trailsTotal' => $row->trails_total,
            'lifts' => $sort($lifts),
            'trails' => $sort($trails),
            'at' => $at->isSameDay($now->copy()->setTimezone($timeZone)) ? $at->format('g:i A') : $at->format('M j, g:i A'),
            'reported' => $row->reported_at !== null,
            'stale' => $at->lt($now->copy()->subHours(self::STALE_HOURS)),
            // Too old to say anything about the season (SeasonStatus). Overnight nothing is read, so "stale" is normal then.
            'old' => $at->lt($now->copy()->subHours(self::OLD_HOURS)),
            // The day the resort last reported, when its feed still answers but its own time has stopped (shut for the season: feedFacts).
            'silentSince' => $at->lt($now->copy()->subHours(self::OLD_HOURS)) && Carbon::parse($row->fetched_at)->gte($now->copy()->subHours(self::OLD_HOURS)) ? $at->toDateString() : null,
            'today' => $at->isSameDay($now->copy()->setTimezone($timeZone)),
            'openedOn' => $opened ? Carbon::parse($opened)->format('M j') : null,
            // Name => open, for colouring lifts on the terrain map.
            'map' => collect($lifts)->filter(fn ($l) => ($l['n'] ?? '') !== '')->mapWithKeys(fn ($l) => [$l['n'] => $l['s'] === 'open'])->all(),
        ];
    }

    /**
     * Lifts open now at many resorts at once, for lists ("8 of 19 lifts open"):
     * [slug => ['open' => int, 'total' => int]]. Reports older than STALE_HOURS
     * are left out, as on the resort page.
     */
    public static function openBySlug(array $slugs, ?Carbon $now = null): array
    {
        if (!$slugs) {
            return [];
        }
        $cutoff = ($now ?? Carbon::now())->copy()->subHours(self::STALE_HOURS)->utc();
        return DB::table(self::TABLE . ' as s')
            ->join('albrightlabs_cantheymakesnow_resorts as r', 'r.id', '=', 's.resort_id')
            ->whereIn('r.slug', array_values($slugs))
            ->where('s.lifts_total', '>', 0)
            ->get(['r.slug', 's.lifts_open', 's.lifts_total', 's.reported_at', 's.fetched_at'])
            ->filter(fn ($row) => Carbon::parse($row->reported_at ?? $row->fetched_at, 'UTC')->gte($cutoff))
            ->mapWithKeys(fn ($row) => [$row->slug => ['open' => (int) $row->lifts_open, 'total' => (int) $row->lifts_total]])
            ->all();
    }
}
