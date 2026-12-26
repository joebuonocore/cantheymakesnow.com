<?php namespace AlbrightLabs\CanTheyMakeSnow\Tests\Unit;

use PluginTestCase;
use AlbrightLabs\CanTheyMakeSnow\Classes\LiftHistory;
use AlbrightLabs\CanTheyMakeSnow\Classes\WebcamLinks;

class LiftHistoryTest extends PluginTestCase
{
    public function tearDown(): void
    {
        LiftHistory::use(null);
        WebcamLinks::use(null);
        parent::tearDown();
    }

    protected function seeds(): array
    {
        return array_column(array_merge(...array_map(fn ($f) => json_decode(file_get_contents($f), true), glob(__DIR__ . '/../../updates/seeds/resorts*.json'))), null, 'slug');
    }

    public function testTheLiftHistoryFileIsValid()
    {
        $data = json_decode((string) file_get_contents(__DIR__ . '/../../data/lift-history.json'), true);
        $this->assertIsArray($data['resorts'] ?? null);
        $seeds = $this->seeds();
        foreach ($data['resorts'] as $slug => $h) {
            $this->assertArrayHasKey($slug, $seeds, "{$slug} is one of our resorts");
            // English Wikipedia, or Japanese Wikipedia for Japanese resorts.
            $this->assertMatchesRegularExpression('#^https://(en|ja)\.wikipedia\.org/#', $h['source'] ?? '', "{$slug}: links its article");
            $this->assertGreaterThanOrEqual(LiftHistory::MIN_LIFTS, count($h['lifts'] ?? []), "{$slug}: enough lifts");
            foreach ($h['lifts'] as $l) {
                $this->assertNotEmpty($l['name'] ?? null, $slug);
                $this->assertIsInt($l['year'] ?? null, "{$slug}: {$l['name']} has a year");
                $this->assertGreaterThanOrEqual(1930, $l['year'], $slug);
                $this->assertLessThanOrEqual((int) date('Y') + 1, $l['year'], $slug);
            }
        }
    }

    public function testTheWebcamsFileIsValid()
    {
        $data = json_decode((string) file_get_contents(__DIR__ . '/../../data/webcams.json'), true);
        $this->assertIsArray($data['resorts'] ?? null);
        $seeds = $this->seeds();
        foreach ($data['resorts'] as $slug => $url) {
            $this->assertArrayHasKey($slug, $seeds, "{$slug} is one of our resorts");
            $this->assertMatchesRegularExpression('#^https://[^/]+#', $url, "{$slug}: https link");
            $this->assertDoesNotMatchRegularExpression('#youtube|facebook|instagram|onthesnow|snow-forecast|skiresort\.info#i', $url, "{$slug}: the resort's own page");
        }
    }

    public function testTheLostHistoriesFileIsValid()
    {
        $data = json_decode((string) file_get_contents(__DIR__ . '/../../data/lost-histories.json'), true);
        $this->assertIsArray($data['areas'] ?? null);
        foreach ($data['areas'] as $id => $h) {
            $this->assertMatchesRegularExpression('#^https://en\.wikipedia\.org/#', $h['source'] ?? '', "{$id}: links its article");
            $words = str_word_count($h['text'] ?? '');
            $this->assertGreaterThanOrEqual(25, $words, "{$id}: long enough");
            $this->assertLessThanOrEqual(85, $words, "{$id}: short");
            $this->assertStringNotContainsString('—', $h['text'], "{$id}: no em dashes");
        }
    }

    public function testNewestFirstWithTheOldestStillRunning()
    {
        LiftHistory::use(['resorts' => [
            'peak' => ['source' => 'https://en.wikipedia.org/wiki/Peak', 'lifts' => [
                ['name' => 'Chair 1', 'type' => 'double chairlift', 'year' => 1968],
                ['name' => 'Summit Express', 'type' => 'high-speed quad', 'year' => 2022, 'replaced' => 'the Summit Triple'],
                ['name' => 'Bunny Tow', 'type' => 'rope tow', 'year' => 1990],
                ['name' => 'No Year', 'type' => 'T-bar'],
            ]],
            'small' => ['source' => 'https://en.wikipedia.org/wiki/Small', 'lifts' => [
                ['name' => 'A', 'year' => 2000], ['name' => 'B', 'year' => 2001],
            ]],
        ]]);
        $h = LiftHistory::forSlug('peak');
        $this->assertSame(['Summit Express', 'Bunny Tow', 'Chair 1'], array_column($h['lifts'], 'name'), 'Newest first; lifts without a year left out');
        $this->assertSame('High-speed quad', $h['newest']['type']);
        $this->assertSame('the Summit Triple', $h['newest']['replaced']);
        $this->assertSame('Chair 1', $h['oldest']['name']);
        $this->assertNull(LiftHistory::forSlug('small'), 'Fewer than three dated lifts');
        $this->assertNull(LiftHistory::forSlug('nope'));

        WebcamLinks::use(['resorts' => ['peak' => 'https://peak.example/webcams', 'plain' => 'http://plain.example/cams']]);
        $this->assertSame('https://peak.example/webcams', WebcamLinks::forSlug('peak'));
        $this->assertNull(WebcamLinks::forSlug('plain'), 'https only');
    }
}
