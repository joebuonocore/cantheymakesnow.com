<?php

use PHPUnit\Framework\TestCase;
use AlbrightLabs\CanTheyMakeSnow\Classes\CompareFacts;
use AlbrightLabs\CanTheyMakeSnow\Classes\SnowBoard;

foreach (['WeatherService', 'DayVerdict', 'SnowBoard', 'ResortHub', 'LiftHours', 'SeasonFacts', 'SkiCulture', 'CompareFacts'] as $class) {
    require_once __DIR__ . "/../../classes/{$class}.php";
}

/** /compare: each day's best, the sentence that names the week's best day, and what a column says about a mountain. */
class CompareFactsTest extends TestCase
{
    const SCORES = ['powder' => 3, 'good' => 2, 'fair' => 1, 'poor' => 0, 'closed' => -1];

    /** A resort's row: its days from Friday, January 1, 2027, as "good", "good?" (may not be open), "good 3" (3″ of new snow) or null (lifts done). */
    protected function row(string $name, array $days, string $today = '2027-01-01', array $more = []): array
    {
        $daily = [];
        foreach ($days as $i => $day) {
            preg_match('/^(\w*)(\??) ?([\d.]*)$/', (string) $day, $m);
            $daily[date('Y-m-d', strtotime('2027-01-01') + $i * 86400)] = $more + ['rating' => $m[1] ?: null, 'label' => ucfirst($m[1]), 'score' => self::SCORES[$m[1]] ?? null,
                'early' => false, 'check' => $m[2] === '?', 'evening' => false, 'over' => $day === null, 'snow' => $m[3] === '' ? 0.0 : (float) $m[3], 'smHours' => 10];
        }
        return ['name' => $name, 'slug' => strtolower($name), 'today' => $today, 'fresh' => (bool) $days, 'daily' => $daily];
    }

    protected function best(array ...$rows): ?array
    {
        return CompareFacts::bestDay(SnowBoard::compareDays($rows), $rows);
    }

    protected function say(array ...$rows): string
    {
        $best = $this->best(...$rows);
        return trim(($best['lead'] ?? '') . ' ' . ($best['more'] ?? ''));
    }

    public function testEachDaysHighlightFollowsTheRatingThenTheSnow()
    {
        $marked = fn (array ...$rows) => array_column(SnowBoard::compareDays($rows), 'best');
        // Ten inches on a Poor day never beats a Fair one; then the most new snow; level ones share it; all level, or nothing better than Poor: none.
        $this->assertSame([['b'], ['a'], ['a', 'b'], [], []], $marked(
            $this->row('A', ['poor 10', 'good 3', 'good', 'fair', 'poor 5']),
            $this->row('B', ['fair', 'good 2', 'good', 'fair', 'poor']),
            $this->row('C', ['poor', 'good', 'fair', 'fair', 'closed'])
        ));
        // A trace isn't a better day (DayVerdict::rank), nor one that may not be open, and an evening only loses to a whole day.
        $this->assertSame([[]], $marked($this->row('A', ['good 0.4']), $this->row('B', ['good'])));
        $this->assertSame([['b']], $marked($this->row('A', ['powder? 9']), $this->row('B', ['fair'])));
        $this->assertSame([['b']], $marked($this->row('A', ['good'], '2027-01-01', ['evening' => true]), $this->row('B', ['good'])));
        $this->assertSame([[]], $marked($this->row('A', ['good'])), 'nothing to be better than');
    }

    public function testTheWeekIsSevenDaysFromTheFirstWithLiftsToRide()
    {
        $days = SnowBoard::compareDays([$this->row('A', [null, 'good', 'good', 'good', 'good', 'good', 'good', 'good', 'good']), $this->row('B', [null, 'fair'])]);
        $this->assertSame(['2027-01-02', '2027-01-08'], [$days[0]['date'], end($days)['date']]);
        $this->assertCount(7, $days);
        $this->assertNull($days[1]['cells']['b']);
        // Done for today at one, and still running at the other: today stays.
        $this->assertSame('2027-01-01', SnowBoard::compareDays([$this->row('A', [null, 'good']), $this->row('B', ['fair'])])[0]['date']);
        $this->assertSame([], SnowBoard::compareDays([$this->row('A', [])]));
    }

    public function testTheBestDayInASentence()
    {
        $this->assertSame('Best day: Sunday at Stowe, rated Good.', $this->say($this->row('Stowe', ['poor', 'fair', 'good']), $this->row('Jay', ['fair', 'poor', 'closed'])));
        $this->assertSame('Best day: tomorrow at Jay, a powder day.', $this->say($this->row('Stowe', ['good', 'good 4']), $this->row('Jay', ['fair', 'powder 8'])));
        $this->assertSame('Best day: today at Stowe, rated Good, with the most new snow of the Good days.', $this->say($this->row('Stowe', ['good 3']), $this->row('Jay', ['good 1'])));
        $this->assertSame('No day here is rated Good. The best is Sunday at Jay, rated Fair.', $this->say($this->row('Stowe', ['poor', 'poor', 'poor']), $this->row('Jay', ['closed', 'poor', 'fair'])));
        $best = $this->best($this->row('Stowe', ['poor', 'fair', 'good']), $this->row('Jay', ['fair']));
        $this->assertSame(['2027-01-03', ['stowe']], [$best['date'], $best['slugs']]);
        // The same weekday a week on is given with its date.
        $this->assertSame('Best day: Friday, Jan 8 at Stowe, rated Good.', $this->say($this->row('Stowe', [null, 'poor', 'poor', 'poor', 'poor', 'poor', 'poor', 'good'])));
        $this->assertSame("Best day: tomorrow at Stowe, rated Good. That's an early look, so it can change.", $this->say($this->row('Stowe', [null, 'good'], '2027-01-01', ['early' => true])));
    }

    public function testTiesAreSaid()
    {
        $this->assertSame('Best day: tomorrow at Stowe or Jay, both rated Good.', $this->say($this->row('Stowe', ['fair', 'good']), $this->row('Jay', ['fair', 'good'])));
        $this->assertSame('Best day: today at Stowe, Jay or Burke, all rated Good.', $this->say($this->row('Stowe', ['good']), $this->row('Jay', ['good']), $this->row('Burke', ['good'])));
        $this->assertSame('Best day: today at Stowe or Jay, both rated Powder.', $this->say($this->row('Stowe', ['powder 7']), $this->row('Jay', ['powder 7'])));
        $this->assertSame('Best day: today at Stowe, rated Good. Sunday at Jay is rated the same.', $this->say($this->row('Stowe', ['good', 'fair', 'fair']), $this->row('Jay', ['fair', 'fair', 'good'])));
        $this->assertSame('Best day: today at Stowe, rated Good. Tomorrow and Monday are rated the same.', $this->say($this->row('Stowe', ['good', 'good', 'fair', 'good'])));
        $this->assertSame('Best day: today at Stowe, rated Good. Four more days are rated the same.', $this->say($this->row('Stowe', ['good', 'good', 'good', 'good', 'good'])));
        // Less new snow on the later day isn't a tie.
        $this->assertSame('Best day: tomorrow at Stowe, rated Good, with the most new snow of the Good days.', $this->say($this->row('Stowe', ['good', 'good 2', 'good 1'])));
    }

    public function testADayThatMayNotBeOpenNeverWinsButIsNamed()
    {
        $this->assertSame('Best day: today at Stowe, rated Good. Tomorrow at Jay is rated Powder, but it may not be open: check first.', $this->say($this->row('Stowe', ['good', 'fair']), $this->row('Jay', ['fair', 'powder? 8'])));
        $this->assertSame('Best day: today at Stowe, rated Good. Tomorrow at Jay is rated Good, with more new snow, but it may not be open: check first.', $this->say($this->row('Stowe', ['good', 'fair']), $this->row('Jay', ['fair', 'good? 3'])));
        $this->assertSame('Best day we can be sure of: today at Stowe, rated Fair. Tomorrow at Jay is rated Good, but it may not be open: check first.', $this->say($this->row('Stowe', ['fair', 'poor']), $this->row('Jay', ['poor', 'good?'])));
        $best = $this->best($this->row('Stowe', ['poor', 'closed']), $this->row('Jay', ['poor?', 'good?']));
        $this->assertSame(["Best day, if it's open: tomorrow at Jay, rated Good. Check first.", '2027-01-02', ['jay']], [$best['lead'], $best['date'], $best['slugs']]);
    }

    public function testPoorWeeksClosedResortsAndOnesWeCannotRate()
    {
        $this->assertSame('No good day in the week ahead: nothing here is rated better than Poor.', $this->say($this->row('Stowe', ['poor', 'closed']), $this->row('Thredbo', ['closed', 'closed'])));
        $this->assertSame("Thredbo and Coronet aren't due to be open in the week ahead.", $this->say($this->row('Thredbo', ['closed']), $this->row('Coronet', ['closed'])));
        // One with no forecast is never called closed.
        $best = $this->best($this->row('Thredbo', ['closed']), $this->row('Stowe', []));
        $this->assertSame(["Thredbo isn't due to be open in the week ahead.", "Stowe has no rating right now, so we can't say for it.", null, []], array_values($best));
        $this->assertNull($this->best($this->row('Stowe', []), $this->row('Jay', [])));
    }

    public function testDaysAreNamedByTheirWeekdayAcrossTimeZones()
    {
        // Already Saturday in Niseko: "tomorrow" would be a different day for each.
        $rows = [$this->row('Stowe', ['fair', 'good']), $this->row('Niseko', [], '2027-01-02')];
        $rows[1]['daily'] = array_slice($this->row('Niseko', ['', 'fair', 'fair'])['daily'], 1, null, true);
        $this->assertSame('Best day: Saturday at Stowe, rated Good.', $this->say(...$rows));
    }

    public function testAColumnSaysOnlyWhatWeKnow()
    {
        $none = CompareFacts::describe([]);
        $this->assertSame([], array_filter($none), 'nothing known, nothing said');
        $f = CompareFacts::describe(['baseFt' => 1165, 'summitFt' => 4241, 'date' => '2027-01-01',
            'listed' => ['word' => '14 of 22 lifts', 'kind' => 'running', 'hours' => '8 AM to 4 PM', 'night' => null, 'noNight' => true, 'train' => 'near', 'way' => 'Amtrak to Rutland, then a bus.',
                'lot' => ['lot' => 'no', 'detail' => 'No overnight parking.', 'checked' => '2026-12-30'], 'skin' => ['allowed' => 'limited', 'pass' => true, 'checked' => '2026-12-30']],
            'status' => ['stale' => false, 'today' => true, 'liftsOpen' => 14, 'liftsTotal' => 22, 'trailsOpen' => 61, 'trailsTotal' => 155, 'at' => '9:40 AM'],
            'hours' => ['now' => '8 AM to 4 PM today', 'text' => '9 AM to 4 PM'],
            'profile' => ['trails' => ['total' => 155, 'byLength' => false, 'miles' => 70.1, 'byRating' => []],
                'lifts' => ['total' => 9, 'byType' => [['key' => 'gondola', 'label' => 'gondola', 'n' => 1], ['key' => 'chair', 'label' => 'high-speed quads', 'n' => 3], ['key' => 'chair', 'label' => 'fixed-grip triple', 'n' => 1], ['key' => 'carpet', 'label' => 'magic carpets', 'n' => 3], ['key' => 'rope', 'label' => 'rope tow', 'n' => 1]]]]]);
        $this->assertSame([3076, 4241, '61 of 155 trails', '9:40 AM', '8 AM to 4 PM', null], [$f['vertical'], $f['summit'], $f['open'], $f['at'], $f['hours'], $f['hoursNote']]);
        $this->assertSame("1\u{00A0}gondola, 4\u{00A0}chairlifts, 4\u{00A0}surface lifts", $f['lifts']['types']);
        $this->assertSame(['None', 'Train, then a bus or shuttle', 'No overnight parking', 'Allowed with limits, with a pass or ticket'], [$f['night'], $f['way'], rtrim($f['lot'], '.'), $f['uphill']]);
        // No base: no vertical, but its summit. Runs in the Alps are a length, not a number.
        $alps = CompareFacts::describe(['baseFt' => null, 'summitFt' => 9000, 'profile' => ['trails' => ['total' => 156, 'byLength' => true, 'miles' => 75.3, 'byRating' => []], 'lifts' => null]]);
        $this->assertSame([null, 9000, null, 75.3, null], [$alps['vertical'], $alps['summit'], $alps['trails']['total'], $alps['trails']['miles'], $alps['lifts']]);
    }

    public function testHoursAndOpenNeverSayMoreThanTheReport()
    {
        $hours = fn (?string $kind, ?array $hours, ?string $listed = null) => array_values(array_intersect_key(CompareFacts::describe(['listed' => ['kind' => $kind, 'hours' => $listed], 'hours' => $hours]), ['hours' => 1, 'hoursNote' => 1]));
        $this->assertSame(['None today', 'Once it opens: 9 AM to 4 PM daily'], $hours('not-yet', ['now' => null, 'text' => 'Once it opens: 9 AM to 4 PM daily']));
        $this->assertSame(['None today', null], $hours('closed', null));
        $this->assertSame(['Closed today', 'Usually 9 AM to 4 PM, Fri to Sun'], $hours('shut', ['now' => 'Closed today', 'text' => '9 AM to 4 PM, Fri to Sun']));
        $this->assertSame(['8 AM to 4 PM daily through Jan 3', null], $hours(null, ['now' => '8 AM to 4 PM daily through Jan 3', 'text' => '9 AM to 4 PM']));
        $this->assertSame([null, '9 AM to 4 PM'], $hours(null, ['now' => null, 'text' => '9 AM to 4 PM']));
        $this->assertSame([null, null], $hours('open', ['now' => 'Open today', 'text' => null]));
        // A report from yesterday, or one with nothing turning, gives no trails.
        $open = fn (array $s, string $kind = 'running') => CompareFacts::describe(['listed' => ['kind' => $kind], 'status' => $s + ['stale' => false, 'today' => true, 'liftsOpen' => 3, 'liftsTotal' => 9, 'trailsOpen' => 20, 'trailsTotal' => 40, 'at' => '9 AM']])['open'];
        $this->assertSame(['20 of 40 trails', null, null, null, null], [$open([]), $open(['stale' => true]), $open(['liftsOpen' => 0]), $open(['trailsTotal' => null]), $open([], 'open')]);
    }

    public function testDifficultiesLineUpAcrossColumns()
    {
        $same = (new ReflectionMethod(CompareFacts::class, 'sameRatings'));
        $same->setAccessible(true);
        $split = fn (array $n) => array_map(fn ($k) => ['key' => $k, 'label' => $k, 'symbol' => '', 'n' => $n[$k], 'share' => 1], array_keys($n));
        $got = $same->invoke(null, ['a' => ['split' => $split(['easy' => 5, 'expert' => 2]), 'byLength' => false], 'b' => ['split' => $split(['easy' => 1, 'intermediate' => 3]), 'byLength' => false],
            'alps' => ['split' => $split(['red' => 9]), 'byLength' => true], 'none' => ['split' => [], 'byLength' => false]]);
        $this->assertSame([[5, 0, 2], [1, 3, 0], [9], []], array_values(array_map(fn ($f) => array_column($f['split'], 'n'), $got)));
    }
}
