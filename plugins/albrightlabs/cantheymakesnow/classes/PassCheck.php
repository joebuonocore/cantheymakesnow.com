<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * The weekly check of the pass websites (ctms:check-passes). For the passes
 * that publish their data in a form we can read without a browser, it
 * fetches that data, boils it down to the parts our data file uses (a
 * snapshot: key => value lines), and compares a fingerprint of it with the
 * one our file was made from:
 *
 * - the same: the pass's "checked" date on the site moves to today;
 * - different: the date stays put and Joe gets one email naming what
 *   changed, until the data file is updated (its checkedOn on or after the
 *   change), when the next check takes the new version as matched.
 *
 * Epic publishes nothing readable without a browser, so it stays a manual
 * check. The first check of a season takes what it finds as matching, since
 * the file was made from the same pages days before.
 */
class PassCheck
{
    const TABLE = 'albrightlabs_cantheymakesnow_pass_checks';

    const USER_AGENT = 'cantheymakesnow.com (weekly pass data check)';

    const TIMEOUT = 30;

    /** Pass id => where its data is published. */
    const SOURCES = [
        'ikon' => 'https://www.ikonpass.com/static/json/access-details.json',
        // Indy's blackout sheet (published from Google Sheets; linked from indyskipass.com/blackout-dates-reservations).
        'indy' => 'https://docs.google.com/spreadsheets/d/e/2PACX-1vTUXA5uhe2QwuQvCTpaSpIQmNNWIAp4gADGo5DIUeDwMOfgg9a8nEMU2K_4J9_24E2dGaLgbBnplpqg/pub?gid=1360740952&single=true&output=csv',
        'mountain-collective' => 'https://mountaincollective.com/wp-json/wp/v2/resort?per_page=100',
    ];

    /** Fetch a pass's published data and boil it down. Throws when it can't. */
    public static function fetch(string $passId, string $season): array
    {
        $response = Http::withHeaders(['User-Agent' => self::USER_AGENT])->timeout(self::TIMEOUT)->get(self::SOURCES[$passId]);
        if (!$response->successful()) {
            throw new \RuntimeException("HTTP {$response->status()} from " . parse_url(self::SOURCES[$passId], PHP_URL_HOST));
        }
        $snapshot = match ($passId) {
            'ikon' => self::ikon((array) $response->json(), $season),
            'indy' => self::indy($response->body()),
            'mountain-collective' => self::mountainCollective((array) $response->json()),
        };
        if (!$snapshot) {
            throw new \RuntimeException('Nothing we recognise in the published data (has its format changed?)');
        }
        return $snapshot;
    }

    /**
     * Ikon's access-details.json: for each of the season's products ("26/27
     * Ikon Base Pass"), each access tier's days, type and blackout dates and
     * each resort in it, with whether it needs reservations.
     */
    public static function ikon(array $json, string $season): array
    {
        $prefix = substr($season, 2, 2) . '/' . substr($season, 5, 2) . ' ';
        $out = [];
        foreach ($json['data'] ?? [] as $product) {
            $name = (string) ($product['om_name'] ?? '');
            if (!str_starts_with($name, $prefix)) {
                continue;
            }
            foreach ($product['access'] ?? [] as $tier) {
                // Each blackout is {from, to, ...ids and timestamps}: only the dates count.
                $blackouts = array_map(fn ($b) => is_array($b) ? ($b['from'] ?? '') . '..' . ($b['to'] ?? '') : (string) $b, $tier['blackout_dates'] ?? []);
                sort($blackouts);
                foreach ($tier['resorts'] ?? [] as $resort) {
                    $out[substr($name, strlen($prefix)) . ' / ' . ($resort['name'] ?? '?')] = trim(($tier['access_type'] ?? '') . ', ' . ($tier['days'] ?? '') . ' days'
                        . ($blackouts ? ', blackouts ' . implode(' ', $blackouts) : '')
                        . (!empty($resort['reservations_enabled']) ? ', reservations' : ''));
                }
            }
        }
        ksort($out);
        return $out;
    }

    /** Indy's blackout sheet: one line per row (the resort, then its columns). */
    public static function indy(string $csv): array
    {
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $csv);
        rewind($handle);
        $rows = [];
        while (($row = fgetcsv($handle, 0, ',', '"', '\\')) !== false) {
            $rows[] = $row;
        }
        fclose($handle);
        $out = [];
        foreach ($rows as $i => $row) {
            $row = array_map(fn ($c) => preg_replace('/\s+/', ' ', trim((string) $c)), $row);
            if (!array_filter($row)) {
                continue;
            }
            $key = $i === 0 ? '(columns)' : ($row[0] !== '' ? $row[0] : '(row ' . $i . ')');
            $out[$key] = implode(' | ', array_slice($row, 1));
        }
        return count($out) > 1 ? $out : [];
    }

    /** Mountain Collective's resort list: which destinations are on it. */
    public static function mountainCollective(array $json): array
    {
        $out = [];
        foreach ($json as $resort) {
            if (is_array($resort) && isset($resort['slug'])) {
                $out[(string) $resort['slug']] = html_entity_decode(strip_tags((string) ($resort['title']['rendered'] ?? '')), ENT_QUOTES | ENT_HTML5);
            }
        }
        ksort($out);
        return $out;
    }

    public static function fingerprint(array $snapshot): string
    {
        return sha1(json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * What changed between two snapshots, as lines for the email: added,
     * removed and changed keys, with the new value.
     */
    public static function diff(array $before, array $after, int $limit = 40): array
    {
        $lines = [];
        foreach ($after as $key => $value) {
            if (!array_key_exists($key, $before)) {
                $lines[] = "Added: {$key}: {$value}";
            } elseif ($before[$key] !== $value) {
                $lines[] = "Changed: {$key}: {$before[$key]} → {$value}";
            }
        }
        foreach ($before as $key => $value) {
            if (!array_key_exists($key, $after)) {
                $lines[] = "Removed: {$key}";
            }
        }
        if (count($lines) > $limit) {
            $more = count($lines) - $limit;
            $lines = array_slice($lines, 0, $limit);
            $lines[] = "…and {$more} more.";
        }
        return $lines;
    }

    /**
     * The next state of a pass's check row after a successful fetch, and what
     * happened: 'first' (no row yet: taken as matching), 'same' (matches our
     * data), 'accepted' (the data file was updated after a change), 'changed'
     * (newly different: email), or 'still' (different, already emailed).
     * $fileChecked is the pass's checkedOn in the data file.
     */
    public static function next(?array $row, array $snapshot, ?string $fileChecked, Carbon $now): array
    {
        $fp = self::fingerprint($snapshot);
        $json = json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $base = ['fingerprint' => $fp, 'snapshot' => $json, 'checked_at' => $now, 'failures' => 0, 'last_error' => null];
        $matched = ['verified_fingerprint' => $fp, 'verified_snapshot' => $json, 'verified_at' => $now, 'changed_at' => null];
        if (!$row || !$row['verified_fingerprint']) {
            return ['first', $base + $matched];
        }
        if ($fp === $row['verified_fingerprint']) {
            return ['same', $base + $matched];
        }
        $changedOn = $row['changed_at'] ? Carbon::parse($row['changed_at'])->toDateString() : null;
        if ($changedOn && $fileChecked && $fileChecked >= $changedOn) {
            return ['accepted', $base + $matched];
        }
        if ($fp !== $row['fingerprint'] || !$row['changed_at']) {
            return ['changed', $base + ['changed_at' => $now]];
        }
        return ['still', $base];
    }

    /**
     * Pass id => the date (Y-m-d) its published data last matched our file,
     * for a season; empty without the table (before the migration, in tests).
     */
    public static function verifiedDates(string $season): array
    {
        try {
            return DB::table(self::TABLE)->where('season', $season)->whereNotNull('verified_at')
                ->pluck('verified_at', 'pass_id')
                ->map(fn ($at) => Carbon::parse($at)->setTimezone(Passes::TIME_ZONE)->toDateString())
                ->all();
        } catch (\Throwable $e) {
            return [];
        }
    }
}
