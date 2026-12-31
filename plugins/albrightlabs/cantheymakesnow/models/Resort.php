<?php namespace AlbrightLabs\CanTheyMakeSnow\Models;

use Model;
use Carbon\Carbon;
use AlbrightLabs\CanTheyMakeSnow\Classes\DayVerdict;
use AlbrightLabs\CanTheyMakeSnow\Classes\Europe;
use AlbrightLabs\CanTheyMakeSnow\Classes\Scopes;
use AlbrightLabs\CanTheyMakeSnow\Classes\WeatherService;
use AlbrightLabs\CanTheyMakeSnow\Classes\SnowmakingFacts;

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
        'state' => 'required|max:8',  // a state, province, prefecture, canton or region code (SUBDIVISION_NAMES)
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

    public $dates = ['last_checked_at', 'last_storm_start', 'last_storm_end', 'last_sm_next_start', 'last_outlook_at'];

    /**
     * @var array jsonable: the day-by-day outlook (WeatherService::dailySummary())
     * and the season's bests (SeasonHistory::seasonStats(), from ctms:rollup).
     */
    public $jsonable = ['last_daily', 'season_stats', 'last_outlook', 'ids', 'profile', 'last_verdict'];

    /**
     * A resort can't take a state's slug: /resorts/vermont is the state page.
     */
    public function beforeValidate()
    {
        if (!str_contains($this->rules['state'], 'in:')) {
            $this->rules['state'] .= '|in:' . implode(',', array_keys(self::SUBDIVISION_NAMES));
        }
        if (!str_contains($this->rules['slug'], 'not_in:')) {
            $this->rules['slug'] .= '|not_in:' . implode(',', array_map([self::class, 'stateSlug'], array_keys(self::SUBDIVISION_NAMES)));
        }
    }

    /** Resorts we stopped listing because they've closed: slug => the state or prefecture their page now goes to. */
    const RETIRED = ['echo-valley' => 'NA', 'uonuma-ohara' => 'NI'];

    /** Region addresses that changed: old slug => state code. */
    const MOVED = ['manawatū-whanganui' => 'MW'];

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
        // No snow guns there: cold enough is still no snowmaking, in every list, count and card.
        $natural = SnowmakingFacts::natural($result['resort']['slug'] ?? null);

        return [
            'last_wet_bulb' => round($result['answer']['wetBulbC'], 2),
            'last_tier' => $natural ? null : $result['answer']['tier'],
            'last_snow_24h_in' => $tenths($totals[24] ?? null),
            'last_snow_48h_in' => $tenths($totals[48] ?? null),
            'last_snow_72h_in' => $tenths($totals[72] ?? null),
            'last_storm_in' => $storm ? $tenths($storm['totalIn']) : null,
            'last_storm_start' => $storm ? $storm['start']->copy()->utc() : null,
            'last_storm_end' => $storm ? $storm['end']->copy()->utc() : null,
            'time_zone' => $result['timeZone'] ?? null,
            'last_sm_hours_48' => $natural ? 0 : $snowmaking['hours'],
            'last_sm_hours_24' => $natural ? 0 : ($result['snowmakingHoursBy'][24] ?? null),
            'last_sm_hours_72' => $natural ? 0 : ($result['snowmakingHoursBy'][72] ?? null),
            'last_sm_great_hours_48' => $natural ? 0 : $snowmaking['greatHours'],
            'last_sm_coldest_wb' => $snowmaking['coldestWetBulbC'] === null ? null : round($snowmaking['coldestWetBulbC'], 2),
            'last_sm_next_start' => $natural ? null : $snowmaking['nextStart'],
            // Saved through the query builder (not the model), so encoded here.
            'last_daily' => isset($result['daily']) ? json_encode($result['daily']) : null,
            // "Should I go?": the first day's headline (home page, embed JSON) and every day's rating.
            'last_verdict' => ($stored = DayVerdict::stored($result['resort']['verdict'] ?? null)) ? json_encode($stored) : null,
        ];
    }

    public function getLabelAttribute(): string
    {
        return "{$this->name}, " . self::stateLabel($this->state);
    }

    public function getStateNameAttribute(): string
    {
        return self::SUBDIVISION_NAMES[$this->state] ?? $this->state;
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
        return Europe::SLUGS[$code] ?? \Illuminate\Support\Str::slug(self::SUBDIVISION_NAMES[$code] ?? $code); // plain letters: Manawatū is "manawatu"
    }

    public static function stateCodeForSlug(string $slug): ?string
    {
        foreach (array_keys(self::SUBDIVISION_NAMES) as $code) {
            if (self::stateSlug($code) === $slug) {
                return $code;
            }
        }
        return null;
    }

    /** "ch-vs" or "vt" in an address: the code of a state or region that has resorts, or null (a resort's own slug wins). */
    public static function stateCodeForCode(string $slug): ?string
    {
        $code = strtoupper($slug);
        return isset(self::SUBDIVISION_NAMES[$code]) && !self::where('slug', $slug)->exists() && self::isEnabled()->where('state', $code)->exists() ? $code : null;
    }

    public static function stateUrl(string $code): string
    {
        return self::urlFor(self::stateSlug($code));
    }

    /**
     * Region pages (/resorts/northeast): the ski industry's usual regions.
     * 'label' (when set) is the form used before "ski resorts" in titles:
     * "Rocky Mountain ski resorts", while links say "Rocky Mountains".
     * Canada and Japan are pages of their own with regions under them ('parent'). Every state,
     * province and prefecture belongs to exactly one region at the bottom level, except Hokkaido,
     * which is a region by itself and sits right under Japan (a unit test guards this, and that
     * no slug clashes with a state or resort).
     */
    const REGIONS = [
        'northeast' => ['name' => 'Northeast', 'where' => 'the Northeast', 'codes' => ['CT', 'MA', 'ME', 'NH', 'NJ', 'NY', 'PA', 'VT']],
        'southeast' => ['name' => 'Southeast', 'where' => 'the Southeast', 'codes' => ['MD', 'NC', 'TN', 'VA', 'WV']],
        'midwest' => ['name' => 'Midwest', 'where' => 'the Midwest', 'codes' => ['IA', 'IL', 'IN', 'MI', 'MN', 'MO', 'OH', 'WI', 'ND']],
        'rocky-mountains' => ['name' => 'Rocky Mountains', 'label' => 'Rocky Mountain', 'where' => 'the Rocky Mountains', 'codes' => ['CO', 'ID', 'MT', 'NM', 'SD', 'UT', 'WY']],
        'pacific-northwest' => ['name' => 'Pacific Northwest', 'where' => 'the Pacific Northwest', 'codes' => ['AK', 'OR', 'WA']],
        'pacific-southwest' => ['name' => 'Pacific Southwest', 'where' => 'the Pacific Southwest', 'codes' => ['AZ', 'CA', 'NV']],
        'canada' => ['name' => 'Canada', 'label' => 'Canadian', 'where' => 'Canada', 'codes' => ['AB', 'BC', 'MB', 'NB', 'NL', 'NS', 'ON', 'QC', 'SK', 'YT']],
        'western-canada' => ['name' => 'Western Canada', 'label' => 'Western Canadian', 'where' => 'western Canada', 'parent' => 'canada', 'codes' => ['AB', 'BC', 'MB', 'SK', 'YT']],
        'eastern-canada' => ['name' => 'Eastern Canada', 'label' => 'Eastern Canadian', 'where' => 'eastern Canada', 'parent' => 'canada', 'codes' => ['NB', 'NL', 'NS', 'ON', 'QC']],
        'japan' => ['name' => 'Japan', 'label' => 'Japanese', 'where' => 'Japan', 'codes' => ['HK', 'AO', 'IW', 'AT', 'YG', 'MG', 'FS', 'NI', 'NA', 'GM', 'TG', 'GF', 'TY',
            'HY', 'HS', 'FU', 'IS', 'OY', 'YN', 'SH', 'EH', 'TT', 'OI', 'AI', 'SM']],
        // Japan's own regions; Western Japan is Kansai, Chugoku, Shikoku and Kyushu.
        'tohoku' => ['name' => 'Tohoku', 'where' => 'Tohoku', 'parent' => 'japan', 'codes' => ['AO', 'IW', 'AT', 'YG', 'MG', 'FS']],
        'kanto' => ['name' => 'Kanto', 'where' => 'Kanto', 'parent' => 'japan', 'codes' => ['GM', 'TG']],
        'chubu' => ['name' => 'Chubu', 'where' => 'Chubu, central Japan', 'parent' => 'japan', 'codes' => ['NI', 'NA', 'GF', 'TY', 'IS', 'FU', 'YN', 'AI']],
        'western-japan' => ['name' => 'Western Japan', 'where' => 'western Japan', 'parent' => 'japan', 'codes' => ['SH', 'HY', 'OY', 'HS', 'SM', 'TT', 'EH', 'OI']],
        'australia' => ['name' => 'Australia', 'label' => 'Australian', 'where' => 'Australia', 'codes' => ['NW', 'VC', 'TS']],
        'new-zealand' => ['name' => 'New Zealand', 'where' => 'New Zealand', 'codes' => ['CB', 'OT', 'MW', 'ML', 'WK', 'TK', 'TM']],
    ] + Europe::REGIONS;

    /** A region by its slug, with 'slug' added; null if there's none. */
    public static function regionForSlug(string $slug): ?array
    {
        return isset(self::REGIONS[$slug]) ? self::REGIONS[$slug] + ['slug' => $slug] : null;
    }

    /** The slugs of the regions a state sits in, from the country down: QC is ['canada', 'eastern-canada']. */
    public static function regionsOf(string $code): array
    {
        return array_keys(array_filter(self::REGIONS, fn ($region) => in_array($code, $region['codes'], true)));
    }

    /** The slug of the region a state belongs to: the smallest one. */
    public static function regionOf(string $code): ?string
    {
        $slugs = self::regionsOf($code);
        return end($slugs) ?: null;
    }

    /** Regions as breadcrumb steps, from their slugs: [['name', 'url']]. */
    public static function regionSteps(array $slugs): array
    {
        return array_map(fn ($slug) => ['name' => self::REGIONS[$slug]['name'], 'url' => self::regionUrl($slug)], $slugs);
    }

    /**
     * A country's groups for a ranking, none inside another: its regions, with a state or
     * prefecture that has no smaller region standing by itself (Hokkaido). A country without
     * regions of its own (Australia, New Zealand) gives its states. [['name', 'url', 'codes']].
     */
    public static function groupsFor(?string $country): array
    {
        $groups = [];
        foreach (self::countryCodes($country) as $code) {
            $slug = self::regionOf($code);
            $region = $slug ? self::REGIONS[$slug] : null;
            $whole = !$region || (empty($region['parent']) && self::countryOf($code) !== 'US');
            $key = $whole ? $code : $slug;
            $groups[$key] ??= $whole
                ? ['name' => self::SUBDIVISION_NAMES[$code], 'url' => self::stateUrl($code), 'codes' => [$code]]
                : ['name' => $region['name'], 'url' => self::regionUrl($slug), 'codes' => $region['codes']];
        }
        return array_values($groups);
    }

    public static function regionUrl(string $slug): string
    {
        return self::urlFor($slug);
    }

    /** Codes with at least one enabled resort. Several parts of every page ask, so it's looked up once a request. */
    public static function activeStates(): array
    {
        return once(fn () => self::isEnabled()->distinct()->pluck('state')->all());
    }

    /**
     * Regions with at least one enabled resort, in REGIONS order, as
     * ['slug', 'name', 'url'], for the footer, directory and sitemap. For the country switch:
     * 'cc'; 'nav', shown by default although it's another country's (data-cc-nav: Japan, but not
     * its regions, which show once Japan is chosen); 'last', the country's last link, which has
     * no separator after it when only that country shows.
     */
    public static function activeRegions(): array
    {
        $states = self::activeStates();
        $regions = [];
        foreach (self::REGIONS as $slug => $region) {
            if (array_intersect($region['codes'], $states)) {
                $country = self::countryOf($region['codes'][0]);
                $regions[] = ['slug' => $slug, 'name' => $region['name'], 'url' => self::regionUrl($slug), 'cc' => $region['cc'] ?? strtolower($country),
                    'nav' => !in_array($country, ['US', 'CA'], true) && empty($region['parent'])];
            }
        }
        // The last link each choice of the country switch shows (custom.css's data-cc rules): no dot after it.
        $last = [];
        foreach (array_keys(Scopes::ALL) as $key) {
            $shows = $key === 'both' ? ['us', 'ca'] : ($key === 'anz' ? ['au', 'nz'] : ($key === 'eu' ? ['eu', 'at', 'ch', 'fr', 'it'] : (in_array($key, ['at', 'ch', 'fr', 'it'], true) ? ['eu', $key] : [$key])));
            $shown = array_filter($regions, fn ($r) => in_array($r['cc'], $shows, true) || ($key === 'both' && $r['nav']));
            if ($shown) {
                $last[end($shown)['slug']][] = $key;
            }
        }
        return array_map(fn ($r) => $r + ['last' => implode(' ', $last[$r['slug']] ?? [])], $regions);
    }

    /** Most looked up first; Europe's best-known ones get a head start worth a few hundred lookups, since they're new here. */
    public function scopePopular($query)
    {
        $cases = implode(' ', array_map(fn ($i) => 'WHEN ? THEN ' . (400 - 5 * $i), array_keys(Europe::WELL_KNOWN)));
        return $query->orderByRaw("lookups + CASE slug {$cases} ELSE 0 END DESC", Europe::WELL_KNOWN)->orderBy('name');
    }

    /** Resorts the 15-minute refresh pass watches (isPriority), by these rules. */
    const PRIORITY_EDGE_LOW_C = -4.0;   // within 2 °C either side of the -2 °C snowmaking line
    const PRIORITY_EDGE_HIGH_C = 0.0;
    const PRIORITY_WINDOW_HOURS = 3;    // snowmaking about to start
    const PRIORITY_STORM_HOURS = 12;    // a storm about to start
    const PRIORITY_POPULAR = 30;        // most looked up over the last week
    const PRIORITY_POPULAR_DAYS = 7;

    /**
     * Whether a resort's answer is likely to change soon, so it's worth
     * checking NOAA every 15 minutes rather than hourly: right at the
     * snowmaking line, a snowmaking window or storm about to start (or a
     * storm under way), or among the most looked-up or subscribed resorts.
     * $resort: 'wetBulb' (°C), 'smNextStart', 'stormStart', 'stormEnd' (Carbon|null).
     */
    public static function isPriority(array $resort, Carbon $now, bool $popular = false): bool
    {
        if ($popular) {
            return true;
        }
        $wetBulb = $resort['wetBulb'] ?? null;
        if ($wetBulb !== null && $wetBulb >= self::PRIORITY_EDGE_LOW_C && $wetBulb <= self::PRIORITY_EDGE_HIGH_C) {
            return true;
        }
        $soon = fn (?Carbon $at, int $hours) => $at && $at->greaterThan($now) && $at->lessThanOrEqualTo($now->copy()->addHours($hours));
        if ($soon($resort['smNextStart'] ?? null, self::PRIORITY_WINDOW_HOURS)) {
            return true;
        }
        $start = $resort['stormStart'] ?? null;
        $end = $resort['stormEnd'] ?? null;
        if ($soon($start, self::PRIORITY_STORM_HOURS) || ($start && $end && $start->lessThanOrEqualTo($now) && $end->greaterThanOrEqualTo($now))) {
            return true;
        }
        return false;
    }

    /**
     * Ids of the enabled resorts that are a priority right now (isPriority),
     * counting the most looked up this week and any with an active alert.
     */
    public static function priorityIds(?Carbon $now = null): array
    {
        $now = $now ?: Carbon::now('UTC');
        $popular = \Illuminate\Support\Facades\DB::table(\AlbrightLabs\CanTheyMakeSnow\Classes\ResortHistory::LOOKUP_DAYS)
            ->where('date', '>=', $now->copy()->subDays(self::PRIORITY_POPULAR_DAYS)->toDateString())
            ->groupBy('resort_id')->orderByRaw('SUM(lookups) DESC')->limit(self::PRIORITY_POPULAR)
            ->pluck('resort_id')->all();
        $subscribed = Subscription::active()->whereNotNull('resort_id')->distinct()->pluck('resort_id')->all();
        $watched = array_flip(array_merge($popular, $subscribed));

        return self::isEnabled()->get(['id', 'last_wet_bulb', 'last_sm_next_start', 'last_storm_start', 'last_storm_end'])
            ->filter(fn (Resort $r) => self::isPriority([
                'wetBulb' => $r->last_wet_bulb === null ? null : (float) $r->last_wet_bulb,
                'smNextStart' => $r->last_sm_next_start,
                'stormStart' => $r->last_storm_start,
                'stormEnd' => $r->last_storm_end,
            ], $now, isset($watched[$r->id])))
            ->pluck('id')->values()->all();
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
            if (isset(self::SUBDIVISION_NAMES[$code]) && !in_array($code, $codes, true)) {
                $codes[] = $code;
            }
        }
        usort($codes, fn ($a, $b) => strcmp(self::SUBDIVISION_NAMES[$a], self::SUBDIVISION_NAMES[$b]));
        return array_slice($codes, 0, self::MAX_COMBINED_STATES);
    }

    /**
     * States' names as one phrase: "Vermont", "New York and Vermont",
     * "Maine, New Hampshire and Vermont".
     */
    public static function statesName(array $codes): string
    {
        $names = array_map(fn ($code) => self::SUBDIVISION_NAMES[$code] ?? $code, $codes);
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

    /** Canadian provinces and territories with ski areas (Release C, 2026-12). */
    const PROVINCE_NAMES = [
        'AB' => 'Alberta', 'BC' => 'British Columbia', 'MB' => 'Manitoba', 'NB' => 'New Brunswick',
        'NL' => 'Newfoundland and Labrador', 'NS' => 'Nova Scotia', 'ON' => 'Ontario', 'QC' => 'Quebec',
        'SK' => 'Saskatchewan', 'YT' => 'Yukon',
    ];

    /**
     * Japanese prefectures with resorts we track (2026-12). The codes are our own two letters
     * (the column is two wide), chosen to clash with no US state or territory or Canadian
     * province; they're never shown: stateLabel() gives the prefecture's name instead.
     */
    const PREFECTURE_NAMES = [
        'HK' => 'Hokkaido', 'AO' => 'Aomori', 'IW' => 'Iwate', 'AT' => 'Akita', 'YG' => 'Yamagata',
        'MG' => 'Miyagi', 'FS' => 'Fukushima', 'NI' => 'Niigata', 'NA' => 'Nagano', 'GM' => 'Gunma',
        'TG' => 'Tochigi', 'GF' => 'Gifu', 'TY' => 'Toyama', 'HY' => 'Hyogo', 'HS' => 'Hiroshima',
        'FU' => 'Fukui', 'IS' => 'Ishikawa', 'OY' => 'Okayama', 'YN' => 'Yamanashi', 'SH' => 'Shiga',
        'EH' => 'Ehime', 'TT' => 'Tottori', 'OI' => 'Oita', 'AI' => 'Aichi', 'SM' => 'Shimane',
    ];

    /**
     * Australian states with resorts (2026-12), our own two-letter codes as for Japan; shown as
     * Australians write them (AU_STATE_LABELS).
     */
    const AU_STATE_NAMES = ['NW' => 'New South Wales', 'VC' => 'Victoria', 'TS' => 'Tasmania'];
    const AU_STATE_LABELS = ['NW' => 'NSW', 'VC' => 'VIC', 'TS' => 'TAS'];

    /** New Zealand regions with ski areas (2026-12), our own two-letter codes; shown by name. */
    const NZ_REGION_NAMES = [
        'CB' => 'Canterbury', 'OT' => 'Otago', 'MW' => 'Manawatū-Whanganui', 'ML' => 'Marlborough',
        'WK' => 'Waikato', 'TK' => 'Taranaki', 'TM' => 'Tasman',
    ];

    /** Each country's subdivisions, in the countries' listing order. */
    const COUNTRY_SUBDIVISIONS = [
        'US' => self::STATE_NAMES, 'CA' => self::PROVINCE_NAMES, 'JP' => self::PREFECTURE_NAMES,
        'AU' => self::AU_STATE_NAMES, 'NZ' => self::NZ_REGION_NAMES,
        'AT' => Europe::AUSTRIA, 'CH' => Europe::SWITZERLAND, 'FR' => Europe::FRANCE, 'IT' => Europe::ITALY,
    ];

    /**
     * Every state, province and prefecture a resort can be in: state pages, slugs and
     * names work the same for all (/resorts/vermont, /resorts/quebec, /resorts/hokkaido).
     * No code is in two lists (a unit test guards this).
     */
    const SUBDIVISION_NAMES = self::STATE_NAMES + self::PROVINCE_NAMES + self::PREFECTURE_NAMES + self::AU_STATE_NAMES + self::NZ_REGION_NAMES + Europe::ALL;

    /** The countries in the order they're listed: the US, Canada, Japan, Australia, New Zealand, then Europe's. */
    const COUNTRY_ORDER = ['US' => 0, 'CA' => 1, 'JP' => 2, 'AU' => 3, 'NZ' => 4, 'AT' => 5, 'CH' => 6, 'FR' => 7, 'IT' => 8];

    /** The southern hemisphere's countries: their winter is June to October (Hemisphere). */
    const SOUTHERN = ['AU', 'NZ'];

    /**
     * The codes of a country ('US', 'JP', 'FR'...; 'ANZ' for Australia and New Zealand
     * together, 'EU' for Austria, Switzerland, France and Italy), for the country switch's per-country lists; 'ALL' for every code.
     * Anything else (no country chosen): North America, the switch's default, so the other
     * countries only show when they're chosen.
     */
    public static function countryCodes(?string $country): array
    {
        $country = strtoupper((string) $country);
        return match (true) {
            isset(self::COUNTRY_SUBDIVISIONS[$country]) => array_keys(self::COUNTRY_SUBDIVISIONS[$country]),
            $country === 'ANZ' => array_keys(self::AU_STATE_NAMES + self::NZ_REGION_NAMES),
            $country === 'EU' => array_keys(Europe::ALL),
            $country === 'ALL' => array_keys(self::SUBDIVISION_NAMES),
            default => array_keys(self::STATE_NAMES + self::PROVINCE_NAMES),
        };
    }

    /**
     * ISO 3166-2 codes, as OpenSkiMap has them, to ours: prefectures are numbers there ("JP-20"),
     * and Tasmania and Tasman are both "TAS". US and Canadian codes are the same as ours.
     */
    const ISO_CODES = [
        'JP-01' => 'HK', 'JP-02' => 'AO', 'JP-03' => 'IW', 'JP-04' => 'MG', 'JP-05' => 'AT', 'JP-06' => 'YG', 'JP-07' => 'FS', 'JP-09' => 'TG',
        'JP-10' => 'GM', 'JP-15' => 'NI', 'JP-16' => 'TY', 'JP-17' => 'IS', 'JP-18' => 'FU', 'JP-19' => 'YN', 'JP-20' => 'NA', 'JP-21' => 'GF',
        'JP-23' => 'AI', 'JP-25' => 'SH', 'JP-28' => 'HY', 'JP-31' => 'TT', 'JP-32' => 'SM', 'JP-33' => 'OY', 'JP-34' => 'HS', 'JP-38' => 'EH', 'JP-44' => 'OI',
        'AU-NSW' => 'NW', 'AU-VIC' => 'VC', 'AU-TAS' => 'TS',
        'NZ-CAN' => 'CB', 'NZ-OTA' => 'OT', 'NZ-MWT' => 'MW', 'NZ-MBH' => 'ML', 'NZ-WKO' => 'WK', 'NZ-TKI' => 'TK', 'NZ-TAS' => 'TM',
    ];

    /** Our code for an ISO 3166-2 one: "US-VT" is VT, "JP-20" is NA; one with no resorts of ours stays as it is ("JP-08"). */
    public static function codeFromIso(string $iso): string
    {
        $iso = strtoupper(trim($iso));
        return self::ISO_CODES[$iso] ?? (preg_match('/^(US|CA)-(\w+)$/', $iso, $m) ? $m[2] : Europe::code($iso));
    }

    /** The country of a state, province, prefecture or region code ('US' when unknown). */
    public static function countryOf(?string $code): string
    {
        static $of = null;
        if ($of === null) {
            $of = [];
            foreach (self::COUNTRY_SUBDIVISIONS as $country => $names) {
                $of += array_fill_keys(array_keys($names), $country);
            }
        }
        return $of[$code] ?? 'US';
    }

    /**
     * What's shown beside a resort's name: the code for the US and Canada ("VT", "BC"), the
     * usual short form in Australia ("NSW"), the name everywhere else ("Hokkaido", "Tyrol").
     */
    public static function stateLabel(?string $code): string
    {
        return self::AU_STATE_LABELS[$code] ?? self::PREFECTURE_NAMES[$code] ?? self::NZ_REGION_NAMES[$code] ?? Europe::ALL[$code ?? ''] ?? (string) $code;
    }

    /** Its name after "in": "the Canton of Jura". */
    public static function whereName(?string $code): string
    {
        $name = self::SUBDIVISION_NAMES[$code ?? ''] ?? (string) $code;
        return str_starts_with($name, 'Canton of ') ? "the {$name}" : $name;
    }

    /** Other ways to type its name: Europe::ALSO_KNOWN, and "Kitzbuehel" for Kitzbühel. */
    public static function alsoTyped(string $slug, string $name): array
    {
        $spelled = strtr($name, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'Ä' => 'Ae', 'Ö' => 'Oe', 'Ü' => 'Ue']);
        return array_merge($spelled !== $name ? [$spelled] : [], Europe::ALSO_KNOWN[$slug] ?? []);
    }

    /** For sorting groups by country (the US, Canada, Japan), then by name. */
    public static function countryRank(?string $country): int
    {
        return self::COUNTRY_ORDER[strtoupper((string) $country)] ?? 9;
    }

    /** The resort's country, from its state or province. */
    public function getCountryAttribute(): string
    {
        return self::countryOf($this->state);
    }
}
