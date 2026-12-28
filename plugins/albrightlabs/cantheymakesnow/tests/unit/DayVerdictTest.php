<?php

use Carbon\Carbon;
use PHPUnit\Framework\TestCase;
use AlbrightLabs\CanTheyMakeSnow\Classes\DayVerdict;
use AlbrightLabs\CanTheyMakeSnow\Classes\OpenMeteoForecast;
use AlbrightLabs\CanTheyMakeSnow\Classes\WeatherService;

require_once __DIR__ . '/../../classes/Units.php';
require_once __DIR__ . '/../../classes/WeatherService.php';
require_once __DIR__ . '/../../classes/OpenMeteoForecast.php';
require_once __DIR__ . '/../../classes/Holidays.php';
require_once __DIR__ . '/../../classes/NightSkiing.php';
require_once __DIR__ . '/../../classes/LiftHours.php';
require_once __DIR__ . '/../../classes/Hemisphere.php';
require_once __DIR__ . '/../../classes/OpenMeteoBudget.php';
require_once __DIR__ . '/../../classes/SeasonStatus.php';
require_once __DIR__ . '/../../classes/DayVerdict.php';

class DayVerdictTest extends TestCase
{
    const TZ = 'America/New_York';

    /**
     * Inputs for DayVerdict::build from one function of local time, which returns any of
     * tempC, making, snowIn, gust, summitGust, pct and type for that hour (defaults: a cold,
     * calm, dry hour too warm to make snow).
     */
    private function input(Carbon $now, callable $hour, ?array $status = null): array
    {
        $in = ['timeZone' => self::TZ, 'now' => $now, 'base' => [], 'summit' => [], 'extras' => [], 'summitExtras' => [], 'snowIn' => [], 'past' => [], 'status' => $status];
        $nowHour = $now->copy()->utc()->startOfHour()->timestamp;
        for ($t = $nowHour - 80 * 3600; $t < $nowHour + 8 * 86400; $t += 3600) {
            $h = $hour(Carbon::createFromTimestampUTC($t)->setTimezone(self::TZ)) + ['tempC' => -1.0, 'making' => false, 'snowIn' => 0.0, 'gust' => 10, 'pct' => 0, 'type' => null];
            if ($t < $nowHour) {
                $in['past'][$t] = ['tempC' => $h['tempC'], 'snowIn' => $h['snowIn'], 'making' => $h['making']];
                continue;
            }
            $in['base'][] = ['time' => Carbon::createFromTimestampUTC($t), 'tempC' => $h['tempC'], 'wetBulbC' => $h['making'] ? -4.0 : 0.0, 'snow' => $h['making']];
            $in['extras'][$t] = ['windMph' => 5, 'gustMph' => $h['gust'], 'precipPct' => $h['pct'], 'precipType' => $h['type']];
            if (isset($h['summitGust'])) {
                $in['summitExtras'][$t] = ['windMph' => 10, 'gustMph' => $h['summitGust'], 'precipPct' => $h['pct'], 'precipType' => $h['type']];
            }
            $in['snowIn'][$t] = $h['snowIn'];
        }
        return $in;
    }

    private function morning(): Carbon
    {
        return Carbon::parse('2026-12-19 08:00', self::TZ)->utc();
    }

    public function testACalmColdDayIsGoodAndSaysWhy()
    {
        $v = DayVerdict::build($this->input($this->morning(), fn () => []));
        // Seven days (resort pages show the first three).
        $this->assertCount(7, $v['days']);
        $this->assertSame(['2026-12-19', '2026-12-20', '2026-12-21'], array_column(array_slice($v['days'], 0, 3), 'date'));
        $this->assertSame(['Today', 'Tomorrow', 'Monday'], array_column(array_slice($v['days'], 0, 3), 'name'));
        $this->assertSame([2, false], [$v['days'][0]['score'], $v['days'][0]['early']]);
        $this->assertSame('good', $v['days'][0]['rating']);
        $this->assertSame('No rain, ice or strong wind likely while the lifts run', $v['days'][0]['reasons'][0]['f']);
    }

    public function testSixInchesOvernightIsAPowderDay()
    {
        // 8 hours of 1" from 10 PM to 6 AM before Sunday, plus a night cold enough to make snow.
        $v = DayVerdict::build($this->input($this->morning(), fn (Carbon $l) => [
            'snowIn' => ($l->format('Y-m-d') === '2026-12-19' && $l->hour < 6) || ($l->format('Y-m-d') === '2026-12-18' && $l->hour >= 22) ? 1.0 : 0.0,
            'making' => $l->hour >= 19 || $l->hour < 7,
        ]));
        $today = $v['days'][0];
        $this->assertSame(['powder', 'Powder day'], [$today['rating'], $today['ratingLabel']]);
        $this->assertSame(['snow', '8″ of new snow overnight', '20 cm of new snow overnight'], [$today['reasons'][0]['kind'], $today['reasons'][0]['f'], $today['reasons'][0]['c']]);
        $this->assertSame('making', $today['reasons'][1]['kind']);
        $this->assertSame('New snow since 4 PM yesterday', $v['today'][1]['label']);
        $this->assertSame('8″', $v['today'][1]['value']['f']);
    }

    public function testRainDuringLiftHoursIsPoorAndAChanceIsFair()
    {
        $v = DayVerdict::build($this->input($this->morning(), fn (Carbon $l) => match ($l->format('Y-m-d')) {
            '2026-12-19' => $l->hour >= 10 && $l->hour < 14 ? ['pct' => 70, 'type' => 'rain', 'tempC' => 4.0] : [],
            '2026-12-20' => $l->hour === 12 ? ['pct' => 35, 'type' => 'freezing'] : [],
            default => [],
        }));
        $this->assertSame('poor', $v['days'][0]['rating']);
        $this->assertSame('Rain likely at the base', $v['days'][0]['reasons'][0]['f']);
        $this->assertSame('fair', $v['days'][1]['rating']);
        $this->assertSame('A chance of freezing rain (35%)', $v['days'][1]['reasons'][0]['f']);
        // And the outlook gets the same notes.
        $this->assertSame('Rain likely at the base', $v['notes']['2026-12-19'][0]['f']);
    }

    public function testWindHoldsFromSummitGusts()
    {
        $v = DayVerdict::build($this->input($this->morning(), fn (Carbon $l) => ['summitGust' => match ($l->format('Y-m-d')) {
            '2026-12-19' => 38,
            '2026-12-20' => 52,
            default => 70,
        }]));
        $this->assertSame(['fair', 'fair', 'fair'], array_column(array_slice($v['days'], 0, 3), 'rating'));
        $this->assertSame('Gusts to 38 mph up top: some lifts may hold', $v['days'][0]['reasons'][0]['f']);
        $this->assertSame('Gusts to 84 km/h up top: wind holds likely', $v['days'][1]['reasons'][0]['c']);
        $this->assertSame('Gusts to 70 mph up top: upper lifts likely closed', $v['days'][2]['reasons'][0]['f']);

        // Without a summit forecast, base gusts that strong mean most lifts stop.
        $base = DayVerdict::build($this->input($this->morning(), fn () => ['gust' => 65]));
        $this->assertSame('poor', $base['days'][0]['rating']);
        $this->assertSame('Gusts to 65 mph: most lifts likely on hold', $base['days'][0]['reasons'][0]['f']);
    }

    public function testAThawThenAHardFreezeMeansIce()
    {
        $v = DayVerdict::build($this->input($this->morning(), fn (Carbon $l) => match ($l->format('Y-m-d')) {
            '2026-12-19' => ['tempC' => $l->hour >= 10 && $l->hour < 16 ? 4.0 : 0.0],
            '2026-12-20' => ['tempC' => $l->hour < 9 ? -6.0 : -3.0],
            default => [],
        }));
        $this->assertSame('fair', $v['days'][1]['rating']);
        $this->assertSame(['ice', 'Firm and icy early: a thaw, then a hard freeze'], [$v['days'][1]['reasons'][0]['kind'], $v['days'][1]['reasons'][0]['f']]);
    }

    public function testLiftsOpenTodayFromTheFeed()
    {
        $late = Carbon::parse('2026-12-19 11:00', self::TZ)->utc();
        $feed = fn ($open) => ['liftsOpen' => $open, 'liftsTotal' => 20, 'stale' => false, 'today' => true, 'at' => '10:45 AM'];

        $few = DayVerdict::build($this->input($late, fn () => [], $feed(3)));
        $this->assertSame('poor', $few['days'][0]['rating']);
        $this->assertSame('Only 3 of 20 lifts open', $few['days'][0]['reasons'][0]['f']);
        $this->assertSame(['Lifts open, 10:45 AM', '3 of 20'], [end($few['today'])['label'], end($few['today'])['value']['f']]);
        $this->assertSame('good', $few['days'][1]['rating'], 'Only today uses the feed');

        $many = DayVerdict::build($this->input($late, fn () => [], $feed(15)));
        $this->assertSame('good', $many['days'][0]['rating']);
        $this->assertSame('15 of 20 lifts open', $many['days'][0]['reasons'][0]['f']);

        // Yesterday's report, or before lifts turn, says nothing about today.
        $old = DayVerdict::build($this->input($late, fn () => [], ['today' => false] + $feed(0)));
        $this->assertSame('good', $old['days'][0]['rating']);
    }

    public function testAfterTwoTheFirstDayIsTomorrow()
    {
        $v = DayVerdict::build($this->input(Carbon::parse('2026-12-19 15:00', self::TZ)->utc(), fn () => []));
        $this->assertSame(['2026-12-20', 'Tomorrow'], [$v['days'][0]['date'], $v['days'][0]['name']]);
        $this->assertCount(7, $v['days']);
        $this->assertSame(['date' => '2026-12-20', 'name' => 'Tomorrow', 'rating' => 'good', 'ratingLabel' => 'Good'],
            array_intersect_key(DayVerdict::headline($v), array_flip(['date', 'name', 'rating', 'ratingLabel'])));
    }

    public function testDaysPastNoaasSnowAmountsAreAnEarlyLookFromTheModels()
    {
        // NOAA's snow amounts stop after 72 hours; the models see 5–12" on Wednesday the 23rd.
        $in = $this->input($this->morning(), fn () => []);
        $cut = $this->morning()->copy()->startOfHour()->timestamp + 72 * 3600;
        $in['snowIn'] = array_filter($in['snowIn'], fn ($t) => $t < $cut, ARRAY_FILTER_USE_KEY);
        $in['outlook'] = ['2026-12-23' => ['low' => 5.0, 'high' => 12.0, 'median' => 8.0, 'models' => 3, 'agree' => false]];
        $v = DayVerdict::build($in);
        $days = array_column($v['days'], null, 'date');
        $this->assertFalse($days['2026-12-21']['early']);
        $this->assertTrue($days['2026-12-23']['early']);
        // Never a Powder day on the models alone.
        $this->assertSame('good', $days['2026-12-23']['rating']);
        $this->assertSame('Snow possible: 5–12″ (weather models)', $days['2026-12-23']['reasons'][0]['f']);
        // And no "no new snow in 3 days" from hours with no snow amounts.
        $this->assertNotContains('stale', array_column($days['2026-12-24']['reasons'], 'kind'));
    }

    public function testTheBestDayAndWhatEachResortKeeps()
    {
        $v = DayVerdict::build($this->input($this->morning(), fn (Carbon $l) => [
            'snowIn' => $l->format('Y-m-d') === '2026-12-20' && $l->hour < 6 ? 1.5 : 0.0,
        ]));
        $this->assertSame('powder', $v['days'][1]['rating']);
        $this->assertSame(3, $v['days'][1]['score']);
        $this->assertSame('Best day: tomorrow, a powder day. 9″ of new snow overnight', $v['summary']['f']);
        $this->assertSame('2026-12-20', $v['summary']['date']);

        // Kept per resort: the headline as before, and each day's rating, score, early flag and first reason.
        $kept = DayVerdict::stored($v);
        $this->assertSame(['2026-12-19', 'Today', 'good'], [$kept['date'], $kept['name'], $kept['rating']]);
        $this->assertCount(7, $kept['days']);
        $this->assertSame(['date' => '2026-12-20', 'rating' => 'powder', 'score' => 3, 'early' => false, 'new' => 9.0, 'kinds' => ['snow'], 'gust' => 10], array_diff_key($kept['days'][1], ['reason' => 1]));
        $this->assertSame('9″ of new snow overnight', $kept['days'][1]['reason']['f']);
        $this->assertSame('Tomorrow', DayVerdict::dayName('2026-12-20', '2026-12-19'));
        $this->assertSame('Tuesday', DayVerdict::dayName('2026-12-22', '2026-12-19'));
    }

    public function testPrecipitationTypesFromNoaaAndOpenMeteo()
    {
        $service = new WeatherService();
        $item = fn ($start, $hours, $kinds) => ['validTime' => "{$start}/PT{$hours}H", 'value' => array_map(fn ($k) => ['coverage' => 'likely', 'weather' => $k, 'intensity' => 'light'], $kinds)];
        $types = $service->precipTypes([
            $item('2026-12-19T12:00:00+00:00', 2, ['snow_showers']),
            $item('2026-12-19T14:00:00+00:00', 1, ['rain_showers', 'snow_showers']),
            $item('2026-12-19T15:00:00+00:00', 1, ['freezing_rain', 'rain']),
            $item('2026-12-19T16:00:00+00:00', 1, ['rain']),
            ['validTime' => '2026-12-19T17:00:00+00:00/PT1H', 'value' => [['coverage' => null, 'weather' => null, 'intensity' => null]]],
        ]);
        $t = Carbon::parse('2026-12-19T12:00:00Z')->timestamp;
        $this->assertSame([$t => 'snow', $t + 3600 => 'snow', $t + 7200 => 'mixed', $t + 10800 => 'freezing', $t + 14400 => 'rain'], $types);

        // Open-Meteo's weather codes go through the same items.
        $om = $service->precipTypes([['validTime' => '2026-12-19T12:00:00+00:00/PT1H', 'value' => OpenMeteoForecast::weatherItems(66)]]);
        $this->assertSame([$t => 'freezing'], $om);
    }
}
