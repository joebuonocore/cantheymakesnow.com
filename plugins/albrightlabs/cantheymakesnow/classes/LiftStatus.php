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
 * - aspen: Aspen Snowmass's lift status and grooming report (trails open).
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

    /** Who publishes each feed, for the credit line. */
    const SOURCE_NAMES = ['mtnpowder' => 'MtnPowder', 'boyne' => 'Boyne Resorts', 'powdr' => 'Powdr', 'aspen' => 'Aspen Snowmass'];

    /** Slug => ['source', 'id'] from data/resort-ids.json. */
    public static function sources(): array
    {
        $ids = json_decode((string) @file_get_contents(dirname(__DIR__) . '/data/resort-ids.json'), true) ?: [];
        return array_filter(array_map(fn ($r) => $r['status'] ?? null, $ids));
    }

    /** Fetch one resort's status: ['lifts' => [...], 'trails' => [...], 'reportedAt' => ?Carbon]. */
    public static function fetch(array $source): array
    {
        return match ($source['source']) {
            'mtnpowder' => self::mtnpowder(array_map(fn ($id) => self::json("https://mtnpowder.com/feed?resortId={$id}"), (array) $source['id'])),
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
            default => throw new \InvalidArgumentException("Unknown status source {$source['source']}"),
        };
    }

    protected static function json(string $url): array
    {
        $response = Http::withHeaders(['User-Agent' => NoaaClient::USER_AGENT, 'Accept' => 'application/json'])->timeout(self::TIMEOUT)->get($url);
        if (!$response->successful()) {
            throw new \RuntimeException("HTTP {$response->status()} from " . parse_url($url, PHP_URL_HOST));
        }
        $json = $response->json();
        if (!is_array($json)) {
            throw new \RuntimeException('Not JSON from ' . parse_url($url, PHP_URL_HOST));
        }
        return $json;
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
            str_contains($v, 'park') => 'park',
            str_contains($v, 'double') || str_contains($v, 'expert') || str_contains($v, 'extreme') || str_contains($v, 'exposure') => 'expert',
            str_contains($v, 'blueblack') || str_contains($v, 'advanced-intermediate') || str_contains($v, 'advanced intermediate') => 'advanced',
            str_contains($v, 'black') || str_contains($v, 'advanced') || str_contains($v, 'most') => 'advanced',
            str_contains($v, 'blue') || str_contains($v, 'intermediate') || str_contains($v, 'more') => 'intermediate',
            str_contains($v, 'green') || str_contains($v, 'easy') || str_contains($v, 'beginner') || str_contains($v, 'novice') => 'easy',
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
            if (!is_array($l)) {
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

    /** The season a date falls in ("2026-27"; seasons turn over on July 1). */
    public static function season(Carbon $local): string
    {
        $start = $local->month >= 7 ? $local->year : $local->year - 1;
        return $start . '-' . substr((string) ($start + 1), 2);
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
            'openedOn' => $opened ? Carbon::parse($opened)->format('M j') : null,
            // Name => open, for colouring lifts on the terrain map.
            'map' => collect($lifts)->filter(fn ($l) => ($l['n'] ?? '') !== '')->mapWithKeys(fn ($l) => [$l['n'] => $l['s'] === 'open'])->all(),
        ];
    }
}
