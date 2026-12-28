<?php

use Carbon\Carbon;
use PHPUnit\Framework\TestCase;
use AlbrightLabs\CanTheyMakeSnow\Classes\LiftStatus;

require_once __DIR__ . '/../../classes/LiftStatus.php';

/**
 * Japanese lift status from the yukiyama feed (LiftStatus source 'yukiyama'): areas merged,
 * English names where given and Japanese otherwise, its status codes read as ours.
 */
class YukiyamaTest extends TestCase
{
    public function testFeedsMergedWithJapaneseNamesAsFallback()
    {
        $en = [
            ['results' => [
                ['id' => 1, 'name' => 'Hanazono Symphony Gondola', 'status' => 'OPERATING', 'updateDate' => '2026-12-26T01:36:45.000000Z'],
                ['id' => 2, 'name' => '', 'status' => 'OPERATION_TEMPORARILY_SUSPENDED', 'updateDate' => '2026-12-26T06:21:26.000000Z'],
            ]],
            ['results' => [
                ['id' => 3, 'name' => 'Ace Quad Lift #3', 'status' => 'TODAY_CLOSED', 'updateDate' => '2026-12-26T03:07:57.000000Z'],
                ['id' => 4, 'name' => '', 'status' => 'SUSPENDED', 'updateDate' => '2026-12-17T23:57:00.000000Z'],
            ]],
        ];
        $ja = [['results' => [['id' => 2, 'name' => '第2ゴンドラ']]], ['results' => []]];
        $s = LiftStatus::yukiyama($en, $ja);
        $this->assertSame([
            ['n' => 'Hanazono Symphony Gondola', 's' => 'open'],
            ['n' => '第2ゴンドラ', 's' => 'hold'],
            ['n' => 'Ace Quad Lift #3', 's' => 'closed'],
        ], array_map(fn ($l) => ['n' => $l['n'], 's' => $l['s']], $s['lifts']), 'A lift with no name in either language is left out');
        $this->assertSame([], $s['trails']);
        $this->assertSame('2026-12-26 06:21:26', $s['reportedAt']->format('Y-m-d H:i:s'));
    }

    public function testRunsWithTheirNamesUnlessNobodyUpdatesThem()
    {
        $run = fn (int $id, string $name, string $status, string $at) => ['id' => $id, 'name' => $name, 'status' => $status, 'updateDate' => $at];
        $runs = [['results' => [$run(8, "Colly's Folly", 'OPEN', '2026-12-26T00:54:04.000000Z'), $run(9, '', 'HOLD', '2026-12-18T22:54:13.000000Z'), $run(10, '', 'CLOSED', '2026-12-26T00:54:04.000000Z')]]];
        $names = [['results' => [['id' => 9, 'name' => 'スーパーコース'], ['id' => 11, 'name' => '6壁（非表示）']]]];
        $runs[0]['results'][] = $run(11, 'Wall 6', 'CLOSED', '2026-12-26T00:54:04.000000Z'); // kept off the resort's own list
        $s = LiftStatus::yukiyama([['results' => []]], [], $runs, $names, Carbon::parse('2026-12-27'));
        $this->assertSame([["Colly's Folly", 'open'], ['スーパーコース', 'hold']], array_map(fn ($t) => [$t['n'], $t['s']], $s['trails']));
        // Last touched in April: last season's.
        $old = [['results' => [$run(8, 'Gold Course', 'OPEN', '2026-04-08T23:00:38.000000Z')]]];
        $this->assertSame([], LiftStatus::yukiyama([['results' => []]], [], $old, [], Carbon::parse('2026-12-27'))['trails']);
    }

    public function testStatusCodes()
    {
        $this->assertSame(['open', 'open', 'hold', 'closed', 'closed', 'closed', 'closed'], array_map(
            [LiftStatus::class, 'yukiyamaStatus'],
            ['OPERATING', 'OPEN', 'OPERATION_TEMPORARILY_SUSPENDED', 'TODAY_CLOSED', 'SUSPENDED', 'CLOSE', null]
        ));
    }

    public function testEveryYukiyamaSourceIsWellFormed()
    {
        $sources = array_filter(LiftStatus::sources(), fn ($s) => ($s['source'] ?? null) === 'yukiyama');
        $this->assertGreaterThan(20, count($sources));
        foreach ($sources as $slug => $s) {
            foreach ((array) $s['id'] as $id) {
                $this->assertIsInt($id, $slug);
            }
        }
    }
}
