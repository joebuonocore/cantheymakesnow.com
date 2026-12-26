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
        $this->assertSame(['No rain, ice or strong wind in the forecast'], $this->texts($v['days'][0]));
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
        $this->assertSame('No rain or strong wind this evening', $v['days'][0]['night']['reasons'][0]['f']);
        $this->assertNull($v['days'][1]['night'], 'No night skiing on Sundays');

        $wet = DayVerdict::build($this->input($this->morning(), fn (Carbon $l) => $l->format('Y-m-d') === '2026-12-19' && $l->hour >= 17 ? ['pct' => 70, 'type' => 'rain'] : [], ['night' => $night]));
        $this->assertSame(['poor', 'Rain likely this evening'], [$wet['days'][0]['night']['rating'], $wet['days'][0]['night']['reasons'][0]['f']]);

        $this->assertNull(NightSkiing::closeOn($night, Carbon::parse('2027-03-20')), 'After the night season');
        $holiday = $night + ['extra' => [['from' => '2026-12-26', 'to' => '2027-01-01', 'days' => ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'], 'close' => '21:30']]];
        $this->assertSame('9:30 PM', NightSkiing::closeOn($holiday, Carbon::parse('2026-12-29'))['label']);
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
        $this->assertSame(['text' => '8:30 AM to 3:30 PM weekdays, 8 AM to 4 PM weekends', 'season' => 'Nov 27 to Apr 11', 'period' => null, 'source' => 'https://example.com'], LiftHours::summary($entry, Carbon::parse('2026-12-21')));
        // Dated hours: used on their dates, shown while current or to come.
        $holiday = ['periods' => [['from' => '2026-12-26', 'to' => '2027-01-03', 'weekday' => ['open' => '08:30', 'close' => '16:00'], 'weekend' => null]], 'source' => 'https://example.com'];
        $this->assertSame(['open' => [8, 30], 'close' => [16, 0]], LiftHours::on($holiday, Carbon::parse('2026-12-27')));
        $this->assertNull(LiftHours::on($holiday, Carbon::parse('2027-01-10')));
        $this->assertSame('8:30 AM to 4 PM, Dec 26 to Jan 3', LiftHours::summary($holiday, Carbon::parse('2026-12-26'))['text']);
        $this->assertNull(LiftHours::summary($holiday, Carbon::parse('2027-01-10')));
        $both = $entry + ['periods' => [['from' => '2026-12-26', 'to' => '2027-01-03', 'weekday' => ['open' => '08:00', 'close' => '16:30']]]];
        $this->assertSame(['open' => [8, 0], 'close' => [16, 30]], LiftHours::on($both, Carbon::parse('2026-12-28')));
        $this->assertSame('8 AM to 4:30 PM, Dec 26 to Jan 3', LiftHours::summary($both, Carbon::parse('2026-12-20'))['period']);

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
        // A span that runs into the evening ends the day at 5 PM; an afternoon-only day gets 9 to 4.
        $long = ['weekday' => ['open' => '10:00', 'close' => '21:00'], 'weekend' => ['open' => '06:00', 'close' => '21:00'], 'source' => 'https://example.com'];
        $this->assertSame([10, 17], DayVerdict::liftWindow(['liftHours' => $long], Carbon::parse('2026-12-21')));
        $this->assertSame([8, 17], DayVerdict::liftWindow(['liftHours' => $long], Carbon::parse('2026-12-19')));
        $this->assertSame([9, 16], DayVerdict::liftWindow(['liftHours' => ['weekday' => ['open' => '16:00', 'close' => '21:00']]], Carbon::parse('2026-12-21')));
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
            $this->assertTrue(!empty($e['opens']) || !empty($e['closes']), $slug);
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
}
