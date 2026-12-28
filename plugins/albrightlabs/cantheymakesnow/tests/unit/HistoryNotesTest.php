<?php namespace AlbrightLabs\CanTheyMakeSnow\Tests\Unit;

use PluginTestCase;
use AlbrightLabs\CanTheyMakeSnow\Classes\HistoryNotes;

class HistoryNotesTest extends PluginTestCase
{
    public function testTheHistoriesFileIsValid()
    {
        $data = json_decode((string) file_get_contents(__DIR__ . '/../../data/histories.json'), true);
        $this->assertIsArray($data['resorts'] ?? null);
        $seeds = array_column(array_merge(...array_map(fn ($f) => json_decode(file_get_contents($f), true), glob(__DIR__ . '/../../updates/seeds/resorts*.json'))), null, 'slug');
        foreach ($data['resorts'] as $slug => $h) {
            $this->assertArrayHasKey($slug, $seeds, "{$slug} is one of our resorts");
            $this->assertMatchesRegularExpression('#^https?://[a-z0-9.-]+\.[a-z]{2,}/?#', $h['source'] ?? '', "{$slug}: links its source");
            $words = str_word_count($h['text'] ?? '');
            $this->assertGreaterThanOrEqual(25, $words, "{$slug}: long enough");
            $this->assertLessThanOrEqual(85, $words, "{$slug}: short");
            $this->assertStringNotContainsString('—', $h['text'], "{$slug}: no em dashes in site copy");
        }
    }

    public function testAHistoryNeedsTextAndASource()
    {
        HistoryNotes::use(['resorts' => [
            'a' => ['text' => 'A opened in 1960.', 'source' => 'https://en.wikipedia.org/wiki/A'],
            'b' => ['text' => 'B opened in 1960.', 'source' => ''],
        ]]);
        try {
            $this->assertSame(['text' => 'A opened in 1960.', 'source' => 'https://en.wikipedia.org/wiki/A', 'credit' => 'Wikipedia'], HistoryNotes::forSlug('a'));
            $this->assertSame(['Wikipedia (Japanese)', 'Wikipedia (French)', 'skimuseum.ca'], array_map([HistoryNotes::class, 'credit'], ['https://ja.wikipedia.org/wiki/B', 'https://fr.wikipedia.org/wiki/C', 'https://www.skimuseum.ca/d']));
            $this->assertNull(HistoryNotes::forSlug('b'));
            $this->assertNull(HistoryNotes::forSlug('c'));
        } finally {
            HistoryNotes::use(null);
        }
    }
}
