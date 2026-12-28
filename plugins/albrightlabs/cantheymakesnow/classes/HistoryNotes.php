<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

/**
 * A short history of each resort (2 or 3 sentences), written in our own words
 * and linked to its source, for the About card: mostly its Wikipedia article,
 * else its own history page, a ski museum or local news. Curated in
 * data/histories.json: {"checked": "Y-m-d", "resorts": {slug: {text, source}}}.
 * Resorts without a reliable source have none.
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

    /** ['text', 'source', 'credit'] for a resort, or null. */
    public static function forSlug(?string $slug): ?array
    {
        $h = self::all()['resorts'][$slug ?? ''] ?? null;
        if (!$h || empty($h['text']) || empty($h['source']) || !preg_match('#^https?://#', $h['source'])) {
            return null;
        }
        return ['text' => $h['text'], 'source' => $h['source'], 'credit' => self::credit($h['source'])];
    }

    /** Who to credit: "Wikipedia", "Wikipedia (Japanese)", or the site's name ("skimuseum.ca"). */
    public static function credit(string $source): string
    {
        $host = preg_replace('/^www\./', '', (string) parse_url($source, PHP_URL_HOST));
        if (preg_match('/^(\w+)\.wikipedia\.org$/', $host, $m)) {
            $language = ['ja' => ' (Japanese)', 'fr' => ' (French)'][$m[1]] ?? '';
            return 'Wikipedia' . $language;
        }
        return $host;
    }
}
