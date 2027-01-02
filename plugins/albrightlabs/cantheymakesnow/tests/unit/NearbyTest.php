<?php

use PHPUnit\Framework\TestCase;
use AlbrightLabs\CanTheyMakeSnow\Classes\DayVerdict;
use AlbrightLabs\CanTheyMakeSnow\Classes\Nearby;

require_once __DIR__ . '/../../classes/AreaAlerts.php';
require_once __DIR__ . '/../../classes/DayVerdict.php';
require_once __DIR__ . '/../../classes/Nearby.php';

/** The hills offered after "Should I go?": which ones, in what order, and what's said when there are none. */
class NearbyTest extends TestCase
{
    const DATES = ['2027-01-08', '2027-01-09', '2027-01-10'];
    const MILE = 1 / 69.09; // degrees of latitude

    /** A resort's own days as stored: 'poor good' and so on, a "?" for a day it may not open, "-" for no day. */
    private function kept(string $ratings, array $dates = self::DATES): array
    {
        $out = [];
        foreach (explode(' ', $ratings) as $i => $word) {
            $rating = rtrim($word, '?');
            $out[] = ['date' => $dates[$i], 'rating' => $rating, 'score' => DayVerdict::SCORES[$rating], 'early' => false, 'new' => null, 'kinds' => str_ends_with($word, '?') ? ['check'] : []];
        }
        return $out;
    }

    /** A hill $miles north of (45, -72), as DayRatings::all() has it. */
    private function hill(string $name, float $miles, string $ratings, float $lon = -72.0, array $dates = self::DATES): array
    {
        $days = [];
        foreach (explode(' ', $ratings) as $i => $word) {
            if ($word !== '-') {
                $rating = rtrim($word, '?');
                $days[$dates[$i]] = [$rating, DayVerdict::SCORES[$rating], false, str_ends_with($word, '?'), null];
            }
        }
        return ['name' => $name, 'state' => 'VT', 'lat' => 45 + $miles * self::MILE, 'lon' => $lon, 'zone' => 'America/New_York', 'days' => $days];
    }

    private function find(string $mine, array $hills): ?array
    {
        return Nearby::find('here', 45.0, -72.0, $this->kept($mine), ['here' => $this->hill('Here', 0, 'powder powder powder')] + $hills);
    }

    private function names(array $found): array
    {
        return array_column($found['hills'], 'slug');
    }

    public function testOnlyHillsRatedHigherOnOneOfTheDays()
    {
        $found = $this->find('fair good fair', [
            'same' => $this->hill('Same', 10, 'fair good fair'),
            'lower' => $this->hill('Lower', 12, 'poor fair poor'),
            'once' => $this->hill('Once', 20, 'fair good good'),
            'far' => $this->hill('Far', 130, 'powder powder powder'),
        ]);
        $this->assertSame(['once'], $this->names($found));
        $this->assertSame([3, 100, false], [$found['open'], $found['radius'], $found['closed']]);
        $this->assertSame(20, $found['hills'][0]['distanceMi']);
        // Its ratings for the three days here, as the rating pill takes them, and which of them are better.
        $days = $found['hills'][0]['days'];
        $this->assertSame(self::DATES, array_column($days, 'date'));
        $this->assertSame([['Fri', 'Fair', false], ['Sat', 'Good', false], ['Sun', 'Good', true]], array_map(fn ($d) => [$d['short'], $d['label'], $d['up']], $days));
        $this->assertSame('2027-01-09', $found['hills'][0]['best']['date']);
    }

    public function testHowMuchBetterAgainstHowNear()
    {
        // A step for every 100 miles: Powder an hour away beats Good next door, and a little further is no reason to skip the nearer of two equals.
        $this->assertSame(['powder', 'good', 'later'], $this->names($this->find('poor poor poor', [
            'good' => $this->hill('Good', 5, 'good poor poor'),
            'powder' => $this->hill('Powder', 60, 'powder poor poor'),
            'later' => $this->hill('Later', 70, 'poor poor good'),
            'weak' => $this->hill('Weak', 90, 'fair poor poor'),
        ])));
        // Better on more of the days counts too, a quarter as much.
        $this->assertSame(['all', 'one'], $this->names($this->find('fair fair fair', ['one' => $this->hill('One', 20, 'good fair fair'), 'all' => $this->hill('All', 40, 'good good good'), 'x' => $this->hill('X', 1, 'poor poor poor')])));
        // A real tie: the same place and the same days. Always the same order.
        $twins = ['b-side' => $this->hill('B side', 15, 'good good good'), 'a-side' => $this->hill('A side', 15, 'good good good'), 'x' => $this->hill('X', 1, 'fair fair fair')];
        $this->assertSame(['a-side', 'b-side'], $this->names($this->find('fair fair fair', $twins)));
        $this->assertSame(['a-side', 'b-side'], $this->names($this->find('fair fair fair', array_reverse($twins, true))));
    }

    public function testADayItMayNotOpenOrIsClosedIsNoReasonToGo()
    {
        $found = $this->find('fair fair fair', [
            'unsure' => $this->hill('Unsure', 10, 'powder? powder? powder?'),
            'shut' => $this->hill('Shut', 11, 'closed closed closed'),
            'weekend' => $this->hill('Weekend', 12, 'closed good powder?'),
            'plain' => $this->hill('Plain', 13, 'fair fair fair'),
        ]);
        $this->assertSame(['weekend'], $this->names($found));
        $this->assertSame(['closed', 'good', 'powder'], array_column($found['hills'][0]['days'], 'rating'));
        $this->assertSame([false, false, true], array_column($found['hills'][0]['days'], 'check'));
        $this->assertSame([2, 200], [$found['open'], $found['radius']], 'two open hills are too few, so we look further');
    }

    public function testFewerThanThreeWithinAHundredMilesLooksTwiceAsFar()
    {
        $two = ['a' => $this->hill('A', 10, 'poor poor poor'), 'b' => $this->hill('B', 20, 'poor poor poor'), 'far' => $this->hill('Far', 150, 'good good good'), 'further' => $this->hill('Further', 205, 'powder powder powder')];
        $found = $this->find('fair fair fair', $two);
        $this->assertSame([['far'], 3, 200], [$this->names($found), $found['open'], $found['radius']]);
        $found = $this->find('fair fair fair', $two + ['c' => $this->hill('C', 99, 'fair fair fair')]);
        $this->assertSame([[], 3, 100], [$this->names($found), $found['open'], $found['radius']]);
    }

    public function testAResortClosedForTheSeasonGetsTheNearestOpenHills()
    {
        $hills = ['far' => $this->hill('Far', 60, 'powder powder powder'), 'near' => $this->hill('Near', 10, 'poor poor poor'), 'next' => $this->hill('Next', 30, 'closed closed fair'), 'shut' => $this->hill('Shut', 1, 'closed closed closed')];
        $found = $this->find('closed closed closed', $hills);
        $this->assertSame([true, ['near', 'next', 'far']], [$found['closed'], $this->names($found)]);
        // A hill's best day there is one it's known to be open on.
        $maybe = $this->find('closed closed closed', ['a' => $this->hill('A', 10, 'fair powder? good'), 'b' => $this->hill('B', 20, '- powder? -')]);
        $this->assertSame(['2027-01-10', null], [$maybe['hills'][0]['best']['date'], $maybe['hills'][1]['best'] ?? null]);
        // Opening on the third day: that day is compared like any other, and a closed one counts as Poor.
        $found = $this->find('closed closed powder', $hills);
        $this->assertSame([false, ['far']], [$found['closed'], $this->names($found)]);
        // Shut on weekdays only: not closed for the season.
        $kept = array_map(fn ($d) => ['kinds' => ['day']] + $d, $this->kept('closed closed closed'));
        $found = Nearby::find('here', 45.0, -72.0, $kept, $hills);
        $this->assertSame([false, ['far', 'next']], [$found['closed'], $this->names($found)]);
    }

    public function testOneRatedDayAndNone()
    {
        $found = $this->find('poor', ['a' => $this->hill('A', 10, 'good powder powder')]);
        $this->assertSame([['a'], 1], [$this->names($found), count($found['hills'][0]['days'])]);
        $this->assertNull(Nearby::find('here', 45.0, -72.0, [], ['a' => $this->hill('A', 10, 'good')]));
        // A whole week is stored: only the three days on the page count.
        $week = $this->kept('poor poor poor poor', [...self::DATES, '2027-01-11']);
        $found = Nearby::find('here', 45.0, -72.0, $week, ['a' => $this->hill('A', 10, 'poor poor poor good', -72.0, [...self::DATES, '2027-01-11'])]);
        $this->assertSame([1, []], [$found['open'], $this->names($found)]);
    }

    public function testADenseValleyAndAnIsland()
    {
        // Three hundred hills in a few valleys: three of them, the best, quickly.
        $valley = [];
        for ($i = 0; $i < 300; $i++) {
            $valley["hill-{$i}"] = $this->hill("Hill {$i}", $i / 5, $i === 250 ? 'powder powder powder' : 'good good good', -72.0 + ($i % 7) / 10);
        }
        $start = microtime(true);
        $found = $this->find('fair fair fair', $valley);
        $this->assertLessThan(1.0, microtime(true) - $start); // (a few milliseconds; a busy computer needs room)
        $this->assertSame([300, 3, 'hill-250'], [$found['open'], count($found['hills']), $found['hills'][0]['slug']]);
        // Right next door is never "0 miles away".
        $this->assertSame(1, $this->find('fair fair fair', ['door' => $this->hill('Door', 0.1, 'good good good')])['hills'][0]['distanceMi']);
        // Nobody near, or nobody rated.
        $this->assertSame([[], 0, 200], array_values(array_intersect_key($this->find('poor poor poor', ['ocean' => $this->hill('Ocean', 900, 'powder powder powder')]), ['hills' => 1, 'open' => 1, 'radius' => 1])));
        $this->assertSame(0, $this->find('poor poor poor', [])['open']);
    }

    public function testDaysAreMatchedByTheirDates()
    {
        // Its today is over (or it's an hour behind): no rating for the first day, and one for a day we don't ask about.
        $over = $this->hill('Over', 10, '- good poor powder', -72.0, [...self::DATES, '2027-01-11']);
        $found = $this->find('fair fair fair', ['over' => $over, 'early' => $this->hill('Early', 20, 'powder powder powder', -72.0, ['2027-01-05', '2027-01-06', '2027-01-07'])]);
        $this->assertSame(['over'], $this->names($found));
        $this->assertSame([null, 'good', 'poor'], array_map(fn ($d) => $d['rating'] ?? null, $found['hills'][0]['days']));
        $this->assertSame(1, $found['open'], 'a hill with nothing on these days has nothing to say');
    }
}
