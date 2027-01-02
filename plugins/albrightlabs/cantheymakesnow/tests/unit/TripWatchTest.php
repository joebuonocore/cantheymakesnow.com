<?php

use Carbon\Carbon;
use PHPUnit\Framework\TestCase;
use AlbrightLabs\CanTheyMakeSnow\Classes\TripWatch;

/** When to write about a trip, and what counts as news (TripWatch's rule). */
class TripWatchTest extends TestCase
{
    const FROM = '2027-02-14';
    const TO = '2027-02-17';

    /** Evenings in a row: [today, [slug => [date => rating]]]; returns each one's kind and changes as text. */
    private function evenings(array $evenings, string $from = self::FROM, string $to = self::TO, ?array $shown = null): array
    {
        $state = [];
        $out = [];
        foreach ($evenings as $today => $ratings) {
            $step = TripWatch::next($state, $ratings, $shown[$today] ?? array_keys($ratings), $today, $from, $to, $shown !== null);
            $state = $step['state'] ?? $state;
            $out[$today] = $step === null ? null : trim($step['kind'] . ' ' . implode(', ', array_map(fn ($c) => "{$c['slug']} {$c['date']} " . ($c['was'] ?? 'new') . ">{$c['now']}", $step['changes'])));
        }
        return $out;
    }

    public function testWhereATripIs()
    {
        $stage = fn ($today) => TripWatch::stage($today, self::FROM, self::TO);
        $this->assertSame(['far', 'near', 'near', 'last', 'on', 'on', 'ended'], array_map($stage, ['2027-02-06', '2027-02-07', '2027-02-12', '2027-02-13', '2027-02-14', '2027-02-17', '2027-02-18']));
        $this->assertSame('2027-02-07', TripWatch::firstLook(self::FROM));
        // Across New Year, and the night the clocks go forward in March: dates only.
        $this->assertSame(['2026-12-30', '2026-12-31', '2027-01-01', '2027-01-02'], TripWatch::dates('2026-12-30', '2027-01-02'));
        $this->assertSame('2026-12-26', TripWatch::firstLook('2027-01-02'));
        $this->assertSame(['2027-03-13', '2027-03-14', '2027-03-15'], TripWatch::dates('2027-03-13', '2027-03-15'));
        $this->assertSame('last', TripWatch::stage('2027-03-13', '2027-03-14', '2027-03-15'));
    }

    public function testWeWriteInTheEarlyEveningThere()
    {
        $at = fn ($utc, $zone) => TripWatch::evening(Carbon::parse($utc, 'UTC'), $zone);
        // 5 PM in New York is 22:00 UTC, and 21:00 once the clocks go forward on March 14.
        $this->assertSame([null, '2027-03-13', null, '2027-03-14', '2027-03-15'], [$at('2027-03-13 21:59', 'America/New_York'), $at('2027-03-13 22:00', 'America/New_York'),
            $at('2027-03-14 20:59', 'America/New_York'), $at('2027-03-14 21:00', 'America/New_York'), $at('2027-03-16 00:59', 'America/New_York')]);
        $this->assertNull($at('2027-03-16 01:00', 'America/New_York'), '9 PM');
        // Sunday evening in Japan is Sunday morning in New York.
        $this->assertSame('2027-02-14', $at('2027-02-14 08:15', 'Asia/Tokyo'));
        $this->assertNull($at('2027-02-14 08:15', 'America/New_York'));
        // The last word can still go until 8 PM the evening before.
        $can = fn ($local) => TripWatch::canWrite(Carbon::parse($local, 'America/Denver'), 'America/Denver', self::FROM);
        $this->assertSame([true, true, false, false], array_map($can, ['2027-01-05 23:00', '2027-02-13 19:59', '2027-02-13 20:00', '2027-02-14 09:00']));
        $this->assertSame('2027-02-14 03:00', TripWatch::until('America/Denver', self::FROM)->utc()->format('Y-m-d H:i'));
    }

    public function testWhichDaysATripCanHave()
    {
        $now = Carbon::parse('2027-01-01 12:00');
        $this->assertNull(TripWatch::problem('2027-02-14', '2027-02-17', $now));
        $this->assertNull(TripWatch::problem('2027-01-02', '2027-01-02', $now), 'Tomorrow, for a day');
        $this->assertNull(TripWatch::problem('2027-02-10', '2027-02-19', $now), 'Ten days');
        foreach ([['', ''], ['2027-02-30', '2027-03-01'], ['2027-02-17', '2027-02-14'], ['2027-01-01', '2027-01-03'], ['2027-02-10', '2027-02-20'], ['2027-05-30', '2027-06-01'], ["2027-02-14'", '2027-02-17']] as [$from, $to]) {
            $this->assertNotNull(TripWatch::problem($from, $to, $now), "{$from} to {$to}");
        }
        // A season: to the end of May in the north, November in the south; the next one's once it's over.
        $this->assertSame(['2027-05-31', '2027-11-30'], [TripWatch::seasonEnds($now), TripWatch::seasonEnds($now, true)]);
        $this->assertSame(['2028-05-31', '2027-11-30'], [TripWatch::seasonEnds(Carbon::parse('2027-06-01')), TripWatch::seasonEnds(Carbon::parse('2027-06-01'), true)]);
        $this->assertSame('2028-11-30', TripWatch::seasonEnds(Carbon::parse('2027-12-05'), true));
        $this->assertNull(TripWatch::problem('2027-12-30', '2028-01-02', Carbon::parse('2027-10-01')), 'Over New Year');
    }

    public function testAQuietTripGetsAFirstLookAndALastWord()
    {
        $good = ['peak' => ['2027-02-14' => 'good']];
        $both = ['peak' => ['2027-02-14' => 'good', '2027-02-15' => 'fair']];
        $this->assertSame([
            '2027-02-06' => null, '2027-02-07' => 'first', '2027-02-08' => '', '2027-02-09' => '', '2027-02-13' => 'last', '2027-02-14' => null, '2027-02-18' => null,
        ], $this->evenings(['2027-02-06' => $good, '2027-02-07' => $good, '2027-02-08' => $both, '2027-02-09' => $both, '2027-02-13' => $both, '2027-02-14' => $both, '2027-02-18' => $both]));
    }

    public function testOnlyOnceADay()
    {
        $good = ['peak' => ['2027-02-14' => 'good']];
        $first = TripWatch::next([], $good, ['peak'], '2027-02-07', self::FROM, self::TO);
        $this->assertSame('first', $first['kind']);
        $this->assertNull(TripWatch::next($first['state'], ['peak' => ['2027-02-14' => 'poor']], ['peak'], '2027-02-07', self::FROM, self::TO));
        $this->assertSame('change', TripWatch::next($first['state'], ['peak' => ['2027-02-14' => 'poor']], ['peak'], '2027-02-08', self::FROM, self::TO)['kind']);
        // Days changed on the day an email went out: the new first look waits for the next evening.
        $this->assertNull(TripWatch::next(['sent' => '2027-02-07'], $good, ['peak'], '2027-02-07', self::FROM, self::TO));
    }

    public function testABigMoveIsNewsThatEvening()
    {
        $day = fn ($rating) => ['peak' => ['2027-02-14' => $rating]];
        $this->assertSame(['first', 'change peak 2027-02-14 good>poor', 'change peak 2027-02-14 poor>powder', 'change peak 2027-02-14 powder>closed', 'change peak 2027-02-14 closed>poor'],
            array_values($this->evenings(['2027-02-07' => $day('good'), '2027-02-08' => $day('poor'), '2027-02-09' => $day('powder'), '2027-02-10' => $day('closed'), '2027-02-11' => $day('poor')])));
    }

    public function testAOneStepMoveHasToLast()
    {
        $day = fn ($rating) => ['peak' => ['2027-02-14' => $rating]];
        // Good and Fair in turns: one forecast, no news.
        $this->assertSame(['first', '', '', '', '', '', 'last peak 2027-02-14 good>fair'],
            array_values($this->evenings(['2027-02-07' => $day('good'), '2027-02-08' => $day('fair'), '2027-02-09' => $day('good'), '2027-02-10' => $day('fair'), '2027-02-11' => $day('good'), '2027-02-12' => $day('fair'), '2027-02-13' => $day('fair')])));
        // Fair two evenings running is.
        $this->assertSame(['first', '', 'change peak 2027-02-14 good>fair', '', ''],
            array_values($this->evenings(['2027-02-07' => $day('good'), '2027-02-08' => $day('fair'), '2027-02-09' => $day('fair'), '2027-02-10' => $day('fair'), '2027-02-11' => $day('good')])));
        // Powder one evening and Fair the next, round Good: neither lasted.
        $this->assertSame(['first', '', ''], array_values($this->evenings(['2027-02-07' => $day('good'), '2027-02-08' => $day('powder'), '2027-02-09' => $day('fair')])));
        // Down a step a day adds up.
        $this->assertSame(['first', '', 'change peak 2027-02-14 powder>fair'], array_values($this->evenings(['2027-02-07' => $day('powder'), '2027-02-08' => $day('good'), '2027-02-09' => $day('fair')])));
    }

    public function testAGapIsNotAChange()
    {
        $two = fn ($peak, $ridge) => array_filter(['peak' => $peak ? ['2027-02-14' => $peak] : [], 'ridge' => $ridge ? ['2027-02-14' => $ridge] : []], fn ($r) => $r !== null);
        // Peak's forecast is missing for two evenings, then comes back as it was; then everything's is; then Peak's really changed.
        $this->assertSame(['first', '', '', '', null, 'change peak 2027-02-14 good>poor'],
            array_values($this->evenings(['2027-02-07' => $two('good', 'fair'), '2027-02-08' => $two(null, 'fair'), '2027-02-09' => $two(null, 'fair'), '2027-02-10' => $two('good', 'fair'), '2027-02-11' => $two(null, null), '2027-02-12' => $two('poor', 'fair')])));
        // Nothing to go on isn't remembered as looked at: an hour later it is there.
        $this->assertNull(TripWatch::next([], ['peak' => []], ['peak'], '2027-02-07', self::FROM, self::TO));
        $this->assertSame('first', TripWatch::next([], ['peak' => ['2027-02-14' => 'good']], ['peak'], '2027-02-07', self::FROM, self::TO)['kind']);
        // A rating for a day outside the trip is nothing to go on either.
        $this->assertNull(TripWatch::next([], ['peak' => ['2027-02-13' => 'good']], ['peak'], '2027-02-07', self::FROM, self::TO));
        // Told Good, a gap the evening in between, Fair before and after it: that lasted.
        $this->assertSame(['first', '', '', 'change peak 2027-02-14 good>fair'],
            array_values($this->evenings(['2027-02-07' => $two('good', 'fair'), '2027-02-08' => $two('fair', 'fair'), '2027-02-09' => $two(null, 'fair'), '2027-02-10' => $two('fair', 'fair')])));
    }

    public function testADayIsHeldAgainstItsFirstRating()
    {
        // Monday's first rating comes a day after the first look, which couldn't say: no email. Then it falls: an email.
        $this->assertSame(['first', '', 'change peak 2027-02-15 good>poor'], array_values($this->evenings([
            '2027-02-07' => ['peak' => ['2027-02-14' => 'good']],
            '2027-02-08' => ['peak' => ['2027-02-14' => 'good', '2027-02-15' => 'good']],
            '2027-02-09' => ['peak' => ['2027-02-14' => 'good', '2027-02-15' => 'poor']],
        ])));
    }

    public function testConfirmedLate()
    {
        $good = ['peak' => ['2027-02-14' => 'good']];
        $this->assertSame(['first', 'last'], array_values($this->evenings(['2027-02-12' => $good, '2027-02-13' => $good])));
        $this->assertSame(['last'], array_values($this->evenings(['2027-02-13' => $good])), 'The evening before: one email is enough');
    }

    public function testNearATownANewBestIsNews()
    {
        $r = fn ($a, $b, $c) => ['a' => ['2027-02-14' => $a], 'b' => ['2027-02-14' => $b], 'c' => ['2027-02-14' => $c]];
        $days = ['2027-02-07' => $r('good', 'fair', 'poor'), '2027-02-08' => $r('good', 'fair', 'fair'), '2027-02-09' => $r('good', 'fair', 'good'), '2027-02-10' => $r('fair', 'fair', 'powder'), '2027-02-11' => $r('fair', 'fair', 'powder')];
        $shown = ['2027-02-07' => ['a', 'b'], '2027-02-08' => ['a', 'c'], '2027-02-09' => ['a', 'c'], '2027-02-10' => ['c', 'a'], '2027-02-11' => ['c', 'a']];
        // C comes into the list without being better than A: nothing. Then it's Powder when A is only Fair: news at once.
        $this->assertSame(['first', '', '', 'change c 2027-02-14 new>powder', ''], array_values($this->evenings($days, self::FROM, self::TO, $shown)));
    }

    public function testTheBestNearATown()
    {
        $row = fn ($name, ...$days) => ['name' => $name, 'days' => array_combine(['2027-02-14', '2027-02-15'], $days)];
        $d = fn ($rating, $new = 0.0, $check = false) => [$rating, TripWatch::SCORES[$rating], false, $check, $new];
        $ratings = ['near' => $row('Near', $d('fair'), $d('fair')), 'snowy' => $row('Snowy', $d('fair', 4.0), $d('fair')), 'best' => $row('Best', $d('good'), $d('fair')), 'maybe' => $row('Maybe', $d('powder', 9.0, true), $d('poor')),
            'shut' => $row('Shut', $d('closed'), $d('closed')), 'far' => $row('Far', $d('powder'), $d('powder'))];
        $miles = ['near' => 10, 'snowy' => 50, 'best' => 90, 'maybe' => 20, 'shut' => 5, 'unrated' => 1];
        $dates = ['2027-02-14', '2027-02-15'];
        $this->assertSame(['best', 'snowy', 'near', 'maybe'], TripWatch::best($ratings, $miles, $dates));
        $this->assertSame(['snowy', 'near'], TripWatch::best($ratings, $miles, $dates, ['best' => ['2027-02-14', '2027-02-15']], 2), 'Blacked-out days count for nothing');
        $this->assertSame([], TripWatch::best($ratings, $miles, ['2027-03-01']));
    }
}
