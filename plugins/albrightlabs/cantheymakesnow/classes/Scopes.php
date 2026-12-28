<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

use AlbrightLabs\CanTheyMakeSnow\Models\Resort;

/**
 * The country switch's choices, and which of them a page renders. Pages arrive with North America
 * (all of it, the US, Canada: site.css shows the chosen one at once); any other choice comes from
 * the same address with ?cc=fr, which renders only that one, and site.js swaps it in (data-swap).
 * That keeps a page with 1,600 resorts as light as it was with 480.
 */
class Scopes
{
    /** key => country (Resort::countryCodes), name in the menu, adj ("Swiss resort"), what ("Swiss ski resorts"), showing (the note under the switch). */
    const ALL = [
        'both' => ['country' => 'NA', 'name' => 'North America', 'adj' => '', 'label' => 'North American', 'what' => 'North American ski resorts', 'short' => 'resorts', 'showing' => null],
        'us' => ['country' => 'US', 'name' => 'United States', 'adj' => 'US', 'showing' => 'Showing US resorts only.', 'passes' => 'the US'],
        'ca' => ['country' => 'CA', 'name' => 'Canada', 'adj' => 'Canadian', 'showing' => 'Showing Canadian resorts only.', 'passes' => 'Canada'],
        'eu' => ['country' => 'EU', 'name' => 'Europe', 'adj' => 'European', 'showing' => 'Showing resorts in Austria, Switzerland, France and Italy.', 'passes' => 'Europe'],
        'at' => ['country' => 'AT', 'name' => 'Austria', 'adj' => 'Austrian', 'showing' => 'Showing Austrian resorts.', 'passes' => 'Austria'],
        'ch' => ['country' => 'CH', 'name' => 'Switzerland', 'adj' => 'Swiss', 'showing' => 'Showing Swiss resorts.', 'passes' => 'Switzerland'],
        'fr' => ['country' => 'FR', 'name' => 'France', 'adj' => 'French', 'showing' => 'Showing French resorts.', 'passes' => 'France'],
        'it' => ['country' => 'IT', 'name' => 'Italy', 'adj' => 'Italian', 'showing' => 'Showing Italian resorts.', 'passes' => 'Italy'],
        'jp' => ['country' => 'JP', 'name' => 'Japan', 'adj' => 'Japanese', 'showing' => 'Showing Japanese resorts.', 'passes' => 'Japan'],
        'anz' => ['country' => 'ANZ', 'name' => 'Australia and New Zealand', 'adj' => 'Australian and NZ', 'what' => 'ski resorts in Australia and New Zealand',
            'short' => 'resorts in Australia and New Zealand', 'showing' => 'Showing resorts in Australia and New Zealand.', 'passes' => 'Australia or New Zealand'],
    ];

    /** The menu, in its groups. */
    const MENU = ['North America' => ['both', 'us', 'ca'], 'Europe' => ['eu', 'at', 'ch', 'fr', 'it'], 'Asia Pacific' => ['jp', 'anz']];

    /** Rendered in every page: switching among them needs no request. */
    const HOME = ['both', 'us', 'ca'];

    /** One choice, whole: its texts, with 'key' and its 'codes'. */
    public static function get(string $key): array
    {
        $s = self::ALL[$key];
        return $s + ['key' => $key, 'label' => $s['adj'], 'what' => "{$s['adj']} ski resorts", 'short' => "{$s['adj']} resorts", 'passes' => null, 'codes' => Resort::countryCodes($s['country'])];
    }

    /** The keys this request renders. */
    public static function requested(): array
    {
        $cc = request()->query('cc');
        return is_string($cc) && isset(self::ALL[$cc]) && !in_array($cc, self::HOME, true) ? [$cc] : self::HOME;
    }

    public static function all(): array
    {
        return array_map([self::class, 'get'], self::requested());
    }

    /** The states whose rows this request renders: every one its choices cover. */
    public static function codes(): array
    {
        $states = request()->query('states');
        $picked = is_string($states) ? array_intersect(explode(',', strtoupper($states)), Resort::countryCodes('ALL')) : [];
        return array_values(array_unique(array_merge(self::get(self::requested()[0])['codes'], $picked)));
    }

    /** Whether this request asked for one other choice (?cc=): the same page in part, not for search engines. */
    public static function partial(): bool
    {
        return self::requested() !== self::HOME;
    }

    /** The countries a choice covers, as rows carry them (data-cc): "us ca", "au nz". */
    public static function countries(string $key): array
    {
        return match ($key) {
            'both' => ['us', 'ca'],
            'anz' => ['au', 'nz'],
            'eu' => ['at', 'ch', 'fr', 'it'],
            default => [$key],
        };
    }
}
