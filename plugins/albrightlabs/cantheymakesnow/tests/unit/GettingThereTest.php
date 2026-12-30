<?php

use PHPUnit\Framework\TestCase;
use AlbrightLabs\CanTheyMakeSnow\Classes\GettingThere;

require_once __DIR__ . '/../../classes/GettingThere.php';

class GettingThereTest extends TestCase
{
    protected function tearDown(): void
    {
        GettingThere::use(null);
    }

    public function testTrainThenBus()
    {
        GettingThere::use(['resorts' => [
            'a' => ['from' => 'Tokyo', 'rail' => ['line' => 'Hokuriku Shinkansen', 'station' => 'Iiyama', 'minutes' => 100], 'last' => ['mode' => 'local bus', 'minutes' => 25], 'total' => 125, 'source' => 'https://example.com/a'],
            'b' => ['from' => 'Tokyo', 'rail' => ['line' => 'Hokuriku Shinkansen', 'station' => 'Nagano', 'minutes' => null], 'last' => ['mode' => 'limited express bus', 'minutes' => null], 'total' => 170, 'source' => 'https://example.com/b'],
            'c' => ['from' => 'New Chitose Airport', 'rail' => null, 'last' => ['mode' => 'express bus', 'minutes' => 196], 'total' => 196, 'source' => 'https://example.com/c'],
            'd' => ['from' => 'Tokyo', 'rail' => null, 'last' => null, 'total' => null, 'source' => 'https://example.com/d'],
        ]]);
        // The total adds nothing when it's the two legs added up.
        $this->assertSame(['text' => 'Hokuriku Shinkansen from Tokyo to Iiyama (1 h 40 min), then local bus (25 min)', 'total' => null, 'source' => 'https://example.com/a', 'train' => null, 'public' => 'Hokuriku Shinkansen from Tokyo to Iiyama (1 h 40 min), then local bus (25 min).'], GettingThere::summary('a'));
        $this->assertSame('About 2 h 50 min from Tokyo in all', GettingThere::summary('b')['total']);
        $this->assertSame(['text' => 'Express bus (3 h 16 min) from New Chitose Airport', 'total' => null, 'source' => 'https://example.com/c', 'train' => null, 'public' => 'Express bus (3 h 16 min) from New Chitose Airport.'], GettingThere::summary('c'));
        $this->assertNull(GettingThere::summary('d'));
        $this->assertNull(GettingThere::summary('nope'));
        // Australia and New Zealand: a sentence or two, as the resort states it.
        GettingThere::use(['resorts' => ['e' => ['text' => 'Snow chains must be carried at all times. A ski bus runs daily from Queenstown.', 'source' => 'https://example.com/e']]]);
        $this->assertSame(['text' => 'Snow chains must be carried at all times. A ski bus runs daily from Queenstown.', 'total' => null, 'source' => 'https://example.com/e', 'train' => null, 'public' => 'A ski bus runs daily from Queenstown.'], GettingThere::summary('e'));
        // Without a car: nothing about chains, nothing that starts nowhere, and no bus we didn't find.
        GettingThere::use(['resorts' => [
            'chains' => ['text' => 'Always carry chains. The road is unsealed.', 'source' => 'https://example.com', 'train' => 'none'],
            'nowhere' => ['from' => null, 'rail' => null, 'last' => ['mode' => 'shuttle bus', 'minutes' => 10], 'total' => null, 'source' => 'https://example.com'],
            'station' => ['text' => 'The nearest train station is St. Johann in Tirol. The road from Waidring requires snow chains when it snows.', 'source' => 'https://example.com', 'train' => 'taxi'],
            'taxi' => ['from' => 'Tokyo', 'rail' => ['line' => 'Joetsu Shinkansen', 'station' => 'Urasa', 'minutes' => 90], 'last' => ['mode' => 'taxi', 'minutes' => 10], 'total' => 100, 'source' => 'https://example.com', 'train' => 'taxi']]]);
        $this->assertSame([null, null, 'The nearest train station is St. Johann in Tirol. We found no bus on from there.', 'Joetsu Shinkansen from Tokyo to Urasa (1 h 30 min), then taxi (10 min).'],
            array_map(fn ($s) => GettingThere::summary($s)['public'], ['chains', 'nowhere', 'station', 'taxi']));
    }

    public function testTheFileIsWellFormed()
    {
        GettingThere::use(null);
        $all = GettingThere::all()['resorts'];
        $this->assertGreaterThan(30, count($all));
        foreach ($all as $slug => $e) {
            $this->assertStringStartsWith('http', $e['source'], $slug);
            $this->assertNotNull(GettingThere::summary($slug), $slug);
        }
    }

    public function testNoDirectionGoesFromAPlaceToItself()
    {
        foreach (array_keys(GettingThere::all()['resorts']) as $slug) {
            $text = GettingThere::summary($slug)['text'] ?? '';
            $this->assertDoesNotMatchRegularExpression('/ from ([\w-]+) (to|from) \1\b| Line[^,]* from [^,]* from |not (named|stated)/u', $text, $slug);
        }
    }
}
