<?php

use Carbon\Carbon;
use PHPUnit\Framework\TestCase;
use AlbrightLabs\CanTheyMakeSnow\Classes\Hemisphere;
use AlbrightLabs\CanTheyMakeSnow\Classes\Holidays;
use AlbrightLabs\CanTheyMakeSnow\Classes\OpenMeteoBudget;
use AlbrightLabs\CanTheyMakeSnow\Classes\PassPages;
use AlbrightLabs\CanTheyMakeSnow\Classes\SeasonStatus;

if (!class_exists('Model')) {
    class_alias(\October\Rain\Database\Model::class, 'Model');
}
require_once __DIR__ . '/../../classes/WeatherService.php';
require_once __DIR__ . '/../../models/Resort.php';
require_once __DIR__ . '/../../classes/Hemisphere.php';
require_once __DIR__ . '/../../classes/Holidays.php';
require_once __DIR__ . '/../../classes/OpenMeteoBudget.php';
require_once __DIR__ . '/../../classes/SeasonStatus.php';

/**
 * Australia and New Zealand: a June to October winter (Hemisphere), their holidays, the
 * off-season when a resort hasn't published dates, and the Open-Meteo budget they share.
 */
class SouthernHemisphereTest extends TestCase
{
    public function testSeasonsByHemisphere()
    {
        $dec = Carbon::parse('2026-12-26');
        $this->assertSame(['2026-10-01', '2027-04-01'], [Hemisphere::seasonStart($dec)->toDateString(), Hemisphere::seasonStart($dec, true)->toDateString()]);
        $this->assertSame(['2026-27', '2027'], [Hemisphere::seasonLabel($dec), Hemisphere::seasonLabel($dec, true)]);
        $aug = Carbon::parse('2027-08-10');
        $this->assertSame(['2027-10-01', '2027-04-01'], [Hemisphere::seasonStart($aug)->toDateString(), Hemisphere::seasonStart($aug, true)->toDateString()]);
        $this->assertSame(['2027-28', '2027'], [Hemisphere::seasonLabel($aug), Hemisphere::seasonLabel($aug, true)]);
        $this->assertTrue(Hemisphere::southern('NW'));
        $this->assertFalse(Hemisphere::southern('HK'));
        $this->assertTrue(Hemisphere::allSouthern(['NW', 'OT']));
        $this->assertFalse(Hemisphere::allSouthern(['NW', 'VT']));
        $this->assertFalse(Hemisphere::allSouthern(null));
        $this->assertTrue(Hemisphere::isSpring(Carbon::parse('2027-09-20'), true));
        $this->assertFalse(Hemisphere::isSpring(Carbon::parse('2027-09-20'), false));
    }

    public function testHolidays()
    {
        // King's Birthday: the second Monday of June in Australia, the first in New Zealand.
        $this->assertSame('King’s Birthday weekend', Holidays::on('2027-06-12', 'NW'));
        $this->assertSame('King’s Birthday weekend', Holidays::on('2027-06-14', 'VC'));
        $this->assertNull(Holidays::on('2027-06-07', 'NW'));
        $this->assertSame('King’s Birthday weekend', Holidays::on('2027-06-07', 'OT'));
        $this->assertSame('Matariki weekend', Holidays::on('2027-06-26', 'CB'));
        $this->assertNull(Holidays::on('2027-06-26', 'NW'));
        // School holidays by state, and New Zealand's for every region.
        $this->assertSame('school holidays', Holidays::on('2027-07-06', 'NW'));
        $this->assertSame('school holidays', Holidays::on('2027-06-28', 'VC'));
        $this->assertNull(Holidays::on('2027-06-28', 'NW'));
        $this->assertSame('school holidays', Holidays::on('2027-10-05', 'TM'));
        // Northern holidays never apply south.
        $this->assertNull(Holidays::on('2026-12-26', 'NW'));
    }

    public function testTheOffSeasonWithoutDates()
    {
        $south = ['planned' => null, 'feed' => null, 'south' => true];
        $closed = SeasonStatus::on($south, Carbon::parse('2026-12-26'));
        $this->assertSame(['closed', 'typical', null, 'Closed for the season: usually opens in June or July'], [$closed['state'], $closed['basis'], $closed['source'], $closed['text']]);
        $this->assertSame('closed', SeasonStatus::on($south, Carbon::parse('2027-05-31'))['state']);
        $this->assertNull(SeasonStatus::on($south, Carbon::parse('2027-07-15')), 'In season with no dates: we can\'t tell');
        // Published dates win.
        $planned = $south + ['planned' => ['opens' => '2027-06-05', 'closes' => '2027-10-04', 'source' => 'https://example.com']];
        $planned['planned'] = ['opens' => '2027-06-05', 'closes' => '2027-10-04', 'source' => 'https://example.com'];
        $this->assertSame('Not open yet: opens Jun 5 (planned)', SeasonStatus::on($planned, Carbon::parse('2026-12-26'))['text']);
        $this->assertSame('open', SeasonStatus::on($planned, Carbon::parse('2027-07-15'))['state']);
        // The north never gets the fallback (summer skiing exists).
        $this->assertNull(SeasonStatus::on(['planned' => null, 'feed' => null], Carbon::parse('2027-07-15')));
    }

    public function testTheOpenMeteoBudget()
    {
        $age = fn (bool $priority, bool $closed, int $id, float $spent, bool $paid = false) => OpenMeteoBudget::maxAge($priority, $closed, $id, $spent, $paid);
        $hours = fn (bool $priority, bool $closed, float $spent, bool $paid = false) => OpenMeteoBudget::outlookHours($priority, $closed, $spent, $paid);
        // The free plan: every 3 hours, 4 for the rest (staggered), slower near the day's limit.
        $this->assertSame([10800, 14400, 14400 + 3 * 900, 43200, 43200, null], [
            $age(true, false, 3, 9900.0), $age(false, false, 4, 100.0), $age(false, false, 7, 100.0), $age(false, true, 8, 100.0), $age(false, false, 8, 8500.0), $age(false, false, 8, 9400.0)]);
        $this->assertSame([12, 12, 24, null], [$hours(true, false, 0.0), $hours(false, false, 0.0), $hours(false, true, 0.0), $hours(false, false, 9500.0)]);
        // The paid plan: due at every third hourly run, and a day the free plan couldn't have is an ordinary one.
        foreach ([$age(true, false, 3, 14000.0, true), $age(false, false, 7, 14000.0, true)] as $seconds) {
            $this->assertGreaterThan(7200 + 900, $seconds);
            $this->assertLessThan(10800, $seconds);
        }
        $this->assertSame([43200, 43200, null], [$age(false, true, 8, 100.0, true), $age(false, false, 8, 28000.0, true), $age(false, false, 8, 31000.0, true)]);
        $this->assertSame([12, 12, 24, null], [$hours(true, false, 0.0, true), $hours(false, false, 14000.0, true), $hours(false, true, 0.0, true), $hours(false, false, 31000.0, true)]);
        // An ordinary winter day, with 1,250 resorts outside the US (2 calls a forecast) and 1,600 outlooks, stays clear of the slowdown.
        $paid = OpenMeteoBudget::PLANS['paid'];
        $this->assertLessThan($paid['stretch'], 1250 * 2 * 24 / 3 + 1600 * 24 / $paid['outlook']);
        // Its daily limit keeps the longest month inside the plan.
        $this->assertLessThanOrEqual(OpenMeteoBudget::MONTHLY_PAID, OpenMeteoBudget::PLANS['paid']['day'] * 31);
    }

    public function testThePassCardCountsResortsClosedForTheSeason()
    {
        $days = fn (string $rating, int $n = 7) => array_map(fn ($i) => ['date' => date('Y-m-d', strtotime("2026-12-26 +{$i} days")), 'rating' => $rating], range(0, $n - 1));
        [$closedDays, $openDays] = [$days('closed'), $days('good')];
        $row = fn ($slug, $cc, $days) => ['slug' => $slug, 'name' => ucfirst($slug), 'country' => $cc, 'days' => $days, 'goodDays' => 0,
            'windows' => [168 => ['snow' => 0.0, 'snowLabel' => null, 'sm' => 0, 'rough' => false]]];
        $best = ['rows' => [$row('gully', 'au', $closedDays), $row('basin', 'nz', $closedDays), $row('peak', 'us', $openDays)],
            'points' => ['gully' => [-36.5, 148.3], 'basin' => [-44.9, 168.7], 'peak' => [44.5, -72.8]]];
        $near = PassPages::within($best, -36.4, 148.6, 300, 20, 168);
        $this->assertSame([[], 1, true, 1], [$near['rows'], $near['closedCount'], $near['closedSouth'], $near['withinCount']]);
        $far = PassPages::within($best, 44.4, -72.7, 100, 20, 168);
        $this->assertSame([1, 0, false], [count($far['rows']), $far['closedCount'], $far['closedSouth']]);
        // Resorts whose forecast isn't in: their countries, and only within the distance.
        $waiting = $best + ['notIn' => ['gully' => 'au', 'peak' => 'us']];
        $this->assertSame([['au', 'us'], ['au'], []], [PassPages::within($waiting)['notIn'], PassPages::within($waiting, -36.4, 148.6, 300)['notIn'], PassPages::within($best)['notIn']]);
        // On the backup forecast only the days before its opening are kept: it isn't closed all week.
        $best['rows'][0]['days'] = $days('closed', 3);
        $near = PassPages::within($best, -36.4, 148.6, 300, 20, 168);
        $this->assertSame([1, 0], [count($near['rows']), $near['closedCount']]);
    }

    public function testPassCoverageWording()
    {
        $this->assertSame('12 US, 3 Canadian and 8 Japanese', PassPages::coverage(['US' => 12, 'CA' => 3, 'JP' => 8]));
        $this->assertSame('43 Swiss and 7 French', PassPages::coverage(['FR' => 7, 'CH' => 43]));
        $this->assertSame('40 US and 3 Australian', PassPages::coverage(['AU' => 3, 'US' => 40]));
        $this->assertSame('5 New Zealand', PassPages::coverage(['NZ' => 5]));
    }
}
