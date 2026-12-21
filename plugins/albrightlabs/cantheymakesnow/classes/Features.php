<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

/**
 * The public list of what the site does (/features), from data/features.json:
 * groups of {id, title, intro?, items: [{name, url, text}]}. Keep it in step
 * with the site; the README's feature list follows the same groups.
 */
class Features
{
    public static function all(): array
    {
        static $groups = null;
        return $groups ??= json_decode(file_get_contents(__DIR__ . '/../data/features.json'), true) ?: [];
    }

    public static function count(): int
    {
        return array_sum(array_map(fn ($g) => count($g['items']), self::all()));
    }
}
