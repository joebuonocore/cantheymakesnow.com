<?php namespace AlbrightLabs\CanTheyMakeSnow\Models;

use Model;
use AlbrightLabs\CanTheyMakeSnow\Classes\WeatherService;

/**
 * Resort Model: a curated ski area, searchable by name and shown on the map.
 */
class Resort extends Model
{
    use \October\Rain\Database\Traits\Validation;
    use \October\Rain\Database\Traits\Nullable;

    public $table = 'albrightlabs_cantheymakesnow_resorts';

    public $rules = [
        'name' => 'required',
        'slug' => 'required|alpha_dash|unique:albrightlabs_cantheymakesnow_resorts',
        'state' => 'required|size:2',
        'lat' => 'required|numeric|between:-90,90',
        'lon' => 'required|numeric|between:-180,180',
        'summit_lat' => 'nullable|numeric|between:-90,90|required_with:summit_lon',
        'summit_lon' => 'nullable|numeric|between:-180,180|required_with:summit_lat',
    ];

    /**
     * @var array nullable: blank summit fields in the backend mean "estimate it".
     */
    public $nullable = ['summit_lat', 'summit_lon'];

    public $fillable = [
        'name',
        'slug',
        'state',
        'lat',
        'lon',
        'summit_lat',
        'summit_lon',
        'base_elev_ft',
        'summit_elev_ft',
        'is_enabled',
    ];

    public $dates = ['last_checked_at', 'last_storm_start', 'last_storm_end', 'last_sm_next_start'];

    /**
     * @var array jsonable: the day-by-day outlook (WeatherService::dailySummary())
     * and the season's bests (SeasonHistory::seasonStats(), from ctms:rollup).
     */
    public $jsonable = ['last_daily', 'season_stats'];

    /**
     * A resort can't take a state's slug: /resorts/vermont is the state page.
     */
    public function beforeValidate()
    {
        if (!str_contains($this->rules['slug'], 'not_in:')) {
            $this->rules['slug'] .= '|not_in:' . implode(',', array_map([self::class, 'stateSlug'], array_keys(self::STATE_NAMES)));
        }
    }

    public function scopeIsEnabled($query)
    {
        return $query->where('is_enabled', true);
    }

    /**
     * The columns a fresh SnowReport result updates: the map pin's tier
     * (the colder of base and summit, so pins show snowmaking when it's
     * possible anywhere on the mountain), the base's new-snow forecast and
     * the next 48 hours of snowmaking at either base or summit.
     */
    public static function conditionsFrom(array $result): array
    {
        $snow = $result['snow'] ?? null;
        $totals = $snow['totals'] ?? [];
        $storm = $snow['powder'] ?? null;
        $tenths = fn ($inches) => $inches === null ? null : round((float) $inches, 1);
        $snowmaking = (new WeatherService())->snowmakingStats($result['zones'] ?? ['here' => $result]);

        return [
            'last_wet_bulb' => round($result['answer']['wetBulbC'], 2),
            'last_tier' => $result['answer']['tier'],
            'last_snow_24h_in' => $tenths($totals[24] ?? null),
            'last_snow_48h_in' => $tenths($totals[48] ?? null),
            'last_snow_72h_in' => $tenths($totals[72] ?? null),
            'last_storm_in' => $storm ? $tenths($storm['totalIn']) : null,
            'last_storm_start' => $storm ? $storm['start']->copy()->utc() : null,
            'last_storm_end' => $storm ? $storm['end']->copy()->utc() : null,
            'time_zone' => $result['timeZone'] ?? null,
            'last_sm_hours_48' => $snowmaking['hours'],
            'last_sm_great_hours_48' => $snowmaking['greatHours'],
            'last_sm_coldest_wb' => $snowmaking['coldestWetBulbC'] === null ? null : round($snowmaking['coldestWetBulbC'], 2),
            'last_sm_next_start' => $snowmaking['nextStart'],
            // Saved through the query builder (not the model), so encoded here.
            'last_daily' => isset($result['daily']) ? json_encode($result['daily']) : null,
        ];
    }

    public function getLabelAttribute(): string
    {
        return "{$this->name}, {$this->state}";
    }

    public function getStateNameAttribute(): string
    {
        return self::STATE_NAMES[$this->state] ?? $this->state;
    }

    /**
     * The resort's own page, e.g. /resorts/killington-resort.
     */
    public function getUrlAttribute(): string
    {
        return self::urlFor($this->slug);
    }

    public static function urlFor(string $slug): string
    {
        return rtrim(url('/'), '/') . '/resorts/' . $slug;
    }

    /**
     * The resort's state page, e.g. /resorts/vermont.
     */
    public function getStateUrlAttribute(): string
    {
        return self::stateUrl($this->state);
    }

    /**
     * State pages share the /resorts/ path with resorts, keyed by the
     * state's name: "vermont", "new-york". No resort slug is a bare state
     * name (a unit test guards this).
     */
    public static function stateSlug(string $code): string
    {
        return strtolower(str_replace(' ', '-', self::STATE_NAMES[$code] ?? $code));
    }

    public static function stateCodeForSlug(string $slug): ?string
    {
        foreach (array_keys(self::STATE_NAMES) as $code) {
            if (self::stateSlug($code) === $slug) {
                return $code;
            }
        }
        return null;
    }

    public static function stateUrl(string $code): string
    {
        return self::urlFor(self::stateSlug($code));
    }

    /**
     * Region pages (/resorts/northeast): the ski industry's usual regions.
     * 'label' (when set) is the form used before "ski resorts" in titles:
     * "Rocky Mountain ski resorts", while links say "Rocky Mountains".
     * Every state in STATE_NAMES belongs to exactly one (a unit test guards
     * this, and that no slug clashes with a state or resort).
     */
    const REGIONS = [
        'northeast' => ['name' => 'Northeast', 'where' => 'the Northeast', 'codes' => ['CT', 'MA', 'ME', 'NH', 'NJ', 'NY', 'PA', 'VT']],
        'southeast' => ['name' => 'Southeast', 'where' => 'the Southeast', 'codes' => ['MD', 'NC', 'TN', 'VA', 'WV']],
        'midwest' => ['name' => 'Midwest', 'where' => 'the Midwest', 'codes' => ['IA', 'IL', 'IN', 'MI', 'MN', 'MO', 'OH', 'WI', 'ND']],
        'rocky-mountains' => ['name' => 'Rocky Mountains', 'label' => 'Rocky Mountain', 'where' => 'the Rocky Mountains', 'codes' => ['CO', 'ID', 'MT', 'NM', 'SD', 'UT', 'WY']],
        'pacific-northwest' => ['name' => 'Pacific Northwest', 'where' => 'the Pacific Northwest', 'codes' => ['AK', 'OR', 'WA']],
        'pacific-southwest' => ['name' => 'Pacific Southwest', 'where' => 'the Pacific Southwest', 'codes' => ['AZ', 'CA', 'NV']],
    ];

    /** A region by its slug, with 'slug' added; null if there's none. */
    public static function regionForSlug(string $slug): ?array
    {
        return isset(self::REGIONS[$slug]) ? self::REGIONS[$slug] + ['slug' => $slug] : null;
    }

    /** The slug of the region a state belongs to. */
    public static function regionOf(string $code): ?string
    {
        foreach (self::REGIONS as $slug => $region) {
            if (in_array($code, $region['codes'], true)) {
                return $slug;
            }
        }
        return null;
    }

    public static function regionUrl(string $slug): string
    {
        return self::urlFor($slug);
    }

    /**
     * Regions with at least one enabled resort, in REGIONS order, as
     * ['slug', 'name', 'url'], for the footer, directory and sitemap.
     */
    public static function activeRegions(): array
    {
        $states = self::isEnabled()->distinct()->pluck('state')->all();
        $regions = [];
        foreach (self::REGIONS as $slug => $region) {
            if (array_intersect($region['codes'], $states)) {
                $regions[] = ['slug' => $slug, 'name' => $region['name'], 'url' => self::regionUrl($slug)];
            }
        }
        return $regions;
    }

    /** Most states one combined view (/resorts?states=NY,VT) shows. */
    const MAX_COMBINED_STATES = 8;

    /**
     * State codes from a ?states= value: "NY,VT" or ['NY', 'VT'], any case.
     * Unknown codes and repeats are dropped; the rest are sorted by state
     * name and capped at MAX_COMBINED_STATES. Whether a state has resorts
     * is the caller's check.
     */
    public static function statesFromInput($input): array
    {
        $parts = is_array($input) ? $input : explode(',', is_string($input) ? $input : '');
        $codes = [];
        foreach ($parts as $part) {
            $code = is_string($part) ? strtoupper(trim($part)) : '';
            if (isset(self::STATE_NAMES[$code]) && !in_array($code, $codes, true)) {
                $codes[] = $code;
            }
        }
        usort($codes, fn ($a, $b) => strcmp(self::STATE_NAMES[$a], self::STATE_NAMES[$b]));
        return array_slice($codes, 0, self::MAX_COMBINED_STATES);
    }

    /**
     * States' names as one phrase: "Vermont", "New York and Vermont",
     * "Maine, New Hampshire and Vermont".
     */
    public static function statesName(array $codes): string
    {
        $names = array_map(fn ($code) => self::STATE_NAMES[$code] ?? $code, $codes);
        $last = array_pop($names);
        return $names ? implode(', ', $names) . " and {$last}" : (string) $last;
    }

    /**
     * The combined view of several states, e.g. /resorts?states=NY,VT.
     */
    public static function statesUrl(array $codes): string
    {
        return rtrim(url('/'), '/') . '/resorts?states=' . implode(',', $codes);
    }

    const STATE_NAMES = [
        'AK' => 'Alaska', 'AZ' => 'Arizona', 'CA' => 'California', 'CO' => 'Colorado', 'CT' => 'Connecticut',
        'ID' => 'Idaho', 'IL' => 'Illinois', 'IN' => 'Indiana', 'IA' => 'Iowa', 'MA' => 'Massachusetts',
        'MD' => 'Maryland', 'ME' => 'Maine', 'MI' => 'Michigan', 'MN' => 'Minnesota', 'MO' => 'Missouri',
        'MT' => 'Montana', 'NC' => 'North Carolina', 'ND' => 'North Dakota', 'NH' => 'New Hampshire',
        'NJ' => 'New Jersey', 'NM' => 'New Mexico', 'NV' => 'Nevada', 'NY' => 'New York', 'OH' => 'Ohio',
        'OR' => 'Oregon', 'PA' => 'Pennsylvania', 'SD' => 'South Dakota', 'TN' => 'Tennessee', 'UT' => 'Utah',
        'VA' => 'Virginia', 'VT' => 'Vermont', 'WA' => 'Washington', 'WI' => 'Wisconsin', 'WV' => 'West Virginia',
        'WY' => 'Wyoming',
    ];
}
