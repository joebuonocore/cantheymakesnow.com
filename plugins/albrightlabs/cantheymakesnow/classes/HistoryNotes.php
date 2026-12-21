<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

/**
 * A short history of each resort (2 or 3 sentences), written in our own words
 * from its Wikipedia article and linked to it, for the About card. Curated in
 * data/histories.json: {"checked": "Y-m-d", "resorts": {slug: {text, source}}}.
 * Resorts without an article have none.
 */
class HistoryNotes
{
    protected static ?array $data = null;

    public static function all(): array
    {
        if (self::$data === null) {
            $json = json_decode((string) @file_get_contents(dirname(__DIR__) . '/data/histories.json'), true);
            self::$data = is_array($json) ? $json + ['resorts' => [], 'checked' => null] : ['resorts' => [], 'checked' => null];
        }
        return self::$data;
    }

    /** Tests: use this data instead of the file (null goes back to the file). */
    public static function use(?array $data): void
    {
        self::$data = $data === null ? null : $data + ['resorts' => [], 'checked' => null];
    }

    /** ['text', 'source'] for a resort, or null. */
    public static function forSlug(?string $slug): ?array
    {
        $h = self::all()['resorts'][$slug ?? ''] ?? null;
        if (!$h || empty($h['text']) || empty($h['source']) || !preg_match('#^https?://#', $h['source'])) {
            return null;
        }
        return ['text' => $h['text'], 'source' => $h['source']];
    }
}
