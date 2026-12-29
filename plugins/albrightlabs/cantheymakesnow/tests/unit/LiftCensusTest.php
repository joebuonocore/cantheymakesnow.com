<?php

use PHPUnit\Framework\TestCase;
use AlbrightLabs\CanTheyMakeSnow\Classes\LiftCensus;

require_once __DIR__ . '/../../classes/LiftCensus.php';

class LiftCensusTest extends TestCase
{
    /** A straight lift from ($lon, $lat), $m metres north. */
    private function lift(string $type, ?string $name, float $lon, float $lat, float $m, array $extra = []): array
    {
        return array_filter(['n' => $name, 't' => $type, 'l' => [[$lon, $lat, 500], [$lon, $lat + $m / 111195, 800]]] + $extra, fn ($v) => $v !== null);
    }

    public function testStagesAreOneLiftAndStationLeftoversDontCount()
    {
        $census = LiftCensus::count([
            $this->lift('gondola', 'K-1 Express Gondola', -72.80, 43.61, 2000),
            $this->lift('gondola', null, -72.80, 43.61, 30),                       // a station track
            $this->lift('gondola', 'Skyeship Express Gondola Stage 1', -72.75, 43.61, 1500),
            $this->lift('gondola', 'Skyeship Express Gondola Stage 2', -72.75, 43.6235, 1500),
            $this->lift('magic_carpet', null, -72.79, 43.60, 40),                   // short, but a real carpet
        ]);
        $this->assertSame(3, $census['total']);
        $this->assertSame([['gondola', '2 gondolas'], ['carpet', '1 magic carpet']],
            array_map(fn ($t) => [$t['key'], $t['n'] . ' ' . $t['label']], $census['byType']));
    }

    /** Which of these are one lift: pieces given as [type, name, from, to], points as [metres east, metres north, height]. */
    private function counted(array ...$pieces): int
    {
        $at = fn (array $p) => [11 + $p[0] / (111195 * cos(deg2rad(46.5))), 46.5 + $p[1] / 111195, $p[2]];
        return LiftCensus::count(array_map(fn ($p) => array_filter(['t' => $p[0], 'n' => $p[1], 'l' => [$at($p[2]), $at($p[3])]]), $pieces))['total'];
    }

    public function testALiftDrawnInPiecesIsOneLift()
    {
        // Val Gardena's Raschötz: out of order, with both sides of its passing loop, one piece unnamed, one a little apart.
        $this->assertSame(1, $this->counted(
            ['funicular', 'Raschötz', [0, 600, 1686], [0, 700, 1717]], ['funicular', 'Raschötz', [0, 0, 1455], [0, 600, 1686]],
            ['funicular', null, [0, 700, 1717], [0, 800, 1748]], ['funicular', null, [0, 700, 1717], [5, 800, 1748]], ['funicular', 'Raschötz', [0, 817, 1750], [0, 900, 1800]],
        ));
        // Stoos: no piece has a name.
        $this->assertSame(1, $this->counted(['funicular', null, [0, 0, 550], [0, 500, 900]], ['funicular', null, [0, 500, 900], [0, 900, 1302]]));
        // Moléson: an unnamed passing loop halfway up.
        $this->assertSame(1, $this->counted(['funicular', null, [8, 500, 1347], [8, 623, 1392]], ['funicular', 'Moléson-Plan Francey', [0, 0, 1112], [0, 1180, 1515]]));
        // St. Moritz: two railways that meet, with an unnamed piece in the first.
        $this->assertSame(2, $this->counted(
            ['funicular', 'St. Moritz-Chantarella', [0, 0, 1800], [0, 300, 1900]], ['funicular', null, [0, 300, 1900], [0, 500, 1990]], ['funicular', 'Chantarella-Corviglia', [0, 560, 2000], [0, 1500, 2480]],
        ));
        // Engelberg's Trübsee-Hopper dips on its way; Grindelwald's Firstbahn turns at a mid-station; Männlichen's halves are 26 m apart.
        $this->assertSame(1, $this->counted(['chair_lift', 'Hopper', [0, 0, 1800], [0, -546, 1816]], ['chair_lift', 'Hopper', [0, 0, 1800], [0, 244, 1841]]));
        $this->assertSame(1, $this->counted(['gondola', 'Firstbahn', [0, 0, 1400], [0, -886, 1185]], ['gondola', 'Firstbahn', [0, 0, 1400], [1400, -700, 1790]]));
        $this->assertSame(1, $this->counted(['gondola', 'Männlichenbahn', [0, 0, 950], [0, 2973, 1550]], ['gondola', 'Männlichenbahn', [0, 2999, 1551], [0, 6000, 2230]]));
        // Skyway Monte Bianco's mid-station is wider still. St. Moritz's Margun T-bar goes over a crest. Flégère's Floria is drawn twice.
        $this->assertSame(1, $this->counted(['cable_car', 'Skyway', [0, 0, 1300], [0, 1533, 2170]], ['cable_car', 'Skyway', [0, 1564, 2173], [0, 3866, 3466]]));
        $this->assertSame(1, $this->counted(['platter', 'Margun', [0, 0, 2600], [0, 589, 2717]], ['platter', 'Margun', [0, 589, 2717], [0, 726, 2687]]));
        $this->assertSame(1, $this->counted(['platter', 'Floria', [0, 0, 2100], [0, 382, 2224]], ['platter', 'Floria', [0, 382, 2224], [0, 0, 2100]]));
        // Alpe d'Huez: a 33 m station track with a name isn't a gondola; a short tram is one.
        $this->assertSame(1, $this->counted(['gondola', 'Pic Blanc', [0, 0, 2700], [0, 33, 2700]], ['cable_car', 'Petit Moriond', [500, 0, 1600], [500, 145, 1650]]));
        // Les Saisies' Chardons: a carpet in three touching pieces. Fieberbrunn: a drag lift's, unnamed.
        $this->assertSame(1, $this->counted(['magic_carpet', 'Chardons', [0, 0, 1600], [0, 113, 1616]], ['magic_carpet', 'Chardons', [0, 113, 1616], [0, 137, 1620]], ['magic_carpet', 'Chardons', [0, 137, 1620], [0, 192, 1625]]));
        $this->assertSame(1, $this->counted(['drag_lift', null, [0, 0, 1600], [0, 65, 1614]], ['drag_lift', null, [0, 65, 1614], [0, 126, 1621]]));
    }

    public function testGermanStagesAreOneLift()
    {
        $names = fn (string ...$names) => LiftCensus::count(array_map(fn ($n, $k) => $this->lift('gondola', $n, 11.0 + $k / 10, 46.5, 1500), $names, array_keys($names)))['byType'][0]['names'];
        $this->assertSame(['Millennium-Express'], $names('Millennium-Express Sektion II', 'Millennium-Express Sektion I', 'Millennium-Express Sektion III'));
        $this->assertSame(['Wiedersbergerhornbahn'], $names('Wiedersbergerhornbahn (Sektion II)', 'Wiedersbergerhornbahn (Sektion I)'));
        $this->assertSame(['Weisshornbahn'], $names('Weisshornbahn 1. Sektion', 'Weisshornbahn 2. Sektion'));
        $this->assertSame(['SeeJet'], $names('SeeJet Sektion 1 (Unterterzen - Oberterzen)', 'SeeJet Sektion 2 (Oberterzen - Tannenboden)'));
        $this->assertSame(['Dantercëpies I', 'Dantercëpies II'], $names('Dantercëpies I', 'Dantercëpies II'));
    }

    public function testLiftsBesideEachOtherOrInARowStaySeparate()
    {
        // White Pass and Andermatt: carpets side by side, a few metres apart, starting level or not.
        $this->assertSame(2, $this->counted(['magic_carpet', 'Carpet', [0, 0, 1400], [0, 60, 1405]], ['magic_carpet', 'Carpet', [27, 0, 1400], [40, 58, 1405]]));
        $this->assertSame(2, $this->counted(['magic_carpet', 'Carpet', [0, 0, 1400], [0, 114, 1423]], ['magic_carpet', 'Carpet', [1.9, 0, 1400], [1.9, 114, 1423]]));
        // Two carpets in a row with a gap, and two unnamed chairs in a row (Iwakisan Hyakuzawa).
        $this->assertSame(2, $this->counted(['magic_carpet', 'Kinderland', [0, 0, 1400], [0, 60, 1405]], ['magic_carpet', 'Kinderland', [0, 76, 1406], [0, 140, 1412]]));
        $this->assertSame(2, $this->counted(['chair_lift', null, [0, 0, 300], [0, 725, 516]], ['chair_lift', null, [0, 741, 517], [0, 1800, 720]]));
        // Twin chairlifts (Ryuoo). Two T-bars that meet at a top with a gap between.
        $this->assertSame(2, $this->counted(['chair_lift', 'V4', [0, 0, 1000], [0, 395, 1072]], ['chair_lift', 'V4', [8, 0, 1000], [8, 395, 1072]]));
        $this->assertSame(2, $this->counted(['t-bar', 'Gipfel', [0, 0, 1200], [0, 500, 1300]], ['t-bar', 'Gipfel', [0, 1015, 1200], [0, 515, 1300]]));
        // Twin T-bars, and two platters that climb either side of a valley from one point (Mt Lyford).
        $this->assertSame(2, $this->counted(['t-bar', 'Dorflift', [0, 0, 1200], [0, 550, 1350]], ['t-bar', 'Dorflift', [5, 0, 1200], [5, 550, 1350]]));
        $this->assertSame(2, $this->counted(['drag_lift', 'Valley Platters', [0, 0, 1200], [0, 236, 1283]], ['drag_lift', 'Valley Platters', [0, 0, 1200], [0, -200, 1241]]));
        // Two funiculars far apart, neither named.
        $this->assertSame(2, $this->counted(['funicular', null, [0, 0, 550], [0, 500, 900]], ['funicular', null, [900, 0, 550], [900, 500, 900]]));
    }

    public function testLowerAndUpperMergeOnlyWhenTheyMeet()
    {
        $census = LiftCensus::count([
            $this->lift('gondola', 'Village Gondola Lower', -122.95, 50.11, 1500),
            $this->lift('gondola', 'Village Gondola Upper', -122.95, 50.1235, 1500),   // starts where Lower ends
            $this->lift('chair_lift', 'Lower Valley', -122.90, 50.10, 800, ['o' => 4]),
            $this->lift('chair_lift', 'Upper Valley', -122.85, 50.20, 800, ['o' => 4]), // far away: its own lift
        ]);
        $this->assertSame(3, $census['total']);
        $this->assertSame(['1 gondola', '2 quad chairlifts'], array_map(fn ($t) => $t['n'] . ' ' . $t['label'], $census['byType']));
    }

    public function testTypesAreNamedExactlyAndNotGuessed()
    {
        $census = LiftCensus::count([
            $this->lift('cable_car', 'Aerial Tram', -72.50, 44.93, 2000),
            $this->lift('mixed_lift', 'Telemix', -72.50, 44.90, 1200),
            $this->lift('chair_lift', 'Summit Express', -72.51, 44.92, 1200, ['o' => 4, 'd' => true, 'b' => true]),
            $this->lift('chair_lift', 'Valley Express', -72.52, 44.92, 1200, ['o' => 4]),   // "Express", but no data: not called high-speed
            $this->lift('chair_lift', 'Old Double', -72.53, 44.92, 900, ['o' => 2, 'd' => false]),
            $this->lift('chair_lift', 'Mystery', -72.54, 44.92, 900),
            $this->lift('t-bar', 'Bunny T', -72.55, 44.92, 300),
        ]);
        $this->assertSame([
            '1 aerial tram', '1 chondola', '1 high-speed quad (bubbles 1)', '1 fixed-grip double', '1 quad chairlift', '1 chairlift', '1 T-bar',
        ], array_map(fn ($t) => $t['n'] . ' ' . $t['label'] . ($t['bubbles'] ? " (bubbles {$t['bubbles']})" : ''), $census['byType']));
    }

    public function testWikipediaSaysHighSpeedOrFixedGripByName()
    {
        $wiki = [
            ['name' => 'Skye Peak Express', 'type' => 'High-speed quad'],
            ['name' => 'K-I Gondola', 'type' => 'Gondola'],
            ['name' => 'Snowshed', 'type' => 'Fixed-grip quad'],
        ];
        $census = LiftCensus::count([
            $this->lift('chair_lift', 'Skye Peak Express Quad', -72.80, 43.61, 1200, ['o' => 4]),
            $this->lift('chair_lift', 'Snowshed Express Quad', -72.81, 43.61, 900, ['o' => 4]),
            $this->lift('chair_lift', 'Bear Mountain Quad', -72.82, 43.61, 900, ['o' => 4]),
        ], $wiki);
        $this->assertSame(['1 high-speed quad', '1 fixed-grip quad', '1 quad chairlift'], array_map(fn ($t) => $t['n'] . ' ' . $t['label'], $census['byType']));
    }

    public function testAnExactNameWinsAndApostrophesDontMatter()
    {
        $wiki = [
            ['name' => 'Snowdon', 'type' => 'Fixed-grip quad'],
            ['name' => 'Snowdon Six', 'type' => 'High-speed six'],
            ['name' => 'Needles Eye Express', 'type' => 'High-speed quad'],
        ];
        $census = LiftCensus::count([
            $this->lift('chair_lift', 'Snowdon Six', -72.80, 43.61, 1200, ['o' => 6]),
            $this->lift('chair_lift', "Needle's Eye Express Quad", -72.81, 43.61, 900, ['o' => 4]),
        ], $wiki);
        $this->assertSame(['1 high-speed six-pack', '1 high-speed quad'], array_map(fn ($t) => $t['n'] . ' ' . $t['label'], $census['byType']));
        $this->assertSame([6, 4], array_column($census['byType'], 'seats'));
    }
}
