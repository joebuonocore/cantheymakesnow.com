<?php

use Carbon\Carbon;
use PHPUnit\Framework\TestCase;
use AlbrightLabs\CanTheyMakeSnow\Classes\DayVerdict;
use AlbrightLabs\CanTheyMakeSnow\Classes\Holidays;
use AlbrightLabs\CanTheyMakeSnow\Classes\NightSkiing;
use AlbrightLabs\CanTheyMakeSnow\Classes\LiftHours;
use AlbrightLabs\CanTheyMakeSnow\Classes\SeasonStatus;

require_once __DIR__ . '/../../classes/Units.php';
require_once __DIR__ . '/../../classes/Holidays.php';
require_once __DIR__ . '/../../classes/NightSkiing.php';
require_once __DIR__ . '/../../classes/LiftHours.php';
require_once __DIR__ . '/../../classes/Hemisphere.php';
require_once __DIR__ . '/../../classes/OpenMeteoBudget.php';
require_once __DIR__ . '/../../classes/SeasonStatus.php';
require_once __DIR__ . '/../../classes/DayVerdict.php';

/**
 * The rules added for a better "Should I go?": snow up top, light or heavy snow, when it
 * falls, wind chill, terrain open, holidays, fog, sun after a storm, time of day, learned
 * wind limits, night skiing and the hour-by-hour strip.
 */
class DayVerdictRulesTest extends TestCase
{
    const TZ = 'America/New_York';

    /**
     * DayVerdict::build inputs from one function of local time. Besides tempC, making, snowIn,
     * gust, pct and type, an hour may give wind, sky, vis, qpf, snowLevel, summitTempC and
     * summitType; $ctx adds baseFt, summitFt, state, night, windLimit and trails.
     */
    private function input(Carbon $now, callable $hour, array $ctx = []): array
    {
        $in = ['timeZone' => self::TZ, 'now' => $now, 'base' => [], 'summit' => [], 'extras' => [], 'summitExtras' => [], 'snowIn' => [], 'past' => [], 'more' => [], 'status' => null] + $ctx;
        $nowHour = $now->copy()->utc()->startOfHour()->timestamp;
        for ($t = $nowHour - 80 * 3600; $t < $nowHour + 8 * 86400; $t += 3600) {
            $h = $hour(Carbon::createFromTimestampUTC($t)->setTimezone(self::TZ)) + ['tempC' => -1.0, 'making' => false, 'snowIn' => 0.0, 'gust' => 10, 'pct' => 0, 'type' => null, 'wind' => 5];
            if ($t < $nowHour) {
                $in['past'][$t] = ['tempC' => $h['tempC'], 'snowIn' => $h['snowIn'], 'making' => $h['making']];
                continue;
            }
            $time = Carbon::createFromTimestampUTC($t);
            $in['base'][] = ['time' => $time, 'tempC' => $h['tempC'], 'wetBulbC' => 0.0, 'snow' => $h['making']];
            $in['extras'][$t] = ['windMph' => $h['wind'], 'gustMph' => $h['gust'], 'precipPct' => $h['pct'], 'precipType' => $h['type']];
            $in['more'][$t] = ['skyPct' => $h['sky'] ?? null, 'visibilityM' => $h['vis'] ?? null, 'qpfMm' => $h['qpf'] ?? null, 'snowLevelM' => $h['snowLevel'] ?? null];
            if (isset($h['summitTempC'])) {
                $in['summit'][] = ['time' => $time, 'tempC' => $h['summitTempC'], 'wetBulbC' => 0.0, 'snow' => false];
            }
            if (isset($h['summitType'])) {
                $in['summitExtras'][$t] = ['windMph' => $h['wind'], 'gustMph' => $h['gust'], 'precipPct' => $h['pct'], 'precipType' => $h['summitType']];
            }
            $in['snowIn'][$t] = $h['snowIn'];
        }
        return $in;
    }

    /** Saturday Dec 19, 2026, 8 AM. */
    private function morning(string $date = '2026-12-19'): Carbon
    {
        return Carbon::parse("{$date} 08:00", self::TZ)->utc();
    }

    private function texts(array $day): array
    {
        return array_column($day['reasons'], 'f');
    }

    private function rainToday(array $extra = []): callable
    {
        return fn (Carbon $l) => $l->format('Y-m-d') === '2026-12-19' && $l->hour >= 10 && $l->hour < 14
            ? ['pct' => 70, 'type' => 'rain', 'tempC' => 3.0] + $extra
            : [];
    }

    public function testRainAtTheBaseWithSnowUpTop()
    {
        $tall = ['baseFt' => 2000, 'summitFt' => 4000];
        // NOAA's snow level well below the summit (1,219 m).
        $v = DayVerdict::build($this->input($this->morning(), $this->rainToday(['snowLevel' => 900]), $tall));
        $this->assertSame(['fair', 'Rain at the base, snow up top'], [$v['days'][0]['rating'], $v['days'][0]['reasons'][0]['f']]);
        // Snow level above the summit: rain all the way up.
        $v = DayVerdict::build($this->input($this->morning(), $this->rainToday(['snowLevel' => 1500]), $tall));
        $this->assertSame(['poor', 'Rain likely, even up top'], [$v['days'][0]['rating'], $v['days'][0]['reasons'][0]['f']]);
        // The summit's own forecast says snow.
        $v = DayVerdict::build($this->input($this->morning(), $this->rainToday(['summitType' => 'snow'])));
        $this->assertSame('Rain at the base, snow up top', $v['days'][0]['reasons'][0]['f']);
        // No summit forecast: 3 °C at the base, 914 m of vertical, about −3 °C on top.
        $v = DayVerdict::build($this->input($this->morning(), $this->rainToday(), ['baseFt' => 1000, 'summitFt' => 4000]));
        $this->assertSame('Rain at the base, snow up top', $v['days'][0]['reasons'][0]['f']);
        // A small hill (300 ft): rain at the top too.
        $v = DayVerdict::build($this->input($this->morning(), $this->rainToday(), ['baseFt' => 1000, 'summitFt' => 1300]));
        $this->assertSame(['poor', 'Rain likely, even up top'], [$v['days'][0]['rating'], $v['days'][0]['reasons'][0]['f']]);
    }

    public function testAfternoonRainSaysSkiTheMorning()
    {
        $v = DayVerdict::build($this->input($this->morning(), fn (Carbon $l) => $l->format('Y-m-d') === '2026-12-19' && $l->hour >= 14 && $l->hour < 17 ? ['pct' => 80, 'type' => 'rain', 'tempC' => 4.0] : []));
        $this->assertSame(['fair', 'Rain from 2 PM: ski the morning'], [$v['days'][0]['rating'], $v['days'][0]['reasons'][0]['f']]);
    }

    public function testHeavyWetSnowIsNotAPowderDayAndLightSnowSaysSo()
    {
        // 8″ from 10 PM to 6 AM before Sunday; 25.4 mm of snow per hour on 4.2 mm of water (6:1) or 1.7 mm (15:1).
        $snow = fn (float $qpf) => fn (Carbon $l) => ($l->format('Y-m-d') === '2026-12-20' && $l->hour < 6) || ($l->format('Y-m-d') === '2026-12-19' && $l->hour >= 22)
            ? ['snowIn' => 1.0, 'qpf' => $qpf] : [];
        $heavy = DayVerdict::build($this->input($this->morning(), $snow(4.2)))['days'][1];
        $this->assertSame(['good', '8″ of heavy, wet snow overnight'], [$heavy['rating'], $heavy['reasons'][0]['f']]);
        $light = DayVerdict::build($this->input($this->morning(), $snow(1.7)))['days'][1];
        $this->assertSame(['powder', '8″ of light, dry snow overnight'], [$light['rating'], $light['reasons'][0]['f']]);
    }

    public function testSnowFallingDuringTheDay()
    {
        $v = DayVerdict::build($this->input($this->morning(), fn (Carbon $l) => $l->format('Y-m-d') === '2026-12-20' && $l->hour >= 9 && $l->hour < 13 ? ['snowIn' => 1.0] : []));
        $this->assertSame('4″ of new snow, falling during the day', $v['days'][1]['reasons'][0]['f']);
    }

    public function testWindChillOnTheLifts()
    {
        // −20 °C with a 25 mph wind: a wind chill of about −34 °C (−29 °F).
        $v = DayVerdict::build($this->input($this->morning(), fn (Carbon $l) => $l->format('Y-m-d') === '2026-12-20' ? ['tempC' => -20.0, 'wind' => 25] : []));
        $this->assertSame(['fair', 'temp'], [$v['days'][1]['rating'], $v['days'][1]['reasons'][0]['kind']]);
        $this->assertSame('Wind chill to −29°F on the lifts', $v['days'][1]['reasons'][0]['f']);
        $this->assertEqualsWithDelta(-34.1, DayVerdict::windChill(-20.0, 25), 0.2);
        $this->assertSame(5.0, DayVerdict::windChill(5.0, 2), 'Under 3 mph the air temperature stands');
    }

    public function testFewTrailsOpenMeansNoPowderDay()
    {
        $snowy = fn (Carbon $l) => ($l->format('Y-m-d') === '2026-12-20' && $l->hour < 6) || ($l->format('Y-m-d') === '2026-12-19' && $l->hour >= 22) ? ['snowIn' => 1.0] : [];
        $v = DayVerdict::build($this->input($this->morning(), $snowy, ['trails' => ['open' => 10, 'total' => 80]]));
        $this->assertSame('good', $v['days'][1]['rating']);
        $this->assertSame(['8″ of new snow overnight', 'Only 10 of 80 trails open'], array_slice($this->texts($v['days'][1]), 0, 2));
        $open = DayVerdict::build($this->input($this->morning(), $snowy, ['trails' => ['open' => 60, 'total' => 80]]));
        $this->assertSame('powder', $open['days'][1]['rating']);
        // Without a powder day to stop, the trails aren't a reason.
        $calm = DayVerdict::build($this->input($this->morning(), fn () => [], ['trails' => ['open' => 10, 'total' => 80]]));
        $this->assertNotContains('terrain', array_column($calm['days'][1]['reasons'], 'kind'));
    }

    public function testHolidayCrowdsAreANoteNotARating()
    {
        $v = DayVerdict::build($this->input($this->morning('2026-12-26'), fn () => [], ['state' => 'VT']));
        $this->assertSame('good', $v['days'][0]['rating']);
        $this->assertSame(['No rain, ice or strong wind likely while the lifts run'], $this->texts($v['days'][0]));
        $this->assertSame(['crowds', 'Holiday crowds likely (Christmas week)'], [$v['days'][0]['crowds']['kind'], $v['days'][0]['crowds']['f']]);
        $this->assertNull(DayVerdict::build($this->input($this->morning(), fn () => [], ['state' => 'VT']))['days'][0]['crowds']);
        $this->assertSame('Christmas week', Holidays::on('2027-01-01', 'QC'));
        $this->assertSame('Thanksgiving weekend', Holidays::on('2026-11-29', 'CO'));
        $this->assertNull(Holidays::on('2026-11-30', 'CO'));
        $this->assertSame('MLK weekend', Holidays::on('2027-01-16', 'UT'));
        $this->assertNull(Holidays::on('2027-01-18', 'QC'), 'MLK is a US holiday');
        $this->assertSame('Presidents’ Day weekend', Holidays::on('2027-02-15', 'CO'));
        $this->assertNull(Holidays::on('2027-02-17', 'CO'));
        $this->assertSame('Presidents’ week', Holidays::on('2027-02-19', 'VT'));
        $this->assertSame('Family Day weekend', Holidays::on('2027-02-13', 'ON'));
        $this->assertSame('Louis Riel Day weekend', Holidays::on('2027-02-15', 'MB'));
        $this->assertNull(Holidays::on('2027-02-15', 'QC'));
        $this->assertSame('March break', Holidays::on('2027-03-17', 'ON'));
        $this->assertNull(Holidays::on('2027-03-17', 'BC'));
    }

    public function testFogAndSunAfterAStorm()
    {
        $fog = DayVerdict::build($this->input($this->morning(), fn (Carbon $l) => $l->format('Y-m-d') === '2026-12-19' && $l->hour >= 9 && $l->hour < 13 ? ['vis' => 400] : []));
        $this->assertSame(['fair', 'Fog likely: poor visibility'], [$fog['days'][0]['rating'], $fog['days'][0]['reasons'][0]['f']]);

        $sun = DayVerdict::build($this->input($this->morning(), fn (Carbon $l) => match (true) {
            $l->format('Y-m-d') === '2026-12-19' && $l->hour >= 23, $l->format('Y-m-d') === '2026-12-20' && $l->hour < 2 => ['snowIn' => 1.0],
            default => ['sky' => 10],
        }));
        $this->assertSame(['3″ of new snow overnight', 'Bluebird: sun after fresh snow'], array_slice($this->texts($sun['days'][1]), 0, 2));
    }

    public function testIceSoftensAndSpringSnow()
    {
        $thaw = fn (string $before, string $day, array $extra = []) => fn (Carbon $l) => match ($l->format('Y-m-d')) {
            $before => ['tempC' => $l->hour >= 10 && $l->hour < 16 ? 4.0 : 0.0] + $extra,
            $day => ['tempC' => $l->hour < 9 ? -6.0 : ($l->hour < 11 ? -1.0 : 2.0)] + $extra,
            default => $extra,
        };
        $v = DayVerdict::build($this->input($this->morning(), $thaw('2026-12-19', '2026-12-20')));
        $this->assertSame(['fair', 'Firm and icy early, softening by 11 AM'], [$v['days'][1]['rating'], $v['days'][1]['reasons'][0]['f']]);

        $spring = DayVerdict::build($this->input($this->morning('2027-03-20'), $thaw('2027-03-20', '2027-03-21', ['sky' => 15])));
        $this->assertSame(['good', 'Spring snow: firm early, soft by 11 AM'], [$spring['days'][1]['rating'], $spring['days'][1]['reasons'][0]['f']]);
        // In the southern hemisphere, March is autumn and September is spring.
        $autumn = DayVerdict::build($this->input($this->morning('2027-03-20'), $thaw('2027-03-20', '2027-03-21', ['sky' => 15]), ['state' => 'NW']));
        $this->assertNotSame('Spring snow: firm early, soft by 11 AM', $autumn['days'][1]['reasons'][0]['f']);
        $southSpring = DayVerdict::build($this->input($this->morning('2027-09-18'), $thaw('2027-09-18', '2027-09-19', ['sky' => 15]), ['state' => 'OT']));
        $this->assertSame('Spring snow: firm early, soft by 11 AM', $southSpring['days'][1]['reasons'][0]['f']);
    }

    public function testALearnedWindLimitAndAfternoonWind()
    {
        $gusty = fn (Carbon $l) => $l->format('Y-m-d') === '2026-12-20' && $l->hour >= 13 ? ['gust' => 32] : [];
        $this->assertSame('good', DayVerdict::build($this->input($this->morning(), $gusty))['days'][1]['rating'], '32 mph is under the usual 35');
        $v = DayVerdict::build($this->input($this->morning(), $gusty, ['windLimit' => 35]));
        $this->assertSame(['fair', 'Gusts to 32 mph from 1 PM: some lifts may hold'], [$v['days'][1]['rating'], $v['days'][1]['reasons'][0]['f']]);
        $this->assertSame(32, $v['days'][1]['gust']);
        $this->assertSame([35, 45, 60], DayVerdict::windLimits(null));
        $this->assertSame([42, 52, 62], DayVerdict::windLimits(52));
    }

    public function testNightSkiingRatesTheEvening()
    {
        $night = ['schedule' => [['days' => ['sat'], 'close' => '21:00']], 'season' => ['from' => '2026-12-18', 'to' => '2027-03-14']];
        $v = DayVerdict::build($this->input($this->morning(), fn () => [], ['night' => $night]));
        $this->assertSame(['close' => '9 PM', 'rating' => 'good', 'ratingLabel' => 'Good'], array_diff_key($v['days'][0]['night'], ['reasons' => 1]));
        $this->assertSame('No rain or strong wind in the evening', $v['days'][0]['night']['reasons'][0]['f']);
        $this->assertNull($v['days'][1]['night'], 'No night skiing on Sundays');

        $wet = DayVerdict::build($this->input($this->morning(), fn (Carbon $l) => $l->format('Y-m-d') === '2026-12-19' && $l->hour >= 17 ? ['pct' => 70, 'type' => 'rain'] : [], ['night' => $night]));
        $this->assertSame(['poor', 'Rain likely in the evening'], [$wet['days'][0]['night']['rating'], $wet['days'][0]['night']['reasons'][0]['f']]);

        $this->assertNull(NightSkiing::closeOn($night, Carbon::parse('2027-03-20')), 'After the night season');
        $this->assertNull(NightSkiing::closeOn($night + ['except' => ['2026-12-26']], Carbon::parse('2026-12-26')), 'A single night it does not run');
        $holiday = $night + ['extra' => [['from' => '2026-12-26', 'to' => '2027-01-01', 'days' => ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'], 'close' => '21:30']]];
        $this->assertSame('9:30 PM', NightSkiing::closeOn($holiday, Carbon::parse('2026-12-29'))['label']);
        // On the page: tonight, the usual nights, and what differs in the next two weeks.
        $all = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];
        $week = ['schedule' => [['days' => ['fri', 'sat'], 'close' => '21:00']], 'extra' => [['from' => '2026-12-26', 'to' => '2027-01-03', 'days' => $all, 'close' => '22:00'], ['from' => '2027-01-05', 'to' => '2027-01-05', 'days' => $all, 'close' => '01:00']], 'except' => ['2026-12-31'], 'source' => 'https://example.com'];
        $say = fn (?array $e, string $day, string $season = 'open', ?array $lifts = null) => array_values(array_intersect_key(NightSkiing::summary($e, Carbon::parse($day), $season, $lifts) ?? [], ['now' => 1, 'text' => 1, 'dates' => 1]));
        $this->assertSame(['Until 10 PM nightly through Dec 30', 'Fri and Sat until 9 PM', 'Jan 1 to Jan 3: until 10 PM; Jan 5: until 1 AM'], $say($week, '2026-12-28'));
        $this->assertSame('None Jan 1; Jan 2 to Jan 3: until 10 PM; Jan 5: until 1 AM', $say($week, '2026-12-28', 'open', ['except' => ['2027-01-01']])[2], 'Nor on a day the lifts are shut');
        $this->assertSame([null, 'Fri and Sat until 9 PM', 'Jan 5: until 1 AM'], $say($week, '2027-01-04'));
        $this->assertSame([null, 'Once it opens: Fri and Sat until 9 PM', null], $say($week, '2026-12-28', 'not-yet'));
        $dates = array_map(fn ($d) => ['from' => $d, 'to' => $d, 'close' => '21:00'], ['2027-01-06', '2027-01-07', '2027-01-13', '2027-01-20', '2027-01-27']);
        $this->assertSame([null, 'Select nights: Jan 6 to Jan 7 until 9 PM; Jan 13 until 9 PM; Jan 20 until 9 PM; and 1 more', null], $say(['schedule' => [], 'extra' => $dates], '2027-01-02'));
        // The season's last night: no end date for "none", and it says so once it's over.
        $short = ['season' => ['from' => '2026-12-18', 'to' => '2027-01-09']] + $week;
        $this->assertSame([null, 'Fri and Sat until 9 PM', 'Jan 5: until 1 AM'], $say($short, '2027-01-04'));
        $this->assertSame(['Over for this season', 'Fri and Sat until 9 PM', null], $say($short, '2027-01-11'));
        // Lifts that run into the evening are night skiing, whatever the night entry has.
        $late = ['weekday' => ['open' => '09:00', 'close' => '21:00'], 'weekend' => ['open' => '09:00', 'close' => '16:00']];
        $this->assertSame(['Until 9 PM tonight', 'Mon to Fri until 9 PM', null], $say(null, '2027-01-11', 'open', $late));
        $this->assertSame('Mon to Fri until 9 PM, Sat until 10 PM', $say(['schedule' => [['days' => ['sat'], 'close' => '22:00']]], '2027-01-11', 'open', $late)[1]);
        $this->assertSame([], $say(null, '2027-01-11', 'open', ['weekday' => ['open' => '09:00', 'close' => '16:00']]));
        $this->assertNull(NightSkiing::closeFor($short, $late, Carbon::parse('2027-01-12')), 'Not after its last night, even if the lifts entry says so');
        $this->assertNull(NightSkiing::closeFor(null, ['weekday' => ['open' => '10:30', 'close' => '19:30']], Carbon::parse('2027-04-06')), 'A long spring day');
        $this->assertSame(['hour' => 23, 'minute' => 59, 'label' => 'midnight'], NightSkiing::closeOn(['schedule' => [['days' => ['sat'], 'close' => '00:00']]], Carbon::parse('2026-12-19')));
        $this->assertNull(NightSkiing::closeOn(['schedule' => [['days' => ['sat'], 'close' => '18:00']]], Carbon::parse('2026-12-19')), 'Twilight to 6 PM is not night skiing');
    }

    public function testTheResortsOwnLiftHours()
    {
        $entry = ['weekday' => ['open' => '08:30', 'close' => '15:30'], 'weekend' => ['open' => '08:00', 'close' => '16:00'], 'season' => ['from' => '2026-11-27', 'to' => '2027-04-11'], 'source' => 'https://example.com'];
        // Saturday Dec 19 runs on weekend hours, Monday Dec 21 on weekday ones; outside the season, nothing.
        $this->assertSame(['open' => [8, 0], 'close' => [16, 0]], LiftHours::on($entry, Carbon::parse('2026-12-19')));
        $this->assertSame(['open' => [8, 30], 'close' => [15, 30]], LiftHours::on($entry, Carbon::parse('2026-12-21')));
        $this->assertNull(LiftHours::on($entry, Carbon::parse('2027-04-20')));
        $this->assertNull(LiftHours::on(['weekday' => ['open' => '16:00', 'close' => '09:00']], Carbon::parse('2026-12-21')));
        $say = fn (array $e, string $day, string $season = 'open') => array_values(array_intersect_key(LiftHours::summary($e, Carbon::parse($day), $season) ?? [], ['now' => 1, 'text' => 1, 'dates' => 1, 'season' => 1]));
        $usual = '8:30 AM to 3:30 PM weekdays, 8 AM to 4 PM weekends';
        $this->assertSame(['8:30 AM to 3:30 PM today', $usual, null, 'Nov 27 to Apr 11'], $say($entry, '2026-12-21'));
        // Dated hours: used on their dates, and named while they're on or within two weeks.
        $h = fn (string $open, string $close) => ['weekday' => compact('open', 'close'), 'weekend' => null];
        $holiday = ['periods' => [['from' => '2026-12-26', 'to' => '2027-01-03'] + $h('08:30', '16:00')], 'source' => 'https://example.com'];
        $this->assertSame(['open' => [8, 30], 'close' => [16, 0]], LiftHours::on($holiday, Carbon::parse('2026-12-27')));
        $this->assertNull(LiftHours::on($holiday, Carbon::parse('2027-01-10')));
        $this->assertSame(['8:30 AM to 4 PM daily through Jan 3', null, null, null], $say($holiday, '2026-12-26'));
        $this->assertSame([null, 'Dec 26 to Jan 3: 8:30 AM to 4 PM', null, null], $say($holiday, '2026-11-20'));
        $this->assertSame([], $say($holiday, '2027-01-10'));
        $both = $entry + ['periods' => [['from' => '2026-12-26', 'to' => '2027-01-03'] + $h('08:00', '16:30')]];
        $this->assertSame(['open' => [8, 0], 'close' => [16, 30]], LiftHours::on($both, Carbon::parse('2026-12-28')));
        $this->assertSame(['8 AM to 4 PM today', $usual, 'Dec 26 to Jan 3: 8 AM to 4:30 PM', 'Nov 27 to Apr 11'], $say($both, '2026-12-20'));
        // Not open yet, or closed for the season: the usual week only.
        $this->assertSame([null, "Once it opens: {$usual}", null, null], $say($both, '2026-12-28', 'not-yet'));
        $this->assertSame([null, "In season: {$usual}", null, 'Nov 27 to Apr 11'], $say($both, '2027-05-01', 'closed'));
        // Spells that touch, and a one-day exception inside a longer one (listed first, as on() reads them).
        $busy = ['source' => 'https://example.com', 'periods' => [['from' => '2027-01-01', 'to' => '2027-01-01'] + $h('12:00', '16:00'), ['from' => '2026-12-27', 'to' => '2027-01-04'] + $h('09:00', '17:00'), ['from' => '2027-01-05', 'to' => '2027-01-06'] + $h('10:00', '15:00')]] + $h('09:00', '16:00');
        $this->assertSame(['9 AM to 5 PM daily through Dec 31', '9 AM to 4 PM', 'Jan 1: 12 PM to 4 PM; Jan 2 to Jan 4: 9 AM to 5 PM; Jan 5 to Jan 6: 10 AM to 3 PM', null], $say($busy, '2026-12-28'));
        $this->assertSame('12 PM to 4 PM today', $say($busy, '2027-01-01')[0]);
        $this->assertSame([null, '9 AM to 4 PM', null, null], $say($busy, '2027-01-07'));

        // "Should I go?" uses them: Monday's strip runs 8 to 3 (8:30 counts from 8, 3:30 through 3), and
        // its night skiing starts when the lifts close.
        $night = ['schedule' => [['days' => ['mon'], 'close' => '21:00']]];
        $v = DayVerdict::build($this->input($this->morning(), fn (Carbon $l) => $l->format('Y-m-d') === '2026-12-21' && $l->hour === 16 ? ['pct' => 80, 'type' => 'rain'] : [], ['liftHours' => $entry, 'night' => $night]));
        $monday = $v['days'][2];
        $this->assertSame([8, 9, 10, 11, 12, 13, 14, 15], array_column($monday['hours'], 'hour'));
        $this->assertSame('good', $monday['rating'], 'Rain at 4 PM is after the lifts close');
        $this->assertSame('9 PM', $monday['night']['close']);
        // Saturday: 8 to 4.
        $this->assertSame(8, $v['days'][0]['hours'][0]['hour']);
        $this->assertSame(15, end($v['days'][0]['hours'])['hour']);
        // A span that runs into the evening ends the day at 5 PM; a day that starts at 1 PM or later is its whole session.
        $long = ['weekday' => ['open' => '10:00', 'close' => '21:00'], 'weekend' => ['open' => '06:00', 'close' => '21:00'], 'source' => 'https://example.com'];
        $this->assertSame([10, 17], DayVerdict::liftWindow(['liftHours' => $long], Carbon::parse('2026-12-21')));
        $this->assertSame([8, 17], DayVerdict::liftWindow(['liftHours' => $long], Carbon::parse('2026-12-19')));
        $this->assertSame([16, 21], DayVerdict::liftWindow(['liftHours' => ['weekday' => ['open' => '16:00', 'close' => '21:00']]], Carbon::parse('2026-12-21')));
        $this->assertSame([13, 20], DayVerdict::liftWindow(['liftHours' => ['weekday' => ['open' => '13:00', 'close' => '20:00']]], Carbon::parse('2026-12-21')));
        $this->assertSame([9, 16], DayVerdict::liftWindow([], Carbon::parse('2026-12-21')));
    }

    public function testAHillOpenPartOfTheWeekIsClosedOnTheOtherDays()
    {
        $entry = ['weekday' => ['open' => '09:00', 'close' => '16:00'], 'weekend' => null, 'days' => ['fri', 'sat', 'sun'], 'also' => [['2027-01-04', '2027-01-06']], 'source' => 'https://example.com'];
        $on = fn (string $date, $e = null) => LiftHours::runsOn($e ?? $entry, Carbon::parse($date), 'NY');
        $this->assertTrue($on('2027-01-08'), 'A Friday');
        $this->assertFalse($on('2027-01-12'), 'A Tuesday');
        $this->assertTrue($on('2027-01-05'), 'A Tuesday it says it opens');
        $this->assertNull($on('2027-01-18'), 'A holiday Monday: it may well open');
        $this->assertNull(LiftHours::runsOn(null, Carbon::parse('2027-01-12')));
        // Dated hours have their own days, or run daily.
        $period = ['from' => '2027-03-01', 'to' => '2027-03-31', 'weekday' => $entry['weekday']];
        $this->assertTrue($on('2027-03-09', ['periods' => [$period]] + $entry));
        $this->assertFalse($on('2027-03-09', ['periods' => [['days' => ['sat', 'sun']] + $period]] + $entry));
        $this->assertSame('Not open on Tuesdays: runs Fri to Sun', LiftHours::closedText($entry, Carbon::parse('2027-01-12')));
        $this->assertSame('9 AM to 4 PM, Fri to Sun', LiftHours::summary($entry, Carbon::parse('2027-01-02'))['text']);
        $this->assertSame('Closed today', LiftHours::summary($entry, Carbon::parse('2027-01-12'))['now']);
        $this->assertSame(['Thu to Mon', 'Sat and Sun', 'Wed, Fri and Sat', 'Mon to Fri', 'daily'], array_map([NightSkiing::class, 'daysText'], [['mon', 'thu', 'fri', 'sat', 'sun'], ['sat', 'sun'], ['wed', 'fri', 'sat'], ['mon', 'tue', 'wed', 'thu', 'fri'], NightSkiing::DAYS]));

        // The verdict: Closed on those days with the reason, never the best day; its feed can say otherwise today.
        $closed = fn (?array $v) => array_map(fn ($d) => $d['rating'] === 'closed', $v['days']);
        $ctx = ['liftHours' => $entry, 'state' => 'NY'];
        // Saturday Dec 19 on: closed Monday to Wednesday, then Christmas week.
        $v = DayVerdict::build($this->input($this->morning(), fn () => [], $ctx));
        $this->assertSame([false, false, true, true, true, false, false], $closed($v));
        $this->assertSame(['Not open on Mondays: runs Fri to Sun'], $this->texts($v['days'][2]));
        $this->assertNull($v['season'], 'Not closed for the season');
        $kept = DayVerdict::stored(DayVerdict::build($this->input($this->morning('2026-12-21'), fn () => [], $ctx)));
        $this->assertSame(['closed', false], [$kept['days'][0]['rating'], DayVerdict::seasonClosed($kept)]);
        // Its lift feed shows it running today after all.
        $feed = fn (array $status) => array_slice($closed(DayVerdict::build(['status' => $status + ['liftsOpen' => 3, 'liftsTotal' => 5, 'at' => '9 AM']] + $this->input($this->morning('2026-12-21'), fn () => [], $ctx))), 0, 2);
        $this->assertSame([false, true], $feed(['today' => true, 'stale' => false]));
        $this->assertSame([true, true], $feed(['today' => false, 'stale' => false]), "Yesterday's report says nothing about today");
        // Open only in the evening that day: not closed, and the evening is rated.
        $v = DayVerdict::build($this->input($this->morning('2026-12-21'), fn () => [], $ctx + ['night' => ['schedule' => [['days' => ['mon'], 'close' => '21:00']]]]));
        $this->assertSame([false, true], array_slice($closed($v), 0, 2));
        $this->assertSame('9 PM', $v['days'][0]['night']['close']);
        $this->assertSame('Evening only: night skiing until 9 PM', $this->texts($v['days'][0])[0]);
        // A date its lifts don't run at all is closed, night skiing or not.
        $v = DayVerdict::build($this->input($this->morning('2026-12-21'), fn () => [], ['liftHours' => $entry + ['except' => ['2026-12-21']], 'state' => 'NY', 'night' => ['schedule' => [['days' => ['mon'], 'close' => '21:00']]]]));
        $this->assertSame(['closed', 'Not open on Dec 21'], [$v['days'][0]['rating'], $this->texts($v['days'][0])[0]]);
    }

    /** In quarters, so they can run side by side (phpunit --filter '#quarter 1$'). */
    public static function quarters(): array
    {
        return ['quarter 1' => [0], 'quarter 2' => [1], 'quarter 3' => [2], 'quarter 4' => [3]];
    }

    /** @dataProvider quarters */
    public function testThePagesHoursAreTheOnesTheRatingsUse(int $quarter)
    {
        // Every resort, every third day of the winter: what the sidebar says about today is what on(), runsOn()
        // and closeOn() say, whatever its dated hours.
        LiftHours::use(null);
        NightSkiing::use(null);
        $resorts = array_filter(LiftHours::all()['resorts'], fn ($slug) => crc32($slug) % 4 === $quarter, ARRAY_FILTER_USE_KEY);
        $this->assertGreaterThan(100, count($resorts));
        foreach ($resorts as $slug => $e) {
            foreach (range(0, 99, 3) as $i) {
                $day = Carbon::parse('2026-12-28')->addDays($i);
                $where = "{$slug} on {$day->toDateString()}";
                $s = LiftHours::summary($e, $day);
                $runs = LiftHours::runsOn($e, $day);
                $on = LiftHours::on($e, $day);
                if (!$s) {
                    $this->assertTrue($on === null && $runs !== false, "{$where}: nothing to say");
                    continue;
                }
                if ($runs === false) {
                    $this->assertStringStartsWith(empty($e['members']) ? 'Closed' : 'Members only', (string) $s['now'], $where);
                } elseif (LiftHours::mayOpen($e, $day)) {
                    $this->assertStringStartsWith('May open', (string) $s['now'], $where);
                } elseif ($on && $s['now']) {
                    $this->assertStringStartsWith(LiftHours::label($on['open']) . ' to ' . LiftHours::label($on['close']), $s['now'], $where);
                } elseif ($on && $runs !== null) {
                    $this->assertStringContainsString(LiftHours::label($on['open']) . ' to ' . LiftHours::label($on['close']), $s['text'], $where);
                }
                $night = NightSkiing::forSlug($slug);
                $n = NightSkiing::summary($night, $day, 'open', $e);
                $close = NightSkiing::closeFor($night, $e, $day);
                // No date that's only where we stopped looking.
                $this->assertStringNotContainsString($day->copy()->addDays(199)->format('M j'), implode(' ', [$n['now'] ?? '', $n['dates'] ?? '', $s['now'], $s['dates']]), $where);
                if ($n && !str_starts_with($n['text'], 'Select')) {
                    $close ? $this->assertStringContainsString("ntil {$close['label']}", $n['now'] ?? $n['text'], $where) : $this->assertStringStartsNotWith('Until', (string) $n['now'], $where);
                }
            }
        }
    }

    public function testAResortShutForTwoDaysIsStillInSeason()
    {
        // No first opening on record: we weren't watching its feed before the season.
        $feed = fn (string $today, ?string $last, array $more = []) => ['feed' => ['today' => $today, 'openedOn' => null, 'lastOpen' => $last, 'allSeason' => false]] + $more;
        $on = fn (array $season, string $day) => SeasonStatus::on($season, Carbon::parse($day))['state'];
        $this->assertSame('open', $on($feed('2027-01-13', '2027-01-10'), '2027-01-13'), 'A storm, not the end of the season');
        $this->assertSame('open', $on($feed('2027-01-13', '2027-01-10'), '2027-01-16'));
        // Last winter's opening day says nothing about this one.
        $this->assertSame('not-yet', $on($feed('2027-07-10', null, ['planned' => ['opens' => '2026-11-25', 'closes' => null, 'source' => 'x']]), '2027-07-10'));
        $this->assertSame('not-yet', $on($feed('2026-11-20', null), '2026-11-20'));
        $this->assertSame('not-yet', $on($feed('2027-11-20', '2027-04-11'), '2027-11-20'), "Last winter's lifts don't count");
        // Spring: a week without lifts, or its published closing day.
        $this->assertSame('closed', $on($feed('2027-05-05', '2027-04-18'), '2027-05-05'));
        $closes = ['planned' => ['opens' => '2026-11-25', 'closes' => '2027-04-11', 'source' => 'x']];
        $this->assertSame('closed', $on($feed('2027-05-01', '2027-04-11', $closes), '2027-05-01'));
        $this->assertSame('closed', $on($feed('2027-04-10', '2027-04-10', $closes), '2027-04-13'));
        $this->assertSame('open', $on($feed('2027-04-14', '2027-04-14', $closes), '2027-04-14'), 'Running on past its planned last day');
        // The south, by its own months.
        $south = ['south' => true];
        $this->assertSame('open', $on($feed('2027-07-10', '2027-07-01', $south), '2027-07-10'));
        $this->assertSame('closed', $on($feed('2027-10-15', '2027-10-05', $south), '2027-10-15'));
    }

    public function testAHolidayOnADayItsUsuallyShutSaysCheckFirst()
    {
        $entry = ['weekday' => ['open' => '10:00', 'close' => '16:00'], 'weekend' => null, 'days' => ['sat', 'sun'], 'source' => 'https://example.com'];
        // Christmas week, from Saturday Dec 19 (a normal weekend) and from Monday Dec 28.
        $this->assertFalse(LiftHours::mayOpen($entry, Carbon::parse('2026-12-21'), 'NY'));
        $this->assertTrue(LiftHours::mayOpen($entry, Carbon::parse('2026-12-29'), 'NY'));
        $this->assertFalse(LiftHours::mayOpen(['also' => [['2026-12-26', '2027-01-03']]] + $entry, Carbon::parse('2026-12-29'), 'NY'), 'It says it opens');
        $v = DayVerdict::build($this->input($this->morning('2026-12-28'), fn () => ['making' => true], ['liftHours' => $entry, 'state' => 'NY']));
        $this->assertSame("Usually runs Sat and Sun: check it's open", $this->texts($v['days'][0])[0]);
        // Never the best day, and never worth an email.
        $this->assertContains($v['summary']['date'], ['2027-01-02', '2027-01-03']);
        $kept = DayVerdict::stored($v);
        $this->assertNull(\AlbrightLabs\CanTheyMakeSnow\Classes\GoodDays::goodDay($kept, '2026-12-28'));
        $this->assertSame([true, false], [DayVerdict::unsure($kept['days'][0]), DayVerdict::unsure($kept['days'][5])]);
        $this->assertTrue(\AlbrightLabs\CanTheyMakeSnow\Classes\Embed::verdict($kept, '2026-12-28')['days'][0]['check']);
        $this->assertNotNull(\AlbrightLabs\CanTheyMakeSnow\Classes\GoodDays::goodDay($kept, '2027-01-02'));
        $s = LiftHours::summary($entry, Carbon::parse('2026-12-28'), 'open', 'NY');
        $this->assertSame('May open through Jan 1 for the holidays: check first', $s['now']);
    }

    public function testAPrivateClubSaysWhoCanSki()
    {
        $club = ['weekday' => ['open' => '09:30', 'close' => '16:30'], 'weekend' => null, 'days' => ['mon', 'tue', 'wed', 'thu', 'fri'], 'members' => true, 'access' => 'Private club: open to the public Monday to Friday', 'source' => 'https://example.com'];
        $s = LiftHours::summary($club, Carbon::parse('2027-01-09'));
        $this->assertSame(['Members only today', 'Private club: open to the public Monday to Friday'], [$s['now'], $s['access']]);
        $this->assertSame('Members only on Saturdays', LiftHours::closedText($club, Carbon::parse('2027-01-09')));
        // Holiday weekends too: they're the members' days.
        $this->assertFalse(LiftHours::runsOn($club, Carbon::parse('2027-01-16'), 'NY'));
        $this->assertFalse(LiftHours::mayOpen($club, Carbon::parse('2027-01-16'), 'NY'));
        // Weekend times on a hill that opens other days too, without times for those.
        $part = ['weekday' => null, 'weekend' => ['open' => '09:30', 'close' => '16:30'], 'days' => ['wed', 'thu', 'fri', 'sat', 'sun'], 'source' => 'https://example.com'];
        $this->assertSame('Sat and Sun 9:30 AM to 4:30 PM; Wed to Fri, times not published', LiftHours::summary($part, Carbon::parse('2027-01-11'))['text']);
    }

    public function testNoMorningToSkiAtAHillThatOpensLate()
    {
        $rain = fn (int $from) => fn (Carbon $l) => $l->format('Y-m-d') === '2026-12-19' && $l->hour >= $from && $l->hour < 17 ? ['pct' => 80, 'type' => 'rain', 'tempC' => 3.0] : [];
        $noon = ['liftHours' => ['weekday' => ['open' => '12:00', 'close' => '16:00'], 'weekend' => null]];
        $text = fn (array $ctx, int $from) => $this->texts(DayVerdict::build($this->input($this->morning(), $rain($from), $ctx))['days'][0])[0];
        $this->assertSame('Rain from noon: ski the morning', $text([], 12));
        $this->assertStringNotContainsString('morning', $text($noon, 12));
        // A holiday with no hours of its own: still a hill that never opens before noon.
        $this->assertStringNotContainsString('morning', $text(['liftHours' => ['weekday' => ['open' => '18:00', 'close' => '21:00'], 'weekend' => null, 'season' => ['from' => '2027-01-01', 'to' => '2027-03-01']]], 13));
        $this->assertSame('Rain from 2 PM', $text($noon, 14));
    }

    public function testTheHoursSeasonGivesAMissingClosingDay()
    {
        SeasonStatus::use(['resorts' => ['a-hill' => ['opens' => '2026-12-12', 'closes' => null, 'source' => 'x']]]);
        LiftHours::use(['resorts' => ['a-hill' => ['season' => ['from' => '2026-12-19', 'to' => '2027-03-28'], 'source' => 'y'], 'b-hill' => ['season' => ['from' => '2026-12-19', 'to' => '2027-03-14'], 'source' => 'y']]]);
        try {
            $this->assertSame(['2026-12-12', '2027-03-28'], [SeasonStatus::planned('a-hill')['opens'], SeasonStatus::planned('a-hill')['closes']]);
            $this->assertSame('closed', SeasonStatus::on(['planned' => SeasonStatus::planned('b-hill')], Carbon::parse('2027-03-20'))['state']);
            $this->assertNull(SeasonStatus::recorded('b-hill'));
        } finally {
            SeasonStatus::use(null);
            LiftHours::use(null);
        }
    }

    public function testANewfoundlandHillIsRated()
    {
        // St. John's is UTC-3:30, so its local hours start half past a forecast hour.
        $in = $this->input(Carbon::parse('2026-12-19 08:00', 'America/St_Johns')->utc(), fn () => []);
        $in['timeZone'] = 'America/St_Johns';
        $v = DayVerdict::build($in);
        $this->assertNotNull($v);
        $this->assertGreaterThanOrEqual(6, count($v['days'][0]['hours']));
    }

    public function testHoursThatDifferByDayAndSingleClosedDates()
    {
        $t = fn (string $open, string $close) => compact('open', 'close');
        $entry = ['weekday' => $t('16:00', '20:00'), 'weekend' => $t('09:00', '20:00'), 'days' => ['wed', 'thu', 'fri', 'sat', 'sun'],
            'byDay' => ['fri' => $t('10:00', '20:00'), 'sun' => $t('09:00', '16:00')], 'except' => ['2027-01-01', '2027-01-20'], 'source' => 'https://example.com'];
        $this->assertSame([[16, 0], [10, 0], [20, 0], [16, 0]], [LiftHours::on($entry, Carbon::parse('2027-01-06'))['open'], LiftHours::on($entry, Carbon::parse('2027-01-08'))['open'],
            LiftHours::on($entry, Carbon::parse('2027-01-09'))['close'], LiftHours::on($entry, Carbon::parse('2027-01-10'))['close']]);
        $s = LiftHours::summary($entry, Carbon::parse('2026-12-27'));
        $this->assertSame(['9 AM to 4 PM today', 'Wed and Thu 4 PM to 8 PM, Fri 10 AM to 8 PM, Sat 9 AM to 8 PM, Sun 9 AM to 4 PM', 'Dec 28 to Dec 29: may open for the holidays, check first; closed Jan 1'], [$s['now'], $s['text'], $s['dates']]);
        // Days beyond the usual ones; not one it opens on anyway.
        $also = fn (array $ranges, string $today) => LiftHours::summary(['also' => $ranges, 'except' => [], 'byDay' => null, 'weekday' => $t('09:00', '16:00'), 'weekend' => null] + $entry, Carbon::parse($today));
        $this->assertSame('9 AM to 4 PM daily through Jan 3', $also([['2026-12-26', '2027-01-03']], '2026-12-28')['now']);
        $this->assertSame('Jan 13 to Jan 18: 9 AM to 4 PM', $also([['2027-01-18', '2027-01-18']], '2027-01-10')['dates']);
        $this->assertSame('Jan 18: may open for the holidays, check first', $also([['2027-01-08', '2027-01-08']], '2027-01-05')['dates'], 'Friday Jan 8 is one of its days');
        // Closed on a date it names, holiday or not; a resort open daily can have them too.
        $this->assertFalse(LiftHours::runsOn($entry, Carbon::parse('2027-01-01'), 'NY'));
        $this->assertSame('Not open on Jan 1', LiftHours::closedText($entry, Carbon::parse('2027-01-01')));
        // Only the days published: no invented times, and the other days still count as closed.
        $only = ['weekday' => null, 'weekend' => null, 'days' => ['sat', 'sun'], 'source' => 'https://example.com'];
        $this->assertSame(['Open today', 'Sat and Sun; times not published'], array_values(array_slice(LiftHours::summary($only, Carbon::parse('2026-12-27')), 0, 2)));
        $this->assertSame([null, false], [LiftHours::on($only, Carbon::parse('2027-01-09')), LiftHours::runsOn($only, Carbon::parse('2027-01-12'), 'NY')]);
        $daily = ['weekday' => $t('09:00', '16:00'), 'weekend' => null, 'except' => ['2027-01-01']];
        $this->assertSame([false, null], [LiftHours::runsOn($daily, Carbon::parse('2027-01-01')), LiftHours::runsOn($daily, Carbon::parse('2027-01-02'))]);
    }

    public function testDatedHoursOfAPartWeekHillSayWhichDays()
    {
        // Dated hours without days mean open daily: right for a holiday week, not for most of a month.
        foreach (LiftHours::all()['resorts'] as $slug => $entry) {
            foreach (empty($entry['days']) ? [] : ($entry['periods'] ?? []) as $p) {
                $this->assertTrue(!empty($p['days']) || Carbon::parse($p['from'])->diffInDays($p['to']) <= 16, "{$slug}: {$p['from']} to {$p['to']}");
            }
        }
    }

    /** A resort whose own site showed it open, without saying since when. */
    public function testSeenOpenOnItsOwnSite()
    {
        $on = fn (array $planned, string $day, array $more = []) => SeasonStatus::on(['planned' => $planned + ['source' => 'https://example.com/report']] + $more, Carbon::parse($day));
        $seen = $on(['open' => '2026-12-30'], '2027-01-15');
        $this->assertSame(['open', 'seen', '2026-12-30', 'https://example.com/report'], [$seen['state'], $seen['basis'], $seen['seen'], $seen['source']]);
        $this->assertNull($on(['open' => '2026-12-30'], '2027-04-02'), 'By April only a closing day or a feed can tell');
        $this->assertSame('open', $on(['open' => '2026-12-30', 'closes' => '2027-04-11'], '2027-04-02')['state']);
        $this->assertSame('closed', $on(['open' => '2026-12-30', 'closes' => '2027-04-11'], '2027-04-12')['state']);
        $this->assertSame('open', $on(['open' => '2026-12-30', 'opens' => '2027-01-09'], '2027-01-02')['state'], 'Opened before its planned day');
        $this->assertSame('planned', $on(['open' => '2026-12-30', 'opens' => '2027-01-09'], '2027-01-10')['basis']);
        $this->assertNull($on(['open' => '2026-12-30'], '2027-12-01'), "Last winter's says nothing about this one");
        $this->assertSame('open', $on(['open' => '2027-07-01'], '2027-08-01', ['south' => true])['state']);
    }

    /** The same answer as the resort page's band: a title, a second line and the day for its calendar page. */
    public function testTheSeasonBand()
    {
        $band = fn (array $planned, string $today, array $more = []) => SeasonStatus::band(SeasonStatus::on(['planned' => $planned + ['source' => 'https://example.com']] + $more, Carbon::parse($today)), $today);
        $this->assertSame(['title' => 'Not open yet: opens Saturday, Jan 9', 'detail' => 'The resort’s planned opening day, in 12 days', 'date' => ['month' => 'Jan', 'day' => '9']], $band(['opens' => '2027-01-09'], '2026-12-28'));
        $this->assertSame('The resort’s planned opening day, tomorrow', $band(['opens' => '2027-01-09'], '2027-01-08')['detail']);
        $this->assertSame('The resort’s planned opening day', $band(['opens' => '2027-06-12'], '2026-12-28')['detail'], 'Months away: no count');
        $this->assertSame(['title' => 'Not open yet', 'detail' => 'We found no opening day as of Dec 27', 'date' => null], $band(['waiting' => '2026-12-27'], '2026-12-28'));
        $this->assertSame(['title' => "We can't confirm it's open", 'detail' => 'We found no opening day as of Dec 7. Check with the resort first.', 'date' => null], $band(['waiting' => '2026-12-07'], '2026-12-28'));
        $this->assertSame(['title' => 'Closed for the season', 'detail' => null, 'date' => null], $band(['opens' => '2026-12-01', 'closes' => '2027-03-28'], '2027-04-02'));
    }

    /** The sign-up card's preview: the first picks worth going for, and only days that are left. */
    public function testTheWeekendPreview()
    {
        $pick = fn (string $name, ?string $sat, ?string $sun) => ['name' => $name, 'state' => 'VT', 'slug' => strtolower($name), 'sat' => $sat ? ['rating' => $sat] : null, 'sun' => $sun ? ['rating' => $sun] : null];
        $picks = [$pick('A', 'good', 'poor'), $pick('B', 'poor', 'poor'), $pick('C', 'poor', 'fair'), $pick('D', 'fair', null), $pick('E', 'good', 'good')];
        $line = fn (string $at) => \AlbrightLabs\CanTheyMakeSnow\Classes\WeekendPicks::preview($picks, Carbon::parse($at, 'America/New_York'), 'America/New_York');
        $rows = fn (string $at) => array_map(fn ($r) => [$r['name'], $r['sat'], $r['sun']], $line($at)['rows'] ?? []);
        $this->assertSame([['A', 'good', 'poor'], ['C', 'poor', 'fair'], ['D', 'fair', null]], $rows('2027-01-13 12:00'));
        $this->assertFalse($line('2027-01-13 12:00')['satOver']);
        // Saturday afternoon: Sunday is what's left, and the first pick isn't worth it.
        $this->assertNull($line('2027-01-16 13:00'));
        $picks = array_reverse($picks);
        $this->assertSame([['E', null, 'good'], ['C', null, 'fair']], array_map(fn ($r) => [$r['name'], $r['sat'], $r['sun']], \AlbrightLabs\CanTheyMakeSnow\Classes\WeekendPicks::preview($picks, Carbon::parse('2027-01-16 13:00', 'America/New_York'), 'America/New_York')['rows']));
        $this->assertSame([false, true], array_map(fn ($at) => \AlbrightLabs\CanTheyMakeSnow\Classes\WeekendPicks::preview($picks, Carbon::parse($at, 'America/New_York'), 'America/New_York')['satOver'], ['2027-01-16 11:59', '2027-01-16 13:00']));
    }

    public function testSeasonStatusFromTheFeedAndPlannedDates()
    {
        $day = Carbon::parse('2026-12-28');
        $planned = ['opens' => '2027-01-09', 'closes' => '2027-03-28', 'source' => 'https://example.com/season'];
        // Planned dates only.
        $this->assertSame(['not-yet', 'planned', 'Not open yet: opens Jan 9 (planned)'], array_values(array_intersect_key(SeasonStatus::on(['planned' => $planned], $day), array_flip(['state', 'basis', 'text']))));
        $this->assertSame('open', SeasonStatus::on(['planned' => $planned], Carbon::parse('2027-02-01'))['state']);
        $this->assertSame(['closed', 'Closed for the season'], [SeasonStatus::on(['planned' => $planned], Carbon::parse('2027-04-02'))['state'], SeasonStatus::on(['planned' => $planned], Carbon::parse('2027-04-02'))['text']]);
        $this->assertNull(SeasonStatus::on(['planned' => null, 'feed' => null], $day), 'No feed, no dates: we can\'t tell');
        // Postponed with no new date: not open, for a while after the notice.
        $waiting = ['opens' => null, 'closes' => '2027-03-28', 'waiting' => '2026-12-26', 'source' => 'https://example.com/season'];
        $this->assertSame(['not-yet', 'Not open yet: we found no opening day as of Dec 26'], array_values(array_intersect_key(SeasonStatus::on(['planned' => $waiting], $day), array_flip(['state', 'text']))));
        $this->assertSame('open', SeasonStatus::on(['planned' => $waiting], Carbon::parse('2027-01-06'))['state'], 'An old notice says nothing');
        // ...so its days are rated, but it's never called open: "check first", and no alert or best day.
        $this->assertSame('May not be open: we found no opening day as of Dec 26', SeasonStatus::on(['planned' => $waiting], Carbon::parse('2027-01-06'))['check']);
        $old = DayVerdict::build($this->input($this->morning('2027-01-09'), fn () => [], ['season' => ['planned' => $waiting]]));
        $this->assertStringContainsString("We can't confirm it's open", $old['season']['text']);
        $kept = DayVerdict::stored($old);
        $this->assertSame([true, false, null], [DayVerdict::unsure($kept['days'][0]), DayVerdict::seasonClosed($kept), $old['summary']]);
        // Nowhere to send people: not in the emails or the lists of open resorts. A holiday it may open for still is.
        $this->assertSame([true, true, false], [DayVerdict::notOpen($kept), DayVerdict::notOpen(['days' => [['rating' => 'closed', 'kinds' => ['season']]]]), DayVerdict::notOpen(['days' => [['rating' => 'good', 'kinds' => ['check']]]])]);
        $this->assertSame('closed', SeasonStatus::on(['planned' => $waiting], Carbon::parse('2027-04-02'))['state'], 'past its closing day');
        $this->assertArrayNotHasKey('check', SeasonStatus::on(['planned' => ['waiting' => null, 'opens' => '2027-01-02'] + $waiting], Carbon::parse('2027-01-06')));
        // A day with only night skiing keeps the mark; a notice from last winter is gone by the next.
        $evening = DayVerdict::build($this->input($this->morning('2027-01-13'), fn () => [], ['season' => ['planned' => $waiting],
            'liftHours' => ['weekday' => ['open' => '09:00', 'close' => '16:00'], 'weekend' => null, 'days' => ['thu', 'fri', 'sat', 'sun']],
            'night' => ['schedule' => [['days' => ['wed'], 'close' => '21:00']], 'extra' => [], 'season' => null]]));
        $this->assertStringContainsString('Evening only', json_encode($evening['days'][0]['reasons']));
        $this->assertTrue(DayVerdict::unsure(DayVerdict::stored($evening)['days'][0]));
        $this->assertSame('not-yet', SeasonStatus::on(['planned' => $waiting], Carbon::parse('2027-10-20'))['state']);
        $this->assertSame(['open', 'closed'], [SeasonStatus::on(['planned' => ['closes' => null] + $waiting], Carbon::parse('2027-04-20'))['state'], SeasonStatus::on(['planned' => ['closes' => null] + $waiting], Carbon::parse('2027-07-10'))['state']]);
        // On the backup forecast only the days before it opens are kept: nothing rated.
        $soon = ['opens' => '2027-01-11', 'closes' => '2027-03-28', 'source' => 'https://example.com/season'];
        $days = DayVerdict::closedDaysOnly(DayVerdict::build($this->input($this->morning('2027-01-09'), fn () => [], ['season' => ['planned' => $soon]])));
        $this->assertSame([['closed', 'closed'], null], [array_column($days['days'], 'rating'), $days['summary']]);
        $this->assertNull(DayVerdict::closedDaysOnly(DayVerdict::build($this->input($this->morning('2027-01-12'), fn () => [], ['season' => ['planned' => $soon]]))));
        // The season line ends on the resort's closing day, not its main lift's.
        $hours = ['weekday' => ['open' => '09:00', 'close' => '16:00'], 'weekend' => null, 'season' => ['from' => '2026-12-12', 'to' => '2027-04-17']];
        $this->assertSame('Dec 12 to Apr 24', preg_replace('/^Season /', '', LiftHours::summary($hours, Carbon::parse('2027-01-09'), 'open', null, '2026-12-12', '2027-04-24')['season']));
        $this->assertSame('not-yet', SeasonStatus::on(['planned' => $waiting, 'now' => '2027-01-04'], Carbon::parse('2027-01-09'))['state'], 'A day ahead, while the notice still counts');
        $v = DayVerdict::build($this->input($this->morning('2027-01-02'), fn () => [], ['season' => ['planned' => $waiting]]));
        $this->assertSame(['closed'], array_values(array_unique(array_column($v['days'], 'rating'))), 'No best day at a hill that may not open');
        $this->assertSame('open', SeasonStatus::on(['planned' => $waiting, 'feed' => ['today' => '2026-12-28', 'openedOn' => '2026-12-28', 'lastOpen' => '2026-12-28', 'allSeason' => false]], $day)['state'], 'Its lifts are turning');
        // The feed: running now beats a planned opening day still to come.
        $running = ['today' => '2026-12-28', 'openedOn' => '2026-12-12', 'lastOpen' => '2026-12-28', 'allSeason' => false];
        $this->assertSame(['open', 'feed'], array_values(array_intersect_key(SeasonStatus::on(['planned' => $planned, 'feed' => $running], $day), array_flip(['state', 'basis']))));
        // Opened, closed a few days midweek: still in season. Every lift closed for the season: closed.
        $this->assertSame('open', SeasonStatus::on(['feed' => ['today' => '2026-12-28', 'openedOn' => '2026-12-12', 'lastOpen' => '2026-12-24', 'allSeason' => false]], $day)['state']);
        $this->assertSame('closed', SeasonStatus::on(['feed' => ['today' => '2027-04-05', 'openedOn' => '2026-12-12', 'lastOpen' => '2027-03-27', 'allSeason' => false]], Carbon::parse('2027-04-05'))['state']);
        $this->assertSame('closed', SeasonStatus::on(['feed' => ['today' => '2027-03-02', 'openedOn' => '2026-12-12', 'lastOpen' => '2027-02-27', 'allSeason' => true]], Carbon::parse('2027-03-02'))['state']);
        // Not opened yet this season: not yet, until the planned opening day.
        $waiting = ['today' => '2026-12-28', 'openedOn' => null, 'lastOpen' => null, 'allSeason' => true];
        $this->assertSame(['not-yet', 'Not open yet for the season'], [SeasonStatus::on(['feed' => $waiting], $day)['state'], SeasonStatus::on(['feed' => $waiting], $day)['text']]);
        $this->assertSame('open', SeasonStatus::on(['feed' => $waiting, 'planned' => $planned], Carbon::parse('2027-01-10'))['state']);
    }

    public function testClosedDaysAreRatedClosed()
    {
        $season = ['planned' => ['opens' => '2026-12-21', 'closes' => null, 'source' => 'https://example.com/season']];
        $v = DayVerdict::build($this->input($this->morning(), fn () => [], ['season' => $season]));
        // Saturday and Sunday before the opening day: Closed, said once on top; Monday on: rated as usual.
        $this->assertSame(['closed', 'closed', 'good'], array_column(array_slice($v['days'], 0, 3), 'rating'));
        $this->assertSame([-1, 'Not open yet: opens Dec 21 (planned)'], [$v['days'][0]['score'], $v['days'][0]['reasons'][0]['f']]);
        $this->assertSame([], $v['days'][0]['hours']);
        $this->assertSame(['not-yet', 'https://example.com/season'], [$v['season']['state'], $v['season']['source']]);
        // The best day skips closed ones.
        $this->assertSame('2026-12-21', $v['summary']['date']);
        // Open: no season line.
        $this->assertNull(DayVerdict::build($this->input($this->morning(), fn () => []))['season']);
    }

    public function testTheSeasonsFileIsWellFormed()
    {
        SeasonStatus::use(null);
        foreach (SeasonStatus::all()['resorts'] as $slug => $e) {
            $this->assertMatchesRegularExpression('/^[a-z0-9-]+$/', $slug);
            $this->assertStringStartsWith('http', $e['source'], $slug);
            $this->assertTrue(!empty($e['opens']) || !empty($e['closes']) || !empty($e['waiting']) || !empty($e['open']) || !empty($e['off']), $slug);
            // (Seen open on a day that's past, never while it's waiting to open.)
            $this->assertFalse(!empty($e['open']) && ($e['open'] > $e['checked'] || !empty($e['waiting'])), $slug);
            $this->assertStringNotContainsString('threeriversparks', $e['source'], 'Its robots.txt bars Claude');
            // (Both only when it opened, then closed again with no new day.)
            $this->assertFalse(!empty($e['waiting']) && !empty($e['opens']) && $e['opens'] > $e['waiting'], "{$slug} has a day, or is waiting for one");
            $this->assertSame([], array_values(array_filter($e['tentative'] ?? [], fn ($k) => !in_array($k, ['opens', 'closes'], true) || empty($e[$k]))), "{$slug}: tentative names a day it has");
            $this->assertFalse(!empty($e['closes']) && max($e['opens'] ?? '', $e['open'] ?? '') > $e['closes'], "{$slug} closes after it opens");
        }
    }

    public function testTheLiftHoursFileIsWellFormed()
    {
        LiftHours::use(null);
        $this->assertGreaterThan(100, count(LiftHours::all()['resorts']));
        foreach (LiftHours::all()['resorts'] as $slug => $e) {
            $this->assertMatchesRegularExpression('/^[a-z0-9-]+$/', $slug);
            $this->assertStringStartsWith('http', $e['source'], $slug);
            $this->assertNotNull(LiftHours::summary($e, Carbon::parse('2026-12-26')), $slug);
            foreach (array_merge([$e], $e['periods'] ?? []) as $part) {
                $this->assertEmpty(array_diff(array_merge($part['days'] ?? [], array_keys($part['byDay'] ?? [])), NightSkiing::DAYS), $slug);
                foreach (array_filter(array_merge([$part['weekday'] ?? null, $part['weekend'] ?? null], array_values($part['byDay'] ?? []))) as $t) {
                    $this->assertMatchesRegularExpression('/^\d{1,2}:\d{2}-\d{1,2}:\d{2}$/', $t['open'] . '-' . $t['close'], $slug);
                }
            }
            foreach ($e['except'] ?? [] as $date) {
                $this->assertMatchesRegularExpression('/^202\d-\d{2}-\d{2}$/', $date, $slug);
            }
        }
    }

    public function testTheNightSkiingFileIsWellFormed()
    {
        NightSkiing::use(null);
        $all = NightSkiing::all();
        $this->assertGreaterThan(100, count($all['resorts']));
        foreach ($all['resorts'] as $slug => $e) {
            $this->assertMatchesRegularExpression('/^[a-z0-9-]+$/', $slug);
            $this->assertStringStartsWith('http', $e['source'], $slug);
            $this->assertTrue((bool) ($e['schedule'] || $e['extra']), $slug);
            foreach (array_merge($e['schedule'], $e['extra']) as $nights) {
                $this->assertMatchesRegularExpression('/^\d{1,2}:\d{2}$/', $nights['close'], $slug);
                $this->assertEmpty(array_diff($nights['days'] ?? [], NightSkiing::DAYS), $slug);
            }
        }
    }

    public function testTheHourByHourStrip()
    {
        $v = DayVerdict::build($this->input($this->morning(), fn (Carbon $l) => $l->format('Y-m-d') === '2026-12-20' ? match (true) {
            $l->hour === 9 => ['snowIn' => 0.5],
            $l->hour === 10 => ['sky' => 10],
            $l->hour === 11 => ['sky' => 50],
            $l->hour === 12 => ['gust' => 40],
            $l->hour === 13 => ['vis' => 300],
            $l->hour === 14 => ['pct' => 60, 'type' => 'rain'],
            default => ['sky' => 90],
        } : []));
        $strip = $v['days'][1]['hours'];
        $this->assertSame([9, 10, 11, 12, 13, 14, 15], array_column($strip, 'hour'));
        $this->assertSame(['9', '10', '11', '12', '1', '2', '3'], array_column($strip, 'label'));
        $this->assertSame(['snow', 'sun', 'partly', 'wind', 'fog', 'rain', 'cloud'], array_column($strip, 'look'));
        $this->assertSame(['f' => '30°F', 'c' => '−1°C'], $strip[0]['temp']);
    }

    public function testNothingAboutLiftsBeforeTheyShouldBeTurning()
    {
        $status = fn (int $open) => ['status' => ['stale' => false, 'today' => true, 'at' => '8 AM', 'liftsOpen' => $open, 'liftsTotal' => 20]];
        $at = fn (string $time, int $open) => $this->texts(DayVerdict::build(array_merge($this->input(Carbon::parse("2026-12-19 {$time}", self::TZ)->utc(), fn () => []), $status($open)))['days'][0]);
        foreach (['08:20', '09:20'] as $early) {
            $this->assertEmpty(preg_grep('/lifts open/', $at($early, 0)), 'Not "Good: No lifts open today" before the first chair');
            $this->assertEmpty(preg_grep('/lifts open/', $at($early, 1)));
            $this->assertContains('18 of 20 lifts open', $at($early, 18));
        }
        $this->assertContains('No lifts open today', $at('10:30', 0));
    }

    public function testOneWetHourIsLikelyRainNotAChance()
    {
        $rain = fn (int $pct) => $this->texts(DayVerdict::build($this->input($this->morning(), fn (Carbon $l) => $l->format('Y-m-d H') === '2026-12-19 15' ? ['pct' => $pct, 'type' => 'rain', 'tempC' => 3.0] : []))['days'][0])[0];
        $this->assertSame('Rain likely around 3 PM', $rain(100));
        $this->assertSame('A chance of rain (35%)', $rain(35));
    }

    public function testNoSnowmakingReasonsWhereThereAreNoSnowGuns()
    {
        $cold = fn () => ['tempC' => -9.0, 'making' => true];
        $mild = fn (Carbon $l) => ['tempC' => 4.0, 'making' => $l->hour < 6];
        $say = fn (callable $hours, bool $natural) => implode(' | ', $this->texts(DayVerdict::build($this->input($this->morning(), $hours, ['natural' => $natural]))['days'][0]));
        $this->assertStringContainsString('Cold enough to make snow', $say($cold, false));
        $this->assertStringNotContainsString('make snow', $say($cold, true));
        $this->assertStringNotContainsString('in 3 days', $say($mild, false), 'They could make snow at night');
        $this->assertStringContainsString('No new snow in 3 days', $say($mild, true));
    }

    public function testAKeptDaysRatingOnceTodaysIsGone()
    {
        $kept = fn (string $rating, array $kinds = []) => ['days' => [['date' => '2026-12-29', 'rating' => $rating, 'kinds' => $kinds]]];
        $this->assertSame(['good', null], [DayVerdict::ratingOn($kept('good'), '2026-12-29'), DayVerdict::ratingOn($kept('good'), '2026-12-28')]);
        $this->assertSame('closed', DayVerdict::ratingOn($kept('closed'), '2026-12-28'), 'Closed for the season tomorrow: closed today too');
        $this->assertNull(DayVerdict::ratingOn($kept('closed', ['day']), '2026-12-28'), 'Only shut on Tuesdays');
        $this->assertSame([true, false, false], [DayVerdict::over($kept('good'), '2026-12-28'), DayVerdict::over($kept('good'), '2026-12-29'), DayVerdict::over(null, '2026-12-28')]);
    }

    public function testAllDayRainStaysPoorAfternoonsIncluded()
    {
        $rain = fn (Carbon $l) => $l->format('Y-m-d') === '2026-12-19' && $l->hour >= 6 && $l->hour < 20 ? ['pct' => 80, 'type' => 'rain', 'tempC' => 4.0, 'gust' => 40] : [];
        foreach (['09:00', '11:50', '12:10', '13:20'] as $time) {
            $day = DayVerdict::build($this->input(Carbon::parse("2026-12-19 {$time}", self::TZ)->utc(), $rain))['days'][0];
            $this->assertSame(['poor', 'Rain likely at the base'], [$day['rating'], $this->texts($day)[0]], $time);
            $this->assertStringNotContainsString(' from ', implode(' ', $this->texts($day)), "Wind neither, at {$time}");
        }
    }

    public function testAnEveningHillIsRatedForItsEvening()
    {
        $ctx = ['liftHours' => ['weekday' => ['open' => '18:00', 'close' => '21:00'], 'weekend' => ['open' => '18:00', 'close' => '21:00'], 'source' => 'https://example.com'], 'state' => 'WY'];
        // Rain all morning, dry and cold by the evening, 9 inches overnight.
        $hour = fn (Carbon $l) => ['tempC' => $l->hour < 12 ? 3.0 : -4.0] + ($l->hour >= 8 && $l->hour < 12 && $l->format('Y-m-d') === '2026-12-19' ? ['pct' => 90, 'type' => 'rain'] : [])
            + ($l->format('Y-m-d') === '2026-12-19' && $l->hour < 8 ? ['snowIn' => 1.2] : []);
        $day = DayVerdict::build($this->input($this->morning(), $hour, $ctx))['days'][0];
        $this->assertSame('Evening only: 6 PM to 9 PM', $this->texts($day)[0]);
        $this->assertStringNotContainsString('Rain', implode(' ', $this->texts($day)), 'The morning rain is long gone');
        $this->assertStringNotContainsString('early', implode(' ', $this->texts($day)) . ($day['crowds']['f'] ?? ''));
        $this->assertSame([18, 19, 20], array_column($day['hours'], 'hour'));
        $this->assertSame(['dark'], array_values(array_unique(array_column($day['hours'], 'look'))), 'No sun at 6 PM in December');
        // A holiday weekday it's usually shut: check first, then its hours.
        $shut = ['liftHours' => $ctx['liftHours'] + ['days' => ['wed', 'fri']], 'state' => 'WY'];
        $monday = DayVerdict::build($this->input($this->morning('2026-12-28'), fn () => [], $shut))['days'][0];
        $this->assertSame(['check', 'evening'], array_slice(array_column($monday['reasons'], 'kind'), 0, 2));
        // Today counts until its evening is nearly over, not until 2 PM.
        $first = fn (string $time) => DayVerdict::build($this->input(Carbon::parse("2026-12-19 {$time}", self::TZ)->utc(), $hour, $ctx))['days'][0]['name'];
        $this->assertSame(['Today', 'Tomorrow'], [$first('16:00'), $first('20:30')]);
    }

    public function testNoMorningLeftToSkiAfterNoon()
    {
        $rain = fn (Carbon $l) => $l->format('Y-m-d') === '2026-12-19' && $l->hour >= 14 && $l->hour < 18 ? ['pct' => 80, 'type' => 'rain', 'tempC' => 4.0] : [];
        $say = fn (string $time) => $this->texts(DayVerdict::build($this->input(Carbon::parse("2026-12-19 {$time}", self::TZ)->utc(), $rain))['days'][0])[0];
        $this->assertSame(['Rain from 2 PM: ski the morning', 'Rain from 2 PM', 'Rain from 2 PM'], [$say('08:00'), $say('12:05'), $say('13:30')]);
    }

    public function testNoNightBeforeTheFirstPublishedOne()
    {
        $late = ['weekday' => ['open' => '09:00', 'close' => '21:00'], 'source' => 'x'];
        $entry = ['schedule' => [], 'extra' => [], 'season' => ['from' => '2027-01-08', 'to' => null], 'source' => 'x'];
        $this->assertNull(NightSkiing::closeFor($entry, $late, Carbon::parse('2027-01-05')));
        $this->assertSame('9 PM', NightSkiing::closeFor($entry, $late, Carbon::parse('2027-01-11'))['label']);
    }

    /** An evening hill: what the day did before it opens, what falls while it runs, and no sun after dark. */
    public function testAnEveningAfterRainOrAThawIsNeverAPowderDay()
    {
        $ctx = ['liftHours' => ['weekday' => ['open' => '16:00', 'close' => '21:00'], 'weekend' => null, 'source' => 'x'], 'state' => 'MO'];
        $on = fn (callable $hour) => fn (Carbon $l) => $l->format('Y-m-d') === '2026-12-19' ? $hour($l->hour) : ['tempC' => -6.0];
        $day = fn (callable $hour) => DayVerdict::build($this->input($this->morning(), $on($hour), $ctx))['days'][0];
        $snow = fn (int $h) => $h < 7 ? ['snowIn' => 1.2, 'tempC' => -6.0] : [];
        $rain = $day(fn ($h) => $snow($h) + ($h >= 8 && $h < 15 ? ['pct' => 90, 'type' => 'rain', 'tempC' => 4.0] : ['tempC' => -5.0]));
        $this->assertSame('fair', $rain['rating']);
        $this->assertContains('Firm and icy: rain, then a hard freeze', $this->texts($rain));
        $thaw = $day(fn ($h) => ['tempC' => $h >= 9 && $h < 15 ? 7.0 : -6.0]);
        $this->assertSame(['fair', 'Firm and icy: a thaw, then a hard freeze'], [$thaw['rating'], $this->texts($thaw)[1]]);
        // Snow while it runs counts; clear skies at 7 PM aren't a bluebird day.
        $evening = $day(fn ($h) => ['tempC' => -6.0] + ($h >= 14 && $h < 21 ? ['snowIn' => 0.5] : []));
        $this->assertContains('4″ of new snow in the evening', $this->texts($evening));
        $clear = $day(fn ($h) => $snow($h) + ['tempC' => -6.0, 'sky' => 5]);
        $this->assertSame('powder', $clear['rating']);
        $this->assertStringNotContainsString('Bluebird', implode(' ', $this->texts($clear)));
        // With room for one reason: its hours, then the weather.
        $v = DayVerdict::build($this->input($this->morning(), $on(fn ($h) => $snow($h) + ['tempC' => -6.0]), $ctx));
        $this->assertStringStartsWith('Best day: today, a powder day. Evening only: 4 PM to 9 PM. ', $v['summary']['f']);
        $this->assertStringContainsString('new snow', DayVerdict::stored($v)['days'][0]['reason']['f']);
    }

    public function testOnlyTheEveningIsAfterDark()
    {
        // Marmot Basin in late December: sunrise is after 9.
        $ctx = ['liftHours' => ['weekday' => ['open' => '08:00', 'close' => '16:00'], 'source' => 'x'], 'lat' => 52.8, 'lon' => -118.1];
        $day = DayVerdict::build($this->input($this->morning(), fn () => ['sky' => 10], $ctx))['days'][0];
        $this->assertNotContains('dark', array_column($day['hours'], 'look'));
    }

    public function testOfTwoEqualDaysTheOneWithMoreSnowIsBest()
    {
        $hour = fn (Carbon $l) => ['tempC' => -6.0] + ($l->format('Y-m-d') === '2026-12-20' && $l->hour < 7 ? ['snowIn' => 1.0] : []) + ($l->format('Y-m-d') === '2026-12-21' && $l->hour < 7 ? ['snowIn' => 3.0] : []);
        $v = DayVerdict::build($this->input($this->morning(), $hour));
        $this->assertSame(['powder', 'powder'], [$v['days'][1]['rating'], $v['days'][2]['rating']]);
        $this->assertStringStartsWith('Best day: Monday, a powder day. 21″', $v['summary']['f']);
        // The trip planner names the same one.
        $kept = DayVerdict::stored($v)['days'];
        $daily = array_map(fn ($d) => ['date' => $d['date'], 'label' => 'x', 'snowIn' => 1.0, 'smHours' => 5], $kept);
        $r = \AlbrightLabs\CanTheyMakeSnow\Classes\TripPlanner::rank([['name' => 'A', 'slug' => 'a', 'state' => 'VT', 'url' => '/a', 'lat' => 43.0, 'lon' => -72.0, 'fresh' => true, 'daily' => $daily, 'verdict' => $kept]], ['state' => 'VT'], array_column($kept, 'date'));
        $this->assertSame('2026-12-21', $r[0]['best']['date']);
    }

    public function testClosingAfterMidnight()
    {
        $late = ['weekday' => ['open' => '10:00', 'close' => '21:00'], 'byDay' => ['fri' => ['open' => '10:00', 'close' => '03:00']], 'weekend' => ['open' => '09:00', 'close' => '00:00'], 'source' => 'x'];
        $this->assertSame([27, 0], LiftHours::on($late, Carbon::parse('2027-01-08'))['close']);
        $this->assertSame(['3 AM', 'midnight', '9 PM'], array_map(fn ($d) => LiftHours::label(LiftHours::on($late, Carbon::parse($d))['close']), ['2027-01-08', '2027-01-09', '2027-01-11']));
        $this->assertSame('3 AM', NightSkiing::closeFor(null, $late, Carbon::parse('2027-01-08'))['label']);
        $this->assertStringContainsString('Fri 10 AM to 3 AM', LiftHours::summary($late, Carbon::parse('2027-01-11'))['text']);
    }

    /** Lift hours and night skiing never tell two stories: late lifts mean night skiing, and nights don't outlast late lifts. */
    public function testLiftHoursAndNightSkiingAgreeAllWinter()
    {
        $clash = [];
        $states = [];
        foreach (glob(__DIR__ . '/../../updates/seeds/*.json') as $file) {
            foreach (json_decode(file_get_contents($file), true) ?: [] as $r) {
                if (isset($r['slug'], $r['state'])) {
                    $states[$r['slug']] = $r['state'];
                }
            }
        }
        foreach (array_keys(LiftHours::all()['resorts']) as $slug) {
            [$lifts, $night] = [LiftHours::forSlug($slug), NightSkiing::forSlug($slug)];
            $last = SeasonStatus::planned($slug)['closes'] ?? '2027-04-30';
            for ($d = Carbon::parse('2026-12-28'); $d->toDateString() <= min($last, '2027-04-30'); $d->addDay()) {
                $on = LiftHours::on($lifts, $d);
                if (!$on || $on['close'][0] < 19 || LiftHours::runsOn($lifts, $d, $states[$slug] ?? null) === false || LiftHours::mayOpen($lifts, $d, $states[$slug] ?? null)) {
                    continue;
                }
                $close = NightSkiing::closeFor($night, $lifts, $d, $states[$slug] ?? null);
                if ((!$close && $on['close'][0] >= 20) || ($close && $close['label'] !== LiftHours::label($on['close']) && $close['hour'] * 60 + $close['minute'] > $on['close'][0] * 60 + $on['close'][1])) {
                    $clash[$slug] ??= $d->toDateString() . ' lifts ' . LiftHours::label($on['close']) . ', night ' . ($close['label'] ?? 'none');
                }
            }
        }
        $this->assertSame([], $clash);
    }

    public function testSnowThatShowsAsSixInchesIsAPowderDay()
    {
        $day = fn (float $total) => DayVerdict::build($this->input($this->morning(), fn (Carbon $l) => ['tempC' => -6.0] + ($l->format('Y-m-d') === '2026-12-19' && $l->hour < 5 ? ['snowIn' => $total / 5] : [])))['days'][0];
        $this->assertSame(['powder', '6″ of new snow overnight'], [$day(5.6)['rating'], $this->texts($day(5.6))[0]]);
        $this->assertSame(['good', '5″ of new snow overnight'], [$day(5.4)['rating'], $this->texts($day(5.4))[0]]);
    }

    public function testSummerRidesDontOpenAClosedHill()
    {
        $feed = fn (string $today, ?string $last, ?string $opened = null) => ['feed' => ['today' => $today, 'openedOn' => $opened, 'lastOpen' => $last, 'allSeason' => false]];
        $on = fn (array $season, string $day) => SeasonStatus::on($season, Carbon::parse($day))['state'];
        $big = ['planned' => ['opens' => '2026-11-26', 'closes' => '2027-04-11', 'source' => 'x']];
        $this->assertSame('open', $on($feed('2027-04-20', '2027-04-20', '2026-11-26') + $big, '2027-04-20'), 'Running on after its planned last day');
        $this->assertSame('closed', $on($feed('2027-06-20', '2027-06-20', '2026-11-26') + $big, '2027-06-20'), 'Sightseeing');
        // Fall rides to Oct 11, opening planned for Nov 26.
        $this->assertSame('not-yet', $on($feed('2026-11-05', '2026-10-11', '2026-07-01') + $big, '2026-11-05'));
        $this->assertSame('not-yet', $on($feed('2026-10-05', '2026-10-05', '2026-07-01') + $big, '2026-10-05'));
        $this->assertSame('open', $on($feed('2026-11-15', '2026-11-15', '2026-11-14') + $big, '2026-11-15'), 'It really opened early');
    }

    public function testTheEveningSaysWhatWillFall()
    {
        $ctx = ['night' => ['schedule' => [['days' => NightSkiing::DAYS, 'close' => '21:00']], 'source' => 'x']];
        $say = fn (string $type) => DayVerdict::build($this->input($this->morning(), fn (Carbon $l) => $l->format('Y-m-d') === '2026-12-19' && $l->hour >= 17 ? ['pct' => 80, 'type' => $type, 'tempC' => 1.0] : [], $ctx))['days'][0]['night']['reasons'][0]['f'];
        $this->assertSame(['Mixed rain and snow likely in the evening', 'Rain likely in the evening', 'Freezing rain likely in the evening'], [$say('mixed'), $say('rain'), $say('freezing')]);
    }

    public function testDaysInWords()
    {
        $this->assertSame(
            ['Mon to Thu and Sat', 'Tue, Thu and Sat', 'Wed to Sat', 'Thu to Mon', 'Fri and Sat', 'Mon', 'daily'],
            array_map(fn ($d) => NightSkiing::daysText($d), [['mon', 'tue', 'wed', 'thu', 'sat'], ['tue', 'thu', 'sat'], ['wed', 'thu', 'fri', 'sat'], ['thu', 'fri', 'sat', 'sun', 'mon'], ['fri', 'sat'], ['mon'], NightSkiing::DAYS])
        );
    }

    public function testLastWintersDatesSayNothingAboutTheNextOne()
    {
        $old = ['planned' => ['opens' => '2026-11-26', 'closes' => '2027-04-11', 'source' => 'x']];
        $on = fn (array $season, string $day) => SeasonStatus::on($season, Carbon::parse($day))['state'] ?? null;
        $this->assertSame(['closed', 'closed', 'not-yet', 'not-yet', null, null], array_map(fn ($d) => $on($old, $d), ['2027-05-01', '2027-09-20', '2027-10-05', '2027-11-14', '2027-11-15', '2028-01-10']));
        $feed = fn (string $today, ?string $last, bool $season = false) => ['feed' => ['today' => $today, 'days' => 200, 'openedOn' => null, 'lastOpen' => $last, 'allSeason' => $season]] + $old;
        $this->assertSame(['not-yet', 'open', 'open'], [$on($feed('2027-11-19', '2027-04-11'), '2027-11-19'), $on($feed('2027-11-20', '2027-11-20'), '2027-11-20'), $on($feed('2027-11-20', '2027-11-20'), '2027-11-26')]);
        // South: last year's dates count until its next April, then its usual summer rule.
        $south = ['south' => true, 'planned' => ['opens' => '2027-06-12', 'closes' => '2027-10-04', 'source' => 'x']];
        $this->assertSame(['not-yet', 'open', 'closed', 'closed', 'closed', null], array_map(fn ($d) => $on($south, $d), ['2027-05-10', '2027-07-01', '2027-11-01', '2028-02-01', '2028-04-20', '2028-07-01']));
    }

    public function testAHillStillSkiingInJulyIsOpen()
    {
        $july = fn (string $today, ?string $last) => ['planned' => ['opens' => '2026-11-10', 'closes' => '2027-07-15', 'source' => 'x'], 'feed' => ['today' => $today, 'days' => 200, 'openedOn' => null, 'lastOpen' => $last, 'allSeason' => false]];
        $on = fn (array $season, string $day) => SeasonStatus::on($season, Carbon::parse($day))['state'];
        $this->assertSame(['open', 'closed', 'closed'], [$on($july('2027-07-05', '2027-07-05'), '2027-07-05'), $on($july('2027-07-12', '2027-07-12'), '2027-07-16'), $on($july('2027-07-20', '2027-07-20'), '2027-07-20')]);
    }

    /** A feed only just added may have seen only the days the hill is shut. */
    public function testANewFeedAloneCantSayNotOpenYet()
    {
        $new = fn (int $days) => ['feed' => ['today' => '2026-12-28', 'days' => $days, 'openedOn' => null, 'lastOpen' => null, 'allSeason' => false]];
        $on = fn (int $days) => SeasonStatus::on($new($days), Carbon::parse('2026-12-28'))['state'] ?? null;
        $this->assertSame([null, 'not-yet'], [$on(2), $on(7)]);
    }

    public function testNightsOrHoursKnownForAFewDatesOnly()
    {
        $extra = ['schedule' => [], 'extra' => [['from' => '2026-12-29', 'to' => '2027-01-02', 'close' => '20:00']], 'source' => 'x'];
        $say = fn (array $e, string $season = 'open') => NightSkiing::summary($e, Carbon::parse('2026-12-28'), $season)['text'];
        $this->assertSame('Select nights: Dec 29 to Jan 2 until 8 PM', $say($extra));
        $this->assertSame('Nights posted so far: Dec 29 to Jan 2 until 8 PM', $say(['partial' => true] + $extra));
        $this->assertSame("If it's open by then, select nights: Dec 29 to Jan 2 until 8 PM", $say($extra, 'not-yet'));
        // Lifts that run late on a few dates soon, with nothing else about nights on file.
        $lifts = ['weekday' => ['open' => '10:00', 'close' => '16:30'], 'periods' => [['from' => '2026-12-26', 'to' => '2026-12-30', 'weekday' => ['open' => '09:00', 'close' => '20:30'], 'weekend' => null]], 'source' => 'x'];
        $this->assertSame('Select nights: Dec 28 to Dec 30 until 8:30 PM', NightSkiing::summary(null, Carbon::parse('2026-12-28'), 'open', $lifts)['text']);
        // Hours for a few dates, at a hill that isn't open yet.
        $dates = ['weekday' => null, 'periods' => [['from' => '2026-12-31', 'to' => '2026-12-31', 'weekday' => ['open' => '09:00', 'close' => '17:00'], 'weekend' => null]], 'source' => 'x'];
        $this->assertSame("If it's open by then: Dec 31: 9 AM to 5 PM", LiftHours::summary($dates, Carbon::parse('2026-12-28'), 'not-yet')['text']);
    }

    public function testATraceOfSnowDoesntMakeTheBestDay()
    {
        $best = fn (array $new) => DayVerdict::summary(array_map(fn ($n, $i) => ['date' => '2026-12-2' . $i, 'name' => ['Today', 'Tomorrow', 'Wednesday'][$i], 'rating' => 'good', 'score' => 3, 'new' => $n, 'reasons' => [['kind' => 'cold', 'f' => 'x', 'c' => 'x']]], $new, array_keys($new)))['date'];
        $this->assertSame(['2026-12-20', '2026-12-22'], [$best([0.0, 0.3, 0.9]), $best([0.3, 1.0, 2.4])]);
    }

    public function testAnEveningWithSomeRainDoesntSayNoRain()
    {
        $ctx = ['night' => ['schedule' => [['days' => NightSkiing::DAYS, 'close' => '21:00']], 'source' => 'x']];
        $say = fn (int $pct, array $at, string $type = 'rain') => DayVerdict::build($this->input($this->morning(), fn (Carbon $l) => $l->format('Y-m-d') === '2026-12-19' && in_array($l->hour, $at, true) ? ['pct' => $pct, 'type' => $type, 'tempC' => 1.0] : [], $ctx))['days'][0]['night'];
        $this->assertSame(['fair', 'Rain likely around 6 PM'], [$say(80, [18])['rating'], $say(80, [18])['reasons'][0]['f']]);
        $this->assertSame(['fair', 'A chance of mixed rain and snow in the evening (35%)'], [$say(35, [17, 18, 19], 'mixed')['rating'], $say(35, [17, 18, 19], 'mixed')['reasons'][0]['f']]);
        $this->assertSame(['good', 'No rain or strong wind in the evening'], [$say(20, [17, 18])['rating'], $say(20, [17, 18])['reasons'][0]['f']]);
        $this->assertSame('poor', $say(80, [18, 19])['rating']);
    }

    public function testNightSkiingThatHasntStarted()
    {
        $entry = ['schedule' => [['days' => NightSkiing::DAYS, 'close' => '20:00']], 'extra' => [['from' => '2026-12-31', 'to' => '2026-12-31', 'close' => '23:00']], 'waiting' => '2026-12-28', 'source' => 'x'];
        $on = fn (string $day) => NightSkiing::closeFor($entry, null, Carbon::parse($day))['label'] ?? null;
        $this->assertSame(['8 PM', null, '11 PM', null, '8 PM'], [$on('2026-12-27'), $on('2026-12-29'), $on('2026-12-31'), $on('2027-01-07'), $on('2027-01-08')]);
        $this->assertSame('Not started yet, as of Dec 28. Planned: nightly until 8 PM', NightSkiing::summary($entry, Carbon::parse('2026-12-29'))['text']);
        $this->assertSame('Until 11 PM tonight', NightSkiing::summary($entry, Carbon::parse('2026-12-31'))['now']);
        $this->assertSame('Nightly until 8 PM', NightSkiing::summary($entry, Carbon::parse('2027-01-08'))['text']);
    }

    public function testTheSeasonLineStartsWhenItReallyOpened()
    {
        $entry = ['weekday' => ['open' => '08:30', 'close' => '16:00'], 'season' => ['from' => '2026-12-12', 'to' => '2027-04-04'], 'source' => 'x'];
        $this->assertSame(['Dec 27 to Apr 4', 'Dec 12 to Apr 4'], [LiftHours::summary($entry, Carbon::parse('2026-12-28'), 'open', null, '2026-12-27')['season'], LiftHours::summary($entry, Carbon::parse('2026-12-28'))['season']]);
    }

    public function testAFeedThatNeverShowedALiftStillClosesOnTheClosingDay()
    {
        $season = fn (string $today) => ['planned' => ['opens' => '2026-12-14', 'closes' => '2027-04-04', 'source' => 'x'], 'feed' => ['today' => $today, 'days' => 100, 'openedOn' => null, 'lastOpen' => null, 'allSeason' => false]];
        $on = fn (string $today, string $day) => SeasonStatus::on($season($today), Carbon::parse($day))['state'];
        $this->assertSame(['open', 'closed', 'closed'], [$on('2027-04-03', '2027-04-04'), $on('2027-04-03', '2027-04-05'), $on('2027-04-20', '2027-04-20')]);
    }
}
