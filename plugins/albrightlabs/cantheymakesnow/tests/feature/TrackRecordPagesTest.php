<?php

use AlbrightLabs\CanTheyMakeSnow\Classes\DayVotes;
use AlbrightLabs\CanTheyMakeSnow\Classes\ResortHistory;
use AlbrightLabs\CanTheyMakeSnow\Classes\SeasonHistory;
use AlbrightLabs\CanTheyMakeSnow\Classes\SnowmakingFacts;
use AlbrightLabs\CanTheyMakeSnow\Classes\TrackRecord;
use AlbrightLabs\CanTheyMakeSnow\Console\LogVerdicts;
use AlbrightLabs\CanTheyMakeSnow\Models\Resort;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/SiteTestCase.php';

/** How we did (what the logs hand to TrackRecord, the page, the lines on resort pages) and "Were you there?" (DayVotes). */
class TrackRecordPagesTest extends SiteTestCase
{
    const BROWSER = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 Safari/604.1';

    public function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** What we said about a day, $ahead days before it. */
    protected function said(Resort $r, string $date, int $ahead, array $over = []): void
    {
        DB::table(ResortHistory::SNAPSHOTS)->insert($over + ['resort_id' => $r->id, 'issued_on' => Carbon::parse($date)->subDays($ahead)->toDateString(), 'target_date' => $date,
            'sm_hours' => 10, 'snow_in' => 2.0, 'hours_covered' => 24, 'created_at' => now()]);
    }

    protected function ended(Resort $r, string $date, array $over = []): void
    {
        DB::table(SeasonHistory::DAYS_TABLE)->insert($over + ['resort_id' => $r->id, 'date' => $date, 'sm_hours' => 12, 'snow_in' => 1.5, 'hours_logged' => 24]);
    }

    protected function morning(Resort $r, string $date, array $over = []): void
    {
        DB::table(LogVerdicts::TABLE)->insert($over + ['resort_id' => $r->id, 'date' => $date, 'rating' => 'good', 'kinds' => 'snow']);
    }

    protected function cases(array &$left = []): array
    {
        return iterator_to_array(TrackRecord::cases(Resort::isEnabled()->orderBy('id')->pluck('id')->all(), '2026-11-01', $left), false);
    }

    public function testWhatCanBeComparedAndWhatIsLeftOut()
    {
        $peak = $this->resort('test-peak');
        $peak->newQuery()->whereKey($peak->id)->update(['time_zone' => 'America/New_York']);
        foreach ([1, 2, 3] as $a) { $this->said($peak, '2026-12-20', $a, ['snow_in' => $a, 'sm_hours' => 10 + $a]); }
        $this->said($peak, '2026-12-20', 4);                       // four days ahead: not ours to show
        $this->said($peak, '2026-12-20', 0, ['snow_in' => 9]);     // and the day itself isn't ahead
        $this->ended($peak, '2026-12-20');
        $left = [];
        $case = $this->cases($left);
        $this->assertCount(1, $case);
        $this->assertSame(['resort' => $peak->id, 'date' => '2026-12-20', 'us' => true, 'snow' => [1 => 1.0, 2 => 2.0, 3 => 3.0, 'last' => 1.5], 'making' => [1 => 11, 2 => 12, 3 => 13, 'last' => 12], 'rating' => null],
            array_replace($case[0], ['snow' => $this->sorted($case[0]['snow']), 'making' => $this->sorted($case[0]['making'])]));
        $this->assertSame(['part' => 0, 'missing' => 0, 'noSnow' => 0, 'formula' => 0, 'natural' => 0], $left);

        // Only partly logged, or a forecast that stops during the day: neither total is the day's.
        foreach ([1, 2, 3] as $a) { $this->said($peak, '2026-12-22', $a); $this->said($peak, '2026-12-23', $a, ['hours_covered' => $a === 3 ? 15 : 24]); }
        $this->ended($peak, '2026-12-22', ['hours_logged' => 19]);
        $this->ended($peak, '2026-12-23');
        // No snow amount three days out: its snowmaking hours still count.
        foreach ([1, 2, 3] as $a) { $this->said($peak, '2026-12-24', $a, $a === 3 ? ['snow_in' => null] : []); }
        $this->ended($peak, '2026-12-24');
        // An hour logged from the backup forecast has no snow amount (11 PM there on the 25th is the 26th in UTC).
        foreach ([1, 2, 3] as $a) { $this->said($peak, '2026-12-25', $a); }
        $this->ended($peak, '2026-12-25');
        DB::table(SeasonHistory::TABLE)->insert(['resort_id' => $peak->id, 'hour' => '2026-12-26 04:00:00', 'base_wet_bulb' => -5, 'snow_in' => null]);
        // Forecast before the wet-bulb formula changed: the snow counts, the snowmaking hours don't.
        foreach ([1, 2, 3] as $a) { $this->said($peak, '2026-12-10', $a); }
        $this->ended($peak, '2026-12-10');
        // Still to come.
        foreach ([1, 2, 3] as $a) { $this->said($peak, '2026-12-30', $a); }
        $cases = array_column($this->cases($left), null, 'date');
        $this->assertEqualsCanonicalizing(['2026-12-10', '2026-12-20', '2026-12-24', '2026-12-25'], array_keys($cases));
        $this->assertSame([null, null, null], [$cases['2026-12-24']['snow'], $cases['2026-12-25']['snow'], $cases['2026-12-10']['making']]);
        $this->assertSame([2, 2, 1], [$left['part'], $left['noSnow'], $left['formula']]);
    }

    protected function sorted(array $pair): array
    {
        uksort($pair, fn ($a, $b) => strcmp((string) $a, (string) $b));
        return $pair;
    }

    public function testAResortAddedPartWayAndOneWithNoSnowGuns()
    {
        // Joined the day before: no forecast two and three days ahead, so it can't be in one line and not the others.
        $new = $this->resort('new-peak');
        $this->said($new, '2026-12-20', 1);
        $this->ended($new, '2026-12-20');
        $left = [];
        $this->assertSame([], $this->cases($left));
        $this->assertSame(1, $left['missing']);
        // No snow guns: we always say 0 hours there, and the log counts the cold ones.
        $natural = Resort::isEnabled()->whereIn('slug', SnowmakingFacts::naturalSlugs())->firstOrFail();
        foreach ([1, 2, 3] as $a) { $this->said($natural, '2026-12-20', $a, ['sm_hours' => 0]); }
        $this->ended($natural, '2026-12-20', ['sm_hours' => 20]);
        $cases = $this->cases($left);
        $this->assertCount(1, $cases);
        $this->assertNull($cases[0]['making']);
        $this->assertNotNull($cases[0]['snow']);
    }

    public function testRatingsNeedAMorningRatingAndOneOnEachDayBefore()
    {
        $peak = $this->resort('test-peak');
        $rate = function (string $date, array $ahead, ?array $morning) use ($peak) {
            foreach ($ahead as $a => $rating) { $this->said($peak, $date, $a, ['rating' => $rating]); }
            if ($morning) { $this->morning($peak, $date, $morning); }
        };
        $rate('2027-01-10', [1 => 'good', 2 => 'fair', 3 => 'fair'], ['rating' => 'powder']);
        $rate('2027-01-11', [1 => 'good', 2 => 'good', 3 => null], ['rating' => 'good']);       // from before ratings were kept
        $rate('2027-01-12', [1 => 'closed', 2 => 'closed', 3 => 'good'], ['rating' => 'good']);
        $rate('2027-01-13', [1 => 'good', 2 => 'good', 3 => 'good'], ['rating' => 'closed']);
        $rate('2027-01-14', [1 => 'good', 2 => 'good', 3 => 'good'], ['rating' => 'good', 'kinds' => 'unopened,snow']); // it may not have been open
        $rate('2027-01-15', [1 => 'good', 2 => 'good', 3 => 'good'], null);
        $cases = $this->cases();
        $this->assertSame(['2027-01-10'], array_column($cases, 'date'));
        $this->assertSame([1 => 'good', 2 => 'fair', 3 => 'fair', 'last' => 'powder'], $this->sorted($cases[0]['rating']));
    }

    /** Six days at 10 resorts, warned of wind on every one; $over by what to change. */
    protected function windyWeek(): void
    {
        foreach (range(1, 10) as $i) {
            $r = $this->resort("peak-{$i}", -72 - $i / 10);
            foreach (range(25, 31) as $d) {
                $this->morning($r, "2026-12-{$d}", ['kinds' => $d % 2 ? 'wind' : 'snow', 'lifts_total' => 10, 'lifts_open_11' => 8, 'holds_11' => $d === 25 ? 1 : 0, 'lifts_open_14' => 8, 'holds_14' => 0]);
            }
        }
    }

    public function testTheCommandKeepsTheDaysFiguresAndPrintsItsWorkings()
    {
        Carbon::setTestNow('2027-01-02 11:00:00');
        $this->windyWeek();
        $run = function (array $options = []) {
            $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('ctms:track-record', $options));
            return \Illuminate\Support\Facades\Artisan::output();
        };
        $this->assertStringContainsString('Nothing kept', $run(['--dry' => true]));
        $this->assertNull(TrackRecord::latest());
        // Warned on four days, and not on three: too few different days for either.
        $out = $run();
        $this->assertStringContainsString('Kept How we did for 2027-01-02', $out);
        $this->assertMatchesRegularExpression('/We warned: a lift was on hold\s*\|\s*10\s*\|\s*30\s*\|\s*40\s*\|\s*too few\s*\|\s*4 /', $out);
        $this->assertSame([40, null, 30], [TrackRecord::latest()['wind']['warned']['of'], TrackRecord::latest()['wind']['warned']['pct'], TrackRecord::latest()['wind']['calm']['of']]);
        $this->assertStringContainsString('we did not warn): none.', $out);
        // Again the same day: one row, the newest figures. A report that always shows a hold is named, with what it would change.
        $odd = $this->resort('always-on-hold');
        foreach (range(25, 31) as $d) { $this->morning($odd, "2026-12-{$d}", ['kinds' => $d > 29 ? 'wind' : 'snow', 'lifts_total' => 4, 'lifts_open_11' => 2, 'holds_11' => 1]); }
        $out = $run();
        $this->assertStringContainsString('always-on-hold (5 of 5)', $out);
        $this->assertStringContainsString('With them in: warned 12 of 42, not warned 5 of 35, on hold and warned 12 of 17.', preg_replace('/ \(\d+%\)/', '', $out));
        $this->assertSame(1, DB::table(TrackRecord::TABLE)->count());
        $this->assertSame([10, 40, 0], [TrackRecord::latest()['wind']['warned']['hits'], TrackRecord::latest()['wind']['warned']['of'], TrackRecord::latest()['wind']['calm']['hits']]);
        $events = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events());
        $this->assertCount(1, $events->filter(fn ($e) => str_contains((string) $e->command, 'ctms:track-record')));
    }

    public function testThePageBeforeAnythingIsWorkedOutAndWithTooLittle()
    {
        $html = $this->get('/how-we-did')->assertStatus(200)->getContent();
        $this->assertStringContainsString('name="robots" content="noindex"', $html);
        $this->assertStringContainsString('Not enough to say yet', $html);
        $this->assertStringNotContainsString('class="record__pct"', $html);
        $this->windyWeek();
        TrackRecord::keep(Carbon::parse('2027-01-02 11:00'));
        $html = $this->get('/how-we-did')->assertStatus(200)->getContent();
        $this->assertStringNotContainsString('id="wind"', $html, 'seven days, but four with a warning');
    }

    public function testEachPartShowsOnceThereIsEnough()
    {
        $figure = fn ($hits, $of, $pct) => ['hits' => $hits, 'misses' => $of - $hits, 'of' => $of, 'days' => 9, 'resorts' => 40, 'pct' => $pct, 'busiest' => ['2026-12-29', 54]];
        $none = ['hits' => 1, 'misses' => 1, 'of' => 2, 'days' => 1, 'resorts' => 2, 'pct' => null, 'busiest' => null];
        $span = ['ready' => true, 'from' => '2026-12-25', 'to' => '2027-01-02', 'days' => 9, 'resorts' => 110];
        $three = fn ($a, $b, $c) => [1 => $a, 2 => $b, 3 => $c];
        $data = ['on' => '2027-01-03', 'left' => [],
            'wind' => $span + ['warned' => $figure(49, 187, 26), 'calm' => $figure(34, 685, 5), 'holds' => $none, 'idle' => 61, 'showed' => 31],
            'snow' => ['ready' => false] + $span + ['said' => $three($none, $none, $none), 'fell' => $three($none, $none, $none), 'big' => $three($none, $none, $none), 'cases' => 2, 'us' => 1],
            'making' => ['ready' => false] + $span + ['mixed' => $three($none, $none, $none), 'all' => $three($none, $none, $none)],
            'ratings' => ['ready' => false] + $span + ['same' => $three($none, $none, $none), 'up' => $three(0, 0, 0), 'down' => $three(0, 0, 0)],
            'skiers' => ['ready' => false] + $span + ['good' => $none, 'fair' => $none, 'poor' => $none]];
        $show = function (array $data) {
            DB::table(TrackRecord::TABLE)->updateOrInsert(['date' => '2027-01-03'], ['data' => json_encode($data)]);
            $html = $this->get('/how-we-did')->assertStatus(200)->getContent();
            return preg_replace('/\s+/', ' ', explode('<footer', explode('<main', $html)[1])[0]);
        };
        $html = $show($data);
        $this->assertStringContainsString('a lift was on hold that day 26% of the time. When we didn’t, 5%.', $html);
        $this->assertStringContainsString('49 of 187 had a lift on hold. 138 had none.', $html);
        $this->assertStringContainsString('9 different days at 110 resorts', $html);
        $this->assertStringContainsString('That’s a short time', $html);
        $this->assertStringContainsString('makes up 54 of the 187', $html, 'a quarter of the cases from one day is said');
        $this->assertStringNotContainsString('had we warned?', $html, 'too few days with a hold for a share');
        $this->assertStringNotContainsString('leave it out', $html, 'no odd lift report to speak of');
        $odd = $data;
        $odd['wind'] += ['odd' => [['resort' => 1, 'held' => 5, 'of' => 5]], 'withOdd' => ['warned' => $figure(51, 189, 27), 'calm' => $figure(39, 690, 6), 'holds' => $none]];
        $this->assertStringContainsString('The word seems to mean something else there, so we leave it out. With it in, the two figures would be 27% and 6%.', $show($odd));
        foreach (['snow', 'making', 'ratings', 'skiers'] as $part) { $this->assertStringNotContainsString("id=\"{$part}\"", $html); }
        $this->assertStringContainsString('We’ve kept each day’s ratings since January 2, 2027.', $html);

        // The rest, as each has enough: nothing to switch on.
        $data['ratings'] = $span + ['same' => $three($figure(80, 100, 80), $figure(70, 100, 70), $figure(61, 100, 61)), 'up' => $three(9, 14, 20), 'down' => $three(11, 16, 19)];
        $data['skiers'] = $span + ['good' => $figure(39, 50, 78), 'fair' => $none, 'poor' => $none];
        $data['snow'] = $span + ['said' => $three($figure(526, 655, 80), $figure(329, 406, 81), $none), 'fell' => $three($figure(526, 615, 86), $figure(329, 394, 84), $none), 'big' => $three($none, $none, $none), 'cases' => 2288, 'us' => 900];
        $data['making'] = $span + ['mixed' => $three($figure(588, 841, 70), $figure(345, 560, 62), $none), 'all' => $three($figure(1998, 2280, 88), $figure(1330, 1585, 84), $none)];
        $html = $show($data);
        $this->assertStringContainsString('given three days ahead was the same on the morning itself 61% of the time', $html);
        $this->assertStringContainsString('39 moved: 20 up, 19 down.', $html);
        $this->assertStringContainsString('78% of the skiers who answered called it Great or Good', $html);
        $this->assertStringContainsString('526 of 655 still had it at the end. 129 didn’t.', $html);
        $this->assertStringContainsString('not against a ruler', $html);
        $this->assertStringContainsString('it’s 88% (1,998 of 2,280)', $html);
        $this->assertStringNotContainsString('a big day', $html);
        $this->assertStringNotContainsString('id="waiting"', $html);
        $this->assertSame(substr_count($html, 'class="record__row"'), substr_count($html, 'class="record__counts"'), 'every share has its counts');
        foreach (['accura', '—', '!'] as $word) { $this->assertStringNotContainsStringIgnoringCase($word, strip_tags($html)); }
        $this->assertStringNotContainsString('noindex', $this->get('/how-we-did')->getContent());
        $this->assertStringContainsString('/how-we-did', $this->get('/sitemap.xml')->getContent());
    }

    /** test-peak on Friday January 8, 2027, rated Good and open that day and the day before. */
    protected function friday(string $time): Resort
    {
        Carbon::setTestNow(Carbon::parse("2027-01-08 {$time}", 'America/New_York')->utc());
        $peak = Resort::where('slug', 'test-peak')->first() ?: $this->resort('test-peak');
        $peak->newQuery()->whereKey($peak->id)->update(['time_zone' => 'America/New_York']);
        DB::table(LogVerdicts::TABLE)->where('resort_id', $peak->id)->delete();
        $this->morning($peak, '2027-01-07');
        $this->morning($peak, '2027-01-08');
        return $peak;
    }

    protected function vote(array $over = [], array $headers = [])
    {
        return $this->post('/data/went.json', $over + ['resort' => 'test-peak', 'date' => '2027-01-08', 'answer' => 'good'], $headers + ['X-Requested-With' => 'XMLHttpRequest', 'User-Agent' => self::BROWSER]);
    }

    public function testAnAnswerIsKeptWithNothingAboutWhoGaveIt()
    {
        $peak = $this->friday('14:05');
        $this->vote()->assertStatus(200)->assertExactJson(['ok' => true, 'said' => null]);
        $row = (array) DB::table(DayVotes::TABLE)->first();
        $this->assertSame(['id', 'resort_id', 'date', 'answer', 'created_at'], array_keys($row));
        $this->assertSame([$peak->id, '2027-01-08', 'good'], [(int) $row['resort_id'], substr($row['date'], 0, 10), $row['answer']]);
        // From five on, what everyone said comes back.
        DB::table(DayVotes::TABLE)->insert(array_fill(0, 3, ['resort_id' => $peak->id, 'date' => '2027-01-08', 'answer' => 'good']));
        $this->vote(['answer' => 'great'])->assertJsonPath('said', '5 skiers said Friday, January 8 was mostly Good (1 Great, 4 Good).');
    }

    public function testAnswersThatCantBeRightAreRefused()
    {
        $peak = $this->friday('13:59');
        $refused = fn (array $over, int $status = 422, array $headers = []) => $this->assertSame([$status, 0], [$this->vote($over, $headers)->getStatusCode(), DB::table(DayVotes::TABLE)->count()], json_encode([$over, $headers]));
        $limits = app(\Illuminate\Cache\RateLimiter::class);
        $fresh = fn () => $limits->clear('ctms:vote:127.0.0.1');
        $refused([]);                               // not 2 PM yet
        $refused(['date' => '2027-01-06']);         // the day before yesterday
        $this->friday('14:00');
        $refused(['date' => '2027-01-09']);
        foreach ([['date' => 'yesterday'], ['date' => ['2027-01-08']], ['answer' => 'awful'], ['answer' => ['good']], ['answer' => '']] as $over) { $fresh(); $refused($over); }
        $fresh();
        $refused(['resort' => 'nowhere'], 404);
        $refused(['resort' => ['test-peak']], 404);
        $peak->newQuery()->whereKey($peak->id)->update(['is_enabled' => false]);
        $refused([], 404);
        $peak->newQuery()->whereKey($peak->id)->update(['is_enabled' => true]);
        $fresh();
        // Crawlers, and forms on other sites (which can't send our header).
        $refused([], 403, ['User-Agent' => 'Googlebot/2.1']);
        $refused([], 403, ['X-Requested-With' => '']);
        // A closed day, by our rating or by its lift report, and a day it wasn't rated.
        $set = fn (array $to) => DB::table(LogVerdicts::TABLE)->where('date', '2027-01-08')->update($to);
        $set(['rating' => 'closed', 'kinds' => 'day']);
        $refused([]);
        $set(['rating' => 'good', 'kinds' => 'snow', 'lifts_total' => 5, 'lifts_open_11' => 0]);
        $refused([]);
        DB::table(LogVerdicts::TABLE)->where('date', '2027-01-08')->delete();
        $refused([]);
        $fresh();
        $this->assertSame(200, $this->vote(['date' => '2027-01-07'])->getStatusCode(), 'yesterday is still open');
        // And over at midnight there.
        DB::table(DayVotes::TABLE)->delete();
        $this->friday('23:59');
        Carbon::setTestNow(Carbon::now()->addMinutes(2));
        $refused(['date' => '2027-01-07']);
        $this->get('/data/went.json')->assertStatus(404);
    }

    public function testOnePersonCantMakeUpALine()
    {
        $this->friday('14:01');
        $later = fn (int $minutes) => Carbon::setTestNow(Carbon::now()->addMinutes($minutes));
        foreach ([200, 200, 200] as $status) { $this->assertSame($status, $this->vote()->getStatusCode()); $later(2); }
        $this->vote()->assertStatus(429)->assertExactJson(['error' => 'rate_limited']);
        // Nor by coming back, for as long as that day is asked about (11:59 PM the next day).
        Carbon::setTestNow(Carbon::parse('2027-01-09 23:59', 'America/New_York')->utc());
        $this->vote()->assertStatus(429);
        $this->assertSame(3, DB::table(DayVotes::TABLE)->count());
        $this->assertLessThan(DayVotes::MIN_SHOWN, \AlbrightLabs\CanTheyMakeSnow\Classes\Throttle::SAME_DAY);
        // Another connection still can, and the limit never writes an address beside a resort.
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9']);
        $this->vote()->assertStatus(200);
        $this->withServerVariables([]);
        $store = \Illuminate\Support\Facades\Cache::getStore();
        $keys = array_keys((fn () => $this->storage)->call($store));
        $this->assertNotEmpty(preg_grep('/ctms:vote:same:[0-9a-f]{64}/', $keys));
        $this->assertSame([], array_values(preg_grep('/ctms:vote.*(test-peak|2027-01-0)/', $keys)));
    }

    public function testThirtyAnswersADayFromOneConnection()
    {
        $this->friday('14:01');
        foreach (range(1, 12) as $i) { $this->morning($this->resort("peak-{$i}", -72 - $i / 10), '2027-01-08'); }
        $kept = 0;
        foreach (range(1, 12) as $i) {
            foreach (range(1, 3) as $_) { $kept += $this->vote(['resort' => "peak-{$i}"])->getStatusCode() === 200 ? 1 : 0; }
            Carbon::setTestNow(Carbon::now()->addMinutes(2));
        }
        $this->assertSame([30, 30], [$kept, DB::table(DayVotes::TABLE)->count()]);
    }

    public function testTheResortPageAsksByTimesNotWords()
    {
        $at = fn (string $time) => Carbon::parse($time, 'America/New_York')->timestamp;
        $peak = $this->friday('10:30');
        $box = function () {
            $html = $this->get('/resorts/test-peak')->assertStatus(200)->getContent();
            return preg_match('#<section class="went".*?</section>#s', $html, $m) ? $m[0] : null;
        };
        $html = $box();
        preg_match('/data-days="([^"]+)"/', $html, $m);
        // In the morning already: a copy of the page kept for hours still asks from 2 PM.
        $this->assertSame([
            ['date' => '2027-01-07', 'from' => $at('2027-01-07 14:00'), 'turn' => $at('2027-01-08 00:00'), 'to' => $at('2027-01-09 00:00')],
            ['date' => '2027-01-08', 'from' => $at('2027-01-08 14:00'), 'turn' => $at('2027-01-09 00:00'), 'to' => $at('2027-01-10 00:00')],
        ], json_decode(html_entity_decode($m[1]), true));
        $this->assertMatchesRegularExpression('/<section class="went"[^>]* hidden>/', $html, 'hidden until the browser has picked a day');
        $this->assertDoesNotMatchRegularExpression('/today|yesterday/i', strip_tags($html));
        // An evening hill is asked about in the evening.
        DB::table(LogVerdicts::TABLE)->where('date', '2027-01-08')->update(['kinds' => 'evening,snow']);
        $this->assertSame($at('2027-01-08 19:00'), DayVotes::days($peak->id, 'America/New_York')[1]['from']);
        // Nothing rated, nothing said: no card at all.
        DB::table(LogVerdicts::TABLE)->delete();
        $this->assertNull($box());
        // Five answers, and five windy days with a lift report, each have a line.
        DB::table(DayVotes::TABLE)->insert(array_fill(0, 5, ['resort_id' => $peak->id, 'date' => '2027-01-07', 'answer' => 'ok']));
        foreach (range(1, 5) as $d) { $this->morning($peak, "2027-01-0{$d}", ['kinds' => 'wind', 'lifts_total' => 9, 'lifts_open_11' => 5, 'holds_11' => $d < 3 ? 2 : 0]); }
        $html = $box();
        $this->assertStringContainsString('5 skiers said Thursday, January 7 was OK.', $html);
        $this->assertStringContainsString('Since January 1 we’ve warned of wind here on 5 days with a lift report. A lift was on hold on 2 of them.', $html);
        $this->assertDoesNotMatchRegularExpression('/<section class="went"[^>]* hidden>/', $html);
        // Answers about last week aren't news.
        DB::table(DayVotes::TABLE)->update(['date' => '2027-01-04']);
        $this->assertNull(DayVotes::said($peak->id, 'America/New_York'));
    }

    public function testTheResortPageSaysWhatMovedSinceYesterday()
    {
        $peak = $this->friday('10:30');
        $moved = fn () => preg_match('#<p class="verdict__moved">(.*?)</p>#s', $this->get('/resorts/test-peak')->assertStatus(200)->getContent(), $m) ? $m[1] : null;
        $this->assertNull($moved(), 'no forecast kept yesterday');
        // Today's own snapshots, just made, say what the ratings are.
        $now = DB::table(ResortHistory::SNAPSHOTS)->where('resort_id', $peak->id)->where('issued_on', '2027-01-08')->whereNotNull('rating')->orderBy('target_date')->pluck('rating', 'target_date')->all();
        [$date, $rating] = [substr(array_key_first($now), 0, 10), reset($now)];
        $was = $rating === 'good' ? 'poor' : 'good';
        $keep = fn (string $issued, ?string $r) => DB::table(ResortHistory::SNAPSHOTS)->updateOrInsert(['resort_id' => $peak->id, 'issued_on' => $issued, 'target_date' => $date], ['rating' => $r]);
        $keep('2027-01-06', $was);
        $this->assertNull($moved(), 'the day before yesterday is not yesterday');
        $keep('2027-01-07', null);
        $this->assertNull($moved(), 'kept before ratings were');
        $keep('2027-01-07', $rating);
        $this->assertNull($moved(), 'nothing moved');
        $keep('2027-01-07', $was);
        $this->assertStringContainsString('in yesterday’s first forecast', (string) $moved());
    }
}
