<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

/**
 * A link to each resort's own webcam page, for the resort page's glance card.
 * We link only: the images belong to the resorts. Curated in data/webcams.json
 * ({"checked": "Y-m-d", "resorts": {slug: url}}), rechecked yearly.
 */
class WebcamLinks
{
    protected static ?array $data = null;

    public static function all(): array
    {
        if (self::$data === null) {
            $json = json_decode((string) @file_get_contents(dirname(__DIR__) . '/data/webcams.json'), true);
            self::$data = is_array($json) ? $json + ['resorts' => [], 'checked' => null] : ['resorts' => [], 'checked' => null];
        }
        return self::$data;
    }

    /** Tests: use this data instead of the file (null goes back to the file). */
    public static function use(?array $data): void
    {
        self::$data = $data === null ? null : $data + ['resorts' => [], 'checked' => null];
    }

    public static function forSlug(?string $slug): ?string
    {
        $url = self::all()['resorts'][$slug ?? ''] ?? null;
        return is_string($url) && preg_match('#^https://#', $url) ? $url : null;
    }
}
