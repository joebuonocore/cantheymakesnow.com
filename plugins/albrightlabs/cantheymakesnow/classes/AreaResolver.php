<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

/**
 * Turns what someone typed (a resort name or a town) or their location into
 * a point and a town name, for area alerts and the trip planner. Resort
 * names cost nothing; towns use the (throttled) Google geocode; NOAA names
 * the nearest town and confirms the point is in the US. In Canada (no NOAA
 * coverage) the geocoder's own town name is used. Never the visitor's own words: the name goes
 * into emails, and anyone can sign up any address.
 */
class AreaResolver
{
    /**
     * An area's centre and name: ['label', 'lat', 'lon'] rounded to two
     * decimals (about a kilometre), or ['error' => message].
     */
    public static function resolve(string $place, ?float $lat, ?float $lon): array
    {
        $report = new SnowReport();
        if ($lat !== null && $lon !== null) {
            $place = ''; // the point decides: text sent beside it would end up in our emails unread
            if (!$report->isValidCoordinate($lat, $lon)) {
                return ['error' => "Those coordinates don't look right. Try typing your town instead."];
            }
        } elseif ($resort = $report->matchResortName($place)) {
            return ['label' => $resort->label, 'lat' => round((float) $resort->lat, 2), 'lon' => round((float) $resort->lon, 2)];
        } else {
            $geocode = $report->geocode($place);
            if (isset($geocode['error'])) {
                return ['error' => SnowReport::errorMessage($geocode['error'])];
            }
            [$lat, $lon] = [$geocode['lat'], $geocode['lon']];
            if (SnowReport::openMeteoPlace($geocode['country'] ?? 'US', $lat, $lon)) {
                return ['label' => $geocode['label'] ?? 'your area', 'lat' => round($lat, 2), 'lon' => round($lon, 2)];
            }
        }

        // NOAA names the nearest town for free, and confirms the point is in the US. Any coordinates
        // can be sent here, so it's throttled like the forecast lookups.
        if (SnowReport::inOpenMeteoBox($lat, $lon)) {
            return ['label' => ($place === '' ? 'your location' : 'your area'), 'lat' => round($lat, 2), 'lon' => round($lon, 2)];
        }
        if (!Throttle::lookup()) {
            return ['error' => SnowReport::errorMessage('rate_limited')];
        }
        $points = (new NoaaClient())->points(round($lat, 2), round($lon, 2));
        if (!$points['ok'] && $points['error'] === 'not_found' && SnowReport::inCanadaBox($lat, $lon)) {
            return ['label' => ($place === '' ? 'your location' : 'your area'), 'lat' => round($lat, 2), 'lon' => round($lon, 2)];
        }
        if (!$points['ok']) {
            return ['error' => SnowReport::errorMessage($points['error'] === 'not_found' ? 'outside_us' : 'weather_unavailable')];
        }
        $town = $points['data']['properties']['relativeLocation']['properties'] ?? [];
        $label = isset($town['city'], $town['state']) ? "{$town['city']}, {$town['state']}" : ($place === '' ? 'your location' : 'your area');

        return ['label' => $label, 'lat' => round($lat, 2), 'lon' => round($lon, 2)];
    }

    /**
     * resolve() for a point that came with a name (a saved starting place, a trip's town): the name is looked
     * up, and what we find there is used if it's where the point is, so an email can say "Zermatt" and not
     * "your location". Never the words themselves, and the point when they don't lead there.
     */
    public static function named(string $place, ?float $lat, ?float $lon): array
    {
        if ($place !== '' && $lat !== null && $lon !== null) {
            $found = self::resolve($place, null, null);
            if (!isset($found['error']) && AreaAlerts::distanceMi($lat, $lon, $found['lat'], $found['lon']) <= 25) {
                return $found;
            }
        }
        return self::resolve($place, $lat, $lon);
    }
}
