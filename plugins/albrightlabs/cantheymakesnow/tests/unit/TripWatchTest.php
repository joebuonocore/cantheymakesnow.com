<?php

use Carbon\Carbon;
use PHPUnit\Framework\TestCase;
use AlbrightLabs\CanTheyMakeSnow\Classes\TripWatch;

/** When to write about a trip, and what counts as news (TripWatch's rule). */
class TripWatchTest extends TestCase
{
    const FROM = '2027-02-14';
    const TO = '2027-02-17';

    /** What a trip's owner gets, evening by evening, when every rating comes on time and stays: ["2027-02-06 first", ...]. */
    private function steady(string $from, string $to, ?string $confirmed = null, callable|string $rating = 'good'): array
    {
        $state = [];
        $out = [];
        for ($today = $confirmed ?? TripWatch::shift($from, -10); $today <= TripWatch::shift($to, 1); $today = TripWatch::shift($today, 1)) {
            $days = array_filter(TripWatch::dates($from, $to), fn ($d) => $d > $today && $d <= TripWatch::shift($today, 7));
            $ratings = ['peak' => array_combine($days, array_map(fn ($d) => is_string($rating) ? $rating : $rating($d, $today), $days))];
            $step = TripWatch::next($state, $ratings, ['peak'], $today, $from, $to);
            $state = $step['state'] ?? $state;
            if ($step['kind'] ?? null) {
                $out[] = substr($today, 5) . ' ' . $step['kind'] . ($step['changes'] ? ' ' . count($step['changes']) : '');
            }
        }
        return $out;
    }

    public function testOneMoreWhenTheWholeTripIsInSight()
    {
        $this->assertSame(['02-06 first', '02-12 last'], $this->steady('2027-02-13', '2027-02-13'), 'One day: the first look has it all');
        $this->assertSame(['02-06 first', '02-07 whole', '02-12 last'], $this->steady('2027-02-13', '2027-02-14'));
        $this->assertSame(['02-06 first', '02-08 whole', '02-12 last'], $this->steady('2027-02-13', '2027-02-15'));
        $this->assertSame(['02-06 first', '02-11 whole', '02-12 last'], $this->steady('2027-02-13', '2027-02-18'), 'Six days: the evening before the last word');
        $this->assertSame(['02-06 first', '02-12 last'], $this->steady('2027-02-13', '2027-02-19'), 'Seven: the last word has the last day');
        $this->assertSame(['02-06 first', '02-12 last'], $this->steady('2027-02-13', '2027-02-22'), 'Ten: its last days come once it has begun');
        // Confirmed once it's all there, or with a day still to come.
        $this->assertSame(['02-09 first', '02-12 last'], $this->steady('2027-02-13', '2027-02-15', '2027-02-09'));
        $this->assertSame(['02-10 first', '02-11 whole', '02-12 last'], $this->steady('2027-02-13', '2027-02-18', '2027-02-10'));
        // The evening the last day comes, another day falls: one email, with both. A change after that is a change.
        $this->assertSame(['02-06 first', '02-08 whole 1', '02-12 last'], $this->steady('2027-02-13', '2027-02-15', null, fn ($d, $today) => $d === '2027-02-13' && $today >= '2027-02-08' ? 'poor' : 'good'));
        $this->assertSame(['02-06 first', '02-08 whole', '02-10 change 1', '02-12 last'], $this->steady('2027-02-13', '2027-02-15', null, fn ($d, $today) => $d === '2027-02-15' && $today >= '2027-02-10' ? 'poor' : 'good'));
        // What the page promises is the same.
        $this->assertSame([null, '2027-02-07', '2027-02-11', null, null], array_map(fn ($to) => TripWatch::wholeOn('2027-02-13', $to, '2027-02-06'), ['2027-02-13', '2027-02-14', '2027-02-18', '2027-02-19', '2027-02-22']));
        // Two days, the second's rating late: with the last word the next evening, it isn't needed.
        $late = fn ($today, $state) => TripWatch::next($state, ['peak' => ['2027-02-13' => 'good'] + ($today >= '2027-02-11' ? ['2027-02-14' => 'good'] : [])], ['peak'], $today, '2027-02-13', '2027-02-14');
        $state = $late('2027-02-10', [])['state'];
        $this->assertNull($late('2027-02-11', $state)['kind']);
        // One of two resorts has no forecast that evening: it isn't every day yet.
        $two = TripWatch::next([], ['a' => ['2027-02-13' => 'good'], 'b' => ['2027-02-13' => 'good']], ['a', 'b'], '2027-02-06', '2027-02-13', '2027-02-14');
        $gap = TripWatch::next($two['state'], ['a' => ['2027-02-13' => 'good', '2027-02-14' => 'good'], 'b' => []], ['a', 'b'], '2027-02-07', '2027-02-13', '2027-02-14');
        $this->assertNull($gap['kind']);
        $this->assertSame('whole', TripWatch::next($gap['state'], array_fill_keys(['a', 'b'], ['2027-02-13' => 'good', '2027-02-14' => 'good']), ['a', 'b'], '2027-02-08', '2027-02-13', '2027-02-14')['kind']);
    }

    public function testADayTheirPassDoesntCoverIsNeverTheReason()
    {
        $ask = fn (array $now, bool $passOnly) => TripWatch::next(
            ['stage' => 'first', 'whole' => true, 'sent' => '2027-02-07', 'checked' => '2027-02-07', 'base' => ['peak' => ['2027-02-14' => 'good', '2027-02-15' => 'good']], 'seen' => []],
            ['peak' => $now], ['peak'], '2027-02-08', self::FROM, '2027-02-15', false, ['peak' => ['2027-02-14']], $passOnly);
        $said = fn ($step) => [$step['kind'], array_map(fn ($c) => substr($c['date'], 8) . ($c['off'] ? ' off' : ''), $step['changes'])];
        // Picked: only the blacked-out day moves, then both do.
        $this->assertSame([null, ['14 off']], $said($ask(['2027-02-14' => 'poor', '2027-02-15' => 'good'], false)));
        $this->assertSame(['change', ['14 off', '15']], $said($ask(['2027-02-14' => 'poor', '2027-02-15' => 'poor'], false)));
        // Kept to their passes: that day isn't there at all.
        $this->assertSame([null, []], $said($ask(['2027-02-14' => 'poor', '2027-02-15' => 'good'], true)));
        $this->assertSame(['change', ['15']], $said($ask(['2027-02-14' => 'poor', '2027-02-15' => 'poor'], true)));
        // What wasn't written is held against what they were told, not forgotten.
        $this->assertSame('good', $ask(['2027-02-14' => 'poor', '2027-02-15' => 'good'], false)['state']['base']['peak']['2027-02-14']);
    }

    public function testWhatIsShownWhenEverythingIsClosed()
    {
        $row = fn (...$r) => ['name' => 'x', 'days' => array_combine(['2027-02-14', '2027-02-15'], array_map(fn ($x) => [$x, TripWatch::SCORES[$x], false, false, 0.0], $r))];
        $dates = ['2027-02-14', '2027-02-15'];
        $miles = ['far' => 30, 'near' => 5, 'mid' => 10];
        $closed = ['far' => $row('closed', 'closed'), 'near' => $row('closed', 'closed'), 'mid' => $row('closed', 'closed')];
        $this->assertSame(['near', 'mid', 'far'], TripWatch::shown($closed, $miles, $dates));
        // One is open on one day: that one.
        $this->assertSame(['far'], TripWatch::shown(['far' => $row('closed', 'poor')] + $closed, $miles, $dates));
        // It may only look closed: the one we said was open has no forecast, or most don't.
        $lost = array_diff_key($closed, ['mid' => 1]);
        $this->assertSame([], TripWatch::shown($lost, $miles, $dates, [], ['mid' => ['2027-02-14' => 'good']]));
        $this->assertSame(['near', 'far'], TripWatch::shown($lost, $miles, $dates, [], ['mid' => ['2027-02-14' => 'closed']]));
        $this->assertSame([], TripWatch::shown(['near' => $closed['near']], $miles, $dates));
        $this->assertSame([], TripWatch::shown([], $miles, $dates));
    }

    public function testThePromiseIsThisTripsOwn()
    {
        $say = fn (string $from, string $to, string $at) => TripWatch::promise($from, $to, Carbon::parse($at, 'America/New_York'), 'America/New_York');
        $far = '2027-01-10 12:00';
        $this->assertSame('a first look on Saturday, February 6, one if its rating changes, and a last word on Friday, February 12', $say('2027-02-13', '2027-02-13', $far));
        $this->assertSame("a first look on Saturday, February 6, one when every day has a forecast, one if a day's rating changes, and a last word on Friday, February 12", $three = $say('2027-02-13', '2027-02-15', $far));
        $this->assertSame($three, $say('2027-02-13', '2027-02-18', $far), 'Six days');
        $this->assertSame($seven = str_replace('one when every day has a forecast, ', '', $three), $say('2027-02-13', '2027-02-19', $far));
        $this->assertSame($seven, $say('2027-02-13', '2027-02-22', $far), 'Ten');
        // Signed up once it's in range, or with only the last evening left.
        $this->assertSame("a first look this evening, one if a day's rating changes, and a last word on Friday, February 12", $say('2027-02-13', '2027-02-15', '2027-02-09 12:00'));
        $this->assertSame("a first look tomorrow evening, one when every day has a forecast, one if a day's rating changes, and a last word on Friday, February 12", $say('2027-02-13', '2027-02-18', '2027-02-09 20:30'));
        $this->assertSame(['one email this evening, the last word before you go', 'one email tomorrow evening, the last word before you go'], [$say('2027-02-13', '2027-02-15', '2027-02-12 12:00'), $say('2027-02-13', '2027-02-15', '2027-02-11 20:30')]);
    }

    public function testAnEveningHillIsWaitedForButNotForever()
    {
        // B's forecast reaches a day less than A's. Three days: it's there an evening later. Six: that would be the last word's.
        foreach (['2027-02-15' => ['02-06 first', '02-09 whole', '02-12 last'], '2027-02-18' => ['02-06 first', '02-11 whole', '02-12 last']] as $to => $expect) {
            [$state, $out] = [[], []];
            for ($today = '2027-02-06'; $today < '2027-02-13'; $today = TripWatch::shift($today, 1)) {
                $reach = fn (int $n) => array_fill_keys(array_filter(TripWatch::dates('2027-02-13', $to), fn ($d) => $d <= TripWatch::shift($today, $n)), 'good');
                $step = TripWatch::next($state, ['a' => $reach(7), 'b' => $reach(6)], ['a', 'b'], $today, '2027-02-13', $to);
                $state = $step['state'];
                $step['kind'] && $out[] = substr($today, 5) . ' ' . $step['kind'];
            }
            $this->assertSame($expect, $out, $to);
        }
    }

    public function testWhenALinkStops()
    {
        $say = fn ($at, $now, $zone) => TripWatch::clockWords(Carbon::parse($at, $zone), Carbon::parse($now, $zone), $zone);
        $this->assertSame('8 PM tonight, Eastern', $say('2027-02-12 20:00', '2027-02-12 09:00', 'America/New_York'));
        $this->assertSame('8 PM tomorrow, Mountain', $say('2027-02-12 20:00', '2027-02-11 21:00', 'America/Denver'));
        $this->assertSame(['Central', 'Pacific', 'Mountain', 'Atlantic', 'Alaska', 'Eastern'], array_map(fn ($z) => explode(', ', $say('2027-02-12 20:00', '2027-02-12 09:00', $z))[1], ['America/Chicago', 'America/Vancouver', 'America/Phoenix', 'America/Halifax', 'America/Anchorage', 'America/Detroit']));
        $this->assertSame(['Tokyo time', 'Auckland time', 'Zurich time'], array_map(fn ($z) => explode(', ', $say('2027-02-12 20:00', '2027-02-12 09:00', $z))[1], ['Asia/Tokyo', 'Pacific/Auckland', 'Europe/Zurich']));
    }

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

    /** Once we write, every rating that differs from the last email is named, after the one we write for; and not again. */
    public function testWritingAnywayNamesEveryMove()
    {
        $days = fn ($a, $b) => ['peak' => ['2027-02-14' => $a, '2027-02-15' => $b]];
        $this->assertSame(['first', '', 'change peak 2027-02-15 good>poor, peak 2027-02-14 good>fair', '', ''], array_values($this->evenings([
            '2027-02-08' => $days('good', 'good'), '2027-02-09' => $days('good', 'good'), '2027-02-10' => $days('fair', 'poor'), '2027-02-11' => $days('fair', 'poor'), '2027-02-12' => $days('fair', 'poor')])));
        $this->assertSame(['first', 'whole peak 2027-02-14 good>fair'], array_values($this->evenings([
            '2027-02-07' => ['peak' => ['2027-02-14' => 'good']], '2027-02-08' => $days('fair', 'good')], '2027-02-14', '2027-02-15')));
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
        // C is never one of the two we show until it's the best there is.
        $run = function (array $evenings) {
            [$state, $out] = [[], []];
            foreach ($evenings as $i => $r) {
                $today = TripWatch::shift('2027-02-07', $i);
                $ratings = array_combine(['a', 'b', 'c'], array_map(fn ($x) => ['name' => $x, 'days' => ['2027-02-14' => [$x, TripWatch::SCORES[$x], false, false, 0]]], $r));
                $shown = TripWatch::shown($ratings, ['a' => 1, 'b' => 2, 'c' => 3], [self::FROM], [], $state['base'] ?? []);
                $shown = array_slice($shown, 0, 2);
                $step = TripWatch::next($state, array_map(fn ($x) => array_map(fn ($d) => $d[0], $x['days']), $ratings), $shown, $today, self::FROM, self::FROM, true, [], false, ['*' => TripWatch::tops($ratings, array_unique([...$shown, 'a', 'b', 'c']), [self::FROM])]);
                $state = $step['state'];
                $out[] = trim($step['kind'] . ' ' . implode(', ', array_map(fn ($c) => $c['slug'] . ' ' . ($c['was'] ?? 'new') . ">{$c['now']}", $step['changes'])));
            }
            return $out;
        };
        // As good as A: nothing. A step better: once it has lasted. Two steps: at once.
        $this->assertSame(['first', '', '', 'change c new>powder', ''], $run([['good', 'fair', 'poor'], ['good', 'fair', 'good'], ['good', 'fair', 'powder'], ['good', 'fair', 'powder'], ['good', 'fair', 'powder']]));
        $this->assertSame(['first', 'change c new>powder'], $run([['fair', 'fair', 'poor'], ['fair', 'fair', 'powder']]));
        // All closed, then one we hadn't named opens: at once, Poor or not.
        $this->assertSame(['first', 'change c new>poor'], $run([['closed', 'closed', 'closed'], ['closed', 'closed', 'poor']]));
        // The best there is falling is the named resorts' own news, and no one else's.
        $this->assertSame(['first', 'change a powder>fair'], $run([['powder', 'fair', 'fair'], ['fair', 'fair', 'fair']]));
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
        // Blacked-out days count for nothing, but the one with the best single day is always there, after the one that leads.
        $this->assertSame(['snowy', 'near', 'best'], TripWatch::best($ratings, $miles, $dates, $off = ['best' => $dates], 3));
        $this->assertSame(['snowy', 'best'], TripWatch::best($ratings, $miles, $dates, $off, 2));
        $this->assertSame([['best', '2027-02-14'], ['snowy', '2027-02-14'], ['maybe', '2027-02-14']], array_map(fn ($t) => [$t['slug'], $t['date']], [TripWatch::topDay($ratings, array_keys($miles), $dates), TripWatch::topDay($ratings, array_keys($miles), $dates, $off), TripWatch::topDay($ratings, ['maybe', 'shut'], $dates)]));
        $this->assertNull(TripWatch::topDay($ratings, ['shut', 'unrated'], $dates));
        // One Powder day among poorer ones puts a resort on the list, and first.
        $spread = ['hero' => $row('Hero', $d('powder'), $d('poor'))] + array_combine(['a', 'b', 'c', 'e'], array_map(fn ($n) => $row($n, $d('good'), $d('good')), ['a', 'b', 'c', 'e']));
        $this->assertSame(['hero', 'a', 'b', 'c'], TripWatch::best($spread, ['a' => 1, 'b' => 2, 'c' => 3, 'e' => 4, 'hero' => 90], $dates));
        $this->assertSame([], TripWatch::best($ratings, $miles, ['2027-03-01']));
    }
}
