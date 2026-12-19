<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

/**
 * Each resort's lifts by the year they were built (R9a), from the lift table in
 * its Wikipedia article: facts only, linked to the article. Curated in
 * data/lift-history.json ({"checked": "Y-m-d", "resorts": {slug: {source,
 * lifts: [{name, type, year, replaced}]}}}), current lifts only. Shown when a
 * resort has at least MIN_LIFTS dated lifts.
 */
class LiftHistory
{
    const MIN_LIFTS = 3;

    protected static ?array $data = null;

    public static function all(): array
    {
        if (self::$data === null) {
            $json = json_decode((string) @file_get_contents(dirname(__DIR__) . '/data/lift-history.json'), true);
            self::$data = is_array($json) ? $json + ['resorts' => [], 'checked' => null] : ['resorts' => [], 'checked' => null];
        }
        return self::$data;
    }

    /** Tests: use this data instead of the file (null goes back to the file). */
    public static function use(?array $data): void
    {
        self::$data = $data === null ? null : $data + ['resorts' => [], 'checked' => null];
    }

    /** ['lifts' (newest first), 'newest', 'oldest', 'source'] or null. */
    public static function forSlug(?string $slug): ?array
    {
        $h = self::all()['resorts'][$slug ?? ''] ?? null;
        if (!$h || empty($h['source']) || !preg_match('#^https://#', $h['source'])) {
            return null;
        }
        $lifts = array_values(array_filter((array) ($h['lifts'] ?? []), fn ($l) => !empty($l['name']) && is_int($l['year'] ?? null)));
        if (count($lifts) < self::MIN_LIFTS) {
            return null;
        }
        usort($lifts, fn ($a, $b) => [$b['year'], $a['name']] <=> [$a['year'], $b['name']]);
        $lifts = array_map(fn ($l) => [
            'name' => $l['name'],
            'type' => !empty($l['type']) ? ucfirst($l['type']) : null,
            'year' => $l['year'],
            'replaced' => $l['replaced'] ?? null,
        ], $lifts);
        return ['lifts' => $lifts, 'newest' => $lifts[0], 'oldest' => end($lifts), 'source' => $h['source']];
    }
}
