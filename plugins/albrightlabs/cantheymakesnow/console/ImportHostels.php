<?php namespace AlbrightLabs\CanTheyMakeSnow\Console;

use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use AlbrightLabs\CanTheyMakeSnow\Classes\AreaAlerts;
use AlbrightLabs\CanTheyMakeSnow\Models\Resort;

/**
 * Hostels near US and Canadian resorts from OpenStreetMap, into data/map-hostels.json: up to three a
 * resort within 20 miles in a straight line, nearest first. Run by hand each fall. Nobody has checked
 * them (SkiCulture says so on the page), so the ones the map says are shut or only open in summer are left out.
 * Kept apart from data/ski-culture.json: this file is OpenStreetMap data (ODbL).
 */
class ImportHostels extends Command
{
    const MILES = 20;
    const MOST = 3;
    /**
     * Known not to be there for a winter guest, by name (December 2026): closed or for sale, only open in summer, for hikers
     * or cyclists on a trail, or the same place as one we've confirmed.
     */
    const SKIP = '/hik(er|ing)|Edith Cavell|Whiskey Jack|HI Shuswap|North Fork Hostel|Campbellton|Weisel|C&N Backpackers|Bacon Bike|^Burlington Hostel|Fireweed|Hostelling International Syracuse|Purcell House|Stagecoach Stop'
        . '|Jackass|Piano Bar|Burnaby Rentals|Rattle River|Grand Canyon International|Kincora|Boots Off|Standing Bear|Laurel Hostel|Nolichucky|Greasy Creek|Natures Inn|Treasure State|Magog-Orford|HI Mont-Tremblant/iu';
    /** Half of what's tagged as a hostel is a youth camp, a retreat or a shelter: only what calls itself one. */
    const HOSTEL = '/hostel|hostal|auberges? (de |pour )?(la )?jeunesse|auberge internation|bunk|backpack|\bHI\b/iu';

    protected $signature = 'ctms:import-hostels {--from= : Read this saved Overpass answer instead of asking for one}';
    protected $description = 'Find hostels near US and Canadian resorts on OpenStreetMap';

    public function handle()
    {
        $json = $this->option('from') ? json_decode((string) @file_get_contents($this->option('from')), true)
            : Http::withHeaders(['User-Agent' => 'hostel-import/1.0'])->timeout(180)->asForm()
                ->post('https://overpass-api.de/api/interpreter', ['data' => '[out:json][timeout:150];nwr["tourism"="hostel"]["name"](24,-170,71,-52);out center tags;'])->json();
        $hostels = array_values(array_filter(array_map([self::class, 'read'], $json['elements'] ?? [])));
        if (count($hostels) < 100) {
            $this->error('Only ' . count($hostels) . ' hostels read; nothing saved.');
            return 1;
        }
        $out = [];
        foreach (Resort::isEnabled()->whereIn('state', Resort::countryCodes('NA'))->orderBy('slug')->get(['slug', 'lat', 'lon']) as $r) {
            $near = array_map(fn ($h) => ['name' => $h['name'], 'miles' => round(AreaAlerts::distanceMi((float) $r->lat, (float) $r->lon, $h['lat'], $h['lon']), 1), 'url' => $h['url']], $hostels);
            $near = array_filter($near, fn ($h) => $h['miles'] <= self::MILES);
            usort($near, fn ($a, $b) => [$a['miles'], $a['name']] <=> [$b['miles'], $b['name']]);
            // (One hostel can be mapped twice: as a building and as a point.)
            $near = array_slice(array_values(array_column(array_reverse($near), null, 'name')), -self::MOST * 5);
            usort($near, fn ($a, $b) => [$a['miles'], $a['name']] <=> [$b['miles'], $b['name']]);
            if ($near) {
                $out[$r->slug] = array_map(fn ($h) => array_filter($h, fn ($v) => $v !== null), array_slice($near, 0, self::MOST));
            }
        }
        file_put_contents(dirname(__DIR__) . '/data/map-hostels.json', json_encode(['source' => 'OpenStreetMap contributors (ODbL), openstreetmap.org/copyright', 'checked' => Carbon::now()->toDateString(), 'resorts' => $out], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
        $this->info(count($hostels) . ' hostels on the map; ' . count($out) . ' resorts have one within ' . self::MILES . ' miles.');
        return 0;
    }

    /** One mapped hostel: name, lat, lon, url (or null); null for one that's shut, private or for summer. */
    public static function read(array $e): ?array
    {
        $t = $e['tags'] ?? [];
        $lat = $e['lat'] ?? $e['center']['lat'] ?? null;
        $lon = $e['lon'] ?? $e['center']['lon'] ?? null;
        $name = trim((string) ($t['name'] ?? ''));
        $summer = preg_match('/^(apr|may|jun|jul)\w*\b.{0,12}-\s*(aug|sep|oct|nov)/i', (string) ($t['opening_hours'] ?? '')) || in_array($t['seasonal'] ?? '', ['summer', 'spring;summer', 'summer;autumn', 'spring;summer;autumn'], true);
        if ($name === '' || !$lat || !$lon || $summer || in_array($t['access'] ?? '', ['private', 'no'], true)
            || preg_grep('/^(disused|abandoned|demolished|was|closed)(:|$)/', array_keys($t)) || in_array($t['opening_hours'] ?? '', ['closed', 'off'], true)) {
            return null;
        }
        $url = trim((string) ($t['website'] ?? $t['contact:website'] ?? $t['url'] ?? ''));
        if ((!preg_match(self::HOSTEL, $name) && !preg_match('/hostel/i', $url)) || preg_match(self::SKIP, $name)) {
            return null;
        }
        return ['name' => $name, 'lat' => (float) $lat, 'lon' => (float) $lon, 
            // Its place on the map, not the website written there: several of those now belong to someone else (one to a betting site).
            'url' => in_array($e['type'] ?? '', ['node', 'way', 'relation'], true) && !empty($e['id']) ? "https://www.openstreetmap.org/{$e['type']}/" . (int) $e['id'] : null];
    }
}
