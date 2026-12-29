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

    public function testALiftDrawnInPiecesIsOneLift()
    {
        $piece = fn (string $type, string $name, array $from, array $to) => ['n' => $name, 't' => $type, 'l' => [$from, $to]];
        $census = LiftCensus::count([
            // Three pieces of one funicular, end to end, out of order; its passing loop's two sides.
            $piece('funicular', 'Raschötz', [11.6756, 46.5875, 1686], [11.6759, 46.5883, 1717]),
            $piece('funicular', 'Raschötz', [11.6736, 46.5819, 1455], [11.6756, 46.5875, 1686]),
            $piece('funicular', 'Raschötz', [11.6759, 46.5883, 1717], [11.6764, 46.5896, 1748]),
            $piece('funicular', 'Raschötz', [11.6759, 46.5883, 1717], [11.6764, 46.5896, 1748]),
            // Two short carpets of one name side by side.
            $piece('magic_carpet', 'Magic Carpet', [11.60, 46.50, 1200], [11.60, 46.5005, 1206]),
            $piece('magic_carpet', 'Magic Carpet', [11.60015, 46.50, 1200], [11.60015, 46.5005, 1206]),
            // Twin tows side by side, and two lifts of one name that meet only at the top.
            $piece('t-bar', 'Dorflift', [11.70, 46.50, 1200], [11.70, 46.505, 1350]),
            $piece('t-bar', 'Dorflift', [11.70005, 46.50, 1200], [11.70005, 46.505, 1350]),
            $piece('platter', 'Gipfel', [11.80, 46.50, 1200], [11.80, 46.505, 1350]),
            $piece('platter', 'Gipfel', [11.80, 46.51, 1210], [11.80, 46.505, 1350]),
        ]);
        $this->assertSame([['funicular', 1], ['T-bars', 2], ['platter lifts', 2], ['magic carpets', 2]], array_map(fn ($t) => [$t['label'], $t['n']], $census['byType']));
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
