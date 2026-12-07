<?php

use PHPUnit\Framework\TestCase;
use AlbrightLabs\CanTheyMakeSnow\Classes\SnowmakingHistory;

require_once __DIR__ . '/../../classes/SnowmakingHistory.php';

/**
 * The history timeline's data file (data/snowmaking-history.yaml) and the
 * page that shows it: every claim has a source, and every source is cited.
 */
class SnowmakingHistoryTest extends TestCase
{
    private array $data;

    protected function setUp(): void
    {
        $this->data = SnowmakingHistory::raw();
    }

    public function test_events_are_complete_and_ids_unique()
    {
        $eras = array_column($this->data['eras'], 'id');
        $ids = [];
        foreach ($this->data['events'] as $event) {
            foreach (['id', 'date', 'precision', 'era', 'category', 'headline', 'summary', 'sources'] as $field) {
                $this->assertNotEmpty($event[$field] ?? null, ($event['id'] ?? '?') . " has no {$field}");
            }
            $this->assertNotContains($event['id'], $ids, "duplicate id {$event['id']}");
            $ids[] = $event['id'];
            $this->assertContains($event['era'], $eras, "{$event['id']}: unknown era");
            $this->assertArrayHasKey($event['category'], $this->data['categories'], "{$event['id']}: unknown category");
            $this->assertContains($event['precision'], ['day', 'month', 'year', 'season', 'decade', 'circa'], "{$event['id']}: unknown precision");
            $this->assertMatchesRegularExpression('/^\d{4}(-\d{2}(-\d{2})?)?$/', (string) $event['date'], "{$event['id']}: bad date");
        }
    }

    public function test_every_cited_source_exists_and_every_source_is_cited()
    {
        $sources = array_column($this->data['sources'], null, 'id');
        $this->assertCount(count($this->data['sources']), $sources, 'duplicate source ids');
        $cited = [];
        foreach ($this->data['events'] as $event) {
            foreach ($event['sources'] as $id) {
                $this->assertArrayHasKey($id, $sources, "{$event['id']} cites unknown source {$id}");
                $cited[$id] = true;
            }
        }
        // Sources the page cites in its own text, as Twig strings like 'technoalpin-faq'.
        $page = file_get_contents(__DIR__ . '/../../../../../themes/site/pages/snowmaking-history.htm');
        foreach ($sources as $id => $source) {
            $this->assertStringStartsWith('https://', $source['url'], "{$id} has no link");
            $this->assertTrue(isset($cited[$id]) || str_contains($page, "'{$id}'"), "source {$id} is never cited");
        }
    }

    public function test_events_run_in_date_order_within_each_era()
    {
        $last = [];
        foreach ($this->data['events'] as $event) {
            $year = (int) substr((string) $event['date'], 0, 4);
            $this->assertGreaterThanOrEqual($last[$event['era']] ?? 0, $year, "{$event['id']} is out of order");
            $last[$event['era']] = $year;
        }
    }

    public function test_date_labels_follow_precision()
    {
        $this->assertSame('Dec 14, 1950', SnowmakingHistory::label('1950-12-14', 'day'));
        $this->assertSame('Dec 1937', SnowmakingHistory::label('1937-12', 'month'));
        $this->assertSame('1952', SnowmakingHistory::label('1952', 'year'));
        $this->assertSame('Winter 1950–51', SnowmakingHistory::label('1950', 'season'));
        $this->assertSame('Winter 1999–00', SnowmakingHistory::label('1999', 'season'));
        $this->assertSame('1940s', SnowmakingHistory::label('1940', 'decade'));
        $this->assertSame('c. 1966', SnowmakingHistory::label('1966', 'circa'));
        $this->assertSame('1950-12-14', SnowmakingHistory::datetime('1950-12-14', 'day'));
        $this->assertSame('1950', SnowmakingHistory::datetime('1950', 'season'));
    }

    public function test_sources_are_numbered_in_order_of_first_citation()
    {
        $built = SnowmakingHistory::build(['pat-pierce']);
        $this->assertSame(1, $built['num']['pat-pierce']);
        $this->assertSame(range(1, count($built['sources'])), array_column($built['sources'], 'n'));
        $first = $built['eras'][0]['events'][0];
        $this->assertSame('toronto-shaved-ice', $first['id']);
        $this->assertSame([$built['num']['nesm']], $first['cites']);
        $this->assertSame('Resorts', $first['categoryLabel']);
    }
}
