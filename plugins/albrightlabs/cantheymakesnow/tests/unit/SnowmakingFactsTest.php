<?php namespace AlbrightLabs\CanTheyMakeSnow\Tests\Unit;

use PluginTestCase;
use AlbrightLabs\CanTheyMakeSnow\Classes\SnowmakingFacts;

class SnowmakingFactsTest extends PluginTestCase
{
    public function tearDown(): void
    {
        SnowmakingFacts::use(null);
        parent::tearDown();
    }

    public function testEveryResortsSentenceReads()
    {
        foreach (SnowmakingFacts::all()['resorts'] as $slug => $f) {
            $text = SnowmakingFacts::sentence($slug, 'Test Peak');
            if ($text === null) {
                continue; // only a note, or a figure we don't show
            }
            $this->assertDoesNotMatchRegularExpression('/\d{4}-(0[1-9]|1[0-2])\)| {2}|\.\./', preg_replace('/2(\d{3})-(\d\d)\)/', '', $text), $slug);
        }
        $entry = fn (string $asOf, ?string $note = null) => ['resorts' => ['test-peak' => ['coveragePct' => 54, 'asOf' => $asOf, 'note' => $note, 'sources' => ['https://example.com']]]];
        foreach (['2026-12' => 'December 2026', '2024-25' => '2024-25', '2011-12' => '2011-12', '2025' => '2025', 'Dec 2025' => 'Dec 2025'] as $asOf => $said) {
            SnowmakingFacts::use($entry((string) $asOf));
            $this->assertStringContainsString("(Published figures as of {$said}.)", SnowmakingFacts::sentence('test-peak', 'Test Peak'));
        }
        SnowmakingFacts::use(['resorts' => ['test-peak' => ['coveragePct' => 80, 'coverageOf' => 'terrain', 'guns' => 260, 'note' => 'The 80% is for the upper ski area. Added 30 guns', 'sources' => ['https://example.com']]]]);
        $this->assertStringContainsString('260 snow guns. The 80% is for the upper ski area. ', SnowmakingFacts::sentence('test-peak', 'Test Peak'));
        // Nor is a count for part of it.
        SnowmakingFacts::use(['resorts' => ['test-peak' => ['guns' => 26, 'note' => 'At Méaudre only', 'sources' => ['https://example.com']]]]);
        $this->assertStringContainsString('has 26 snow guns. At Méaudre only.', SnowmakingFacts::sentence('test-peak', 'Test Peak'));
        SnowmakingFacts::use($entry('2026', 'For all of Les 3 Vallées, which has 2,838 snow guns'));
        $this->assertSame('54% snowmaking coverage (whole linked area)', SnowmakingFacts::shortLine('test-peak'));
        // A figure for a whole linked area isn't passed off as the resort's own.
        foreach (['For all of Les 3 Vallées, which has 2,838 snow guns' => 'all of Les 3 Vallées, which has 2,838 snow guns', 'The figure is for the whole Skicircus' => 'the whole Skicircus', 'Figure for the whole linked Les Sybelles area' => 'the whole linked Les Sybelles area'] as $note => $said) {
            SnowmakingFacts::use($entry('2026', $note));
            $this->assertStringContainsString("The figure is for {$said}. ", SnowmakingFacts::sentence('test-peak', 'Test Peak'));
        }
    }

    public function testTheFactsFileIsValid()
    {
        $data = json_decode((string) file_get_contents(__DIR__ . '/../../data/snowmaking.json'), true);
        $this->assertIsArray($data);
        $this->assertArrayHasKey('resorts', $data);
        $seeds = array_column(array_merge(...array_map(fn ($f) => json_decode(file_get_contents($f), true), glob(__DIR__ . '/../../updates/seeds/resorts*.json'))), null, 'slug');
        foreach ($data['resorts'] as $slug => $f) {
            $this->assertArrayHasKey($slug, $seeds, "{$slug} is one of our resorts");
            $this->assertNotEmpty($f['sources'] ?? [], "{$slug} has a source");
            foreach ($f['sources'] as $url) {
                $this->assertMatchesRegularExpression('#^https?://#', $url, "{$slug}: source URL");
            }
            if (!empty($f['none'])) {
                $this->assertEmpty(array_intersect_key($f, array_flip(['coveragePct', 'acres', 'guns', 'water'])), "{$slug}: no snowmaking has no figures");
            }
            if (isset($f['coveragePct'])) {
                $this->assertGreaterThan(0, $f['coveragePct'], $slug);
                $this->assertLessThanOrEqual(100, $f['coveragePct'], $slug);
                $this->assertContains($f['coverageOf'] ?? null, ['trails', 'terrain', null], $slug);
            }
            if (isset($f['acres'])) {
                $this->assertGreaterThan(0, $f['acres'], $slug);
                $this->assertLessThan(5000, $f['acres'], $slug);
            }
            if (isset($f['skiableAcres'])) {
                $this->assertGreaterThanOrEqual($f['acres'] ?? 0, $f['skiableAcres'], "{$slug}: the whole mountain is at least what's covered");
                $this->assertLessThan(10000, $f['skiableAcres'], $slug);
            }
            if (isset($f['guns'])) {
                $this->assertGreaterThan(0, $f['guns'], $slug);
                $this->assertLessThan(6000, $f['guns'], $slug);
            }
            if (isset($f['water'])) {
                $this->assertLessThanOrEqual(90, mb_strlen($f['water']), $slug);
            }
        }
    }

    public function testResortsThatMakeNoSnowArentRankedForSnowmaking()
    {
        SnowmakingFacts::use(['resorts' => ['natural-hill' => ['none' => true, 'sources' => ['https://natural.example']]]]);
        $row = fn ($slug, $hours) => ['slug' => $slug, 'name' => $slug, 'snowmaking' => ['hours' => $hours, 'greatHours' => 0, 'coldestWetBulbC' => -5]];
        $ranked = \AlbrightLabs\CanTheyMakeSnow\Classes\SnowBoard::rankSnowmaking([$row('natural-hill', 48), $row('gun-hill', 20), $row('warm-hill', 0)]);
        $this->assertSame(['gun-hill'], array_column($ranked, 'slug'));
    }

    public function testFactsReadPlainly()
    {
        SnowmakingFacts::use(['checked' => '2026-12-19', 'resorts' => [
            'big-peak' => ['coveragePct' => 90, 'coverageOf' => 'trails', 'acres' => 620, 'guns' => 1200, 'water' => 'the Big River and Upper Pond', 'asOf' => '2025', 'sources' => ['https://www.bigpeak.example/snowmaking']],
            'acre-peak' => ['acres' => 600, 'skiableAcres' => 1509, 'sources' => ['https://www.acrepeak.example/stats']],
            'odd-peak' => ['acres' => 600, 'skiableAcres' => 400, 'sources' => ['https://odd.example']],
            'small-hill' => ['acres' => 40, 'sources' => ['https://smallhill.example/about']],
            'all-hill' => ['coveragePct' => 100, 'coverageOf' => 'terrain', 'sources' => ['https://allhill.example']],
            'empty-hill' => ['note' => 'something', 'sources' => ['https://empty.example']],
            'bare-hill' => ['coveragePct' => 90, 'sources' => ['https://bare.example']],
            'natural-hill' => ['none' => true, 'note' => 'it relies on lake-effect snow', 'sources' => ['https://en.wikipedia.org/wiki/Natural_Hill']],
        ]]);
        // A resort that says it makes no snow.
        $this->assertTrue(SnowmakingFacts::forSlug('natural-hill')['none']);
        $this->assertFalse(SnowmakingFacts::forSlug('big-peak')['none']);
        $this->assertSame('No snowmaking (natural snow only)', SnowmakingFacts::shortLine('natural-hill'));
        $this->assertSame(
            'No. Natural Hill has no snowmaking and relies on natural snow, according to en.wikipedia.org. It relies on lake-effect snow. This page still forecasts the wet-bulb temperature there, so you can compare it with resorts nearby that do make snow.',
            SnowmakingFacts::sentence('natural-hill', 'Natural Hill')
        );
        $f = SnowmakingFacts::forSlug('big-peak');
        $this->assertSame('90% of trails', $f['coverage']);
        $this->assertSame([['url' => 'https://www.bigpeak.example/snowmaking', 'host' => 'bigpeak.example']], $f['sources']);
        $this->assertSame('90% of trails have snowmaking', SnowmakingFacts::shortLine('big-peak'));
        $this->assertSame('40 acres of snowmaking', SnowmakingFacts::shortLine('small-hill'));
        $this->assertSame('Snowmaking on all terrain', SnowmakingFacts::shortLine('all-hill'));
        // Only acres published: the share of the skiable acres, marked as worked out.
        $f = SnowmakingFacts::forSlug('acre-peak');
        $this->assertSame([40, 'terrain', true, 'About 40% of terrain', 600, 1509], [$f['pct'], $f['of'], $f['about'], $f['coverage'], $f['acres'], $f['skiable']]);
        $this->assertSame('About 40% of terrain has snowmaking', SnowmakingFacts::shortLine('acre-peak'));
        $this->assertStringStartsWith('Yes. Acre Peak has snowmaking on about 40% of its terrain and 600 of 1,509 acres (243 of 611 ha) covered.', SnowmakingFacts::sentence('acre-peak', 'Acre Peak'));
        // More acres of snowmaking than the mountain has: one figure is wrong, so no share.
        $this->assertSame([null, null, 600], [SnowmakingFacts::forSlug('odd-peak')['pct'], SnowmakingFacts::forSlug('odd-peak')['skiable'], SnowmakingFacts::forSlug('odd-peak')['acres']]);
        $this->assertNull(SnowmakingFacts::forSlug('empty-hill'), 'A note alone is not enough to show');
        // A percentage whose source doesn't say trails or terrain says neither.
        $this->assertSame('90% coverage', SnowmakingFacts::forSlug('bare-hill')['coverage']);
        $this->assertSame('90% snowmaking coverage', SnowmakingFacts::shortLine('bare-hill'));
        $this->assertNull(SnowmakingFacts::forSlug('no-such'));
        $this->assertSame(
            'Yes. Big Peak has snowmaking on 90% of its trails, 620 acres (251 ha) covered and 1,200 snow guns. Water source: The Big River and Upper Pond. (Published figures as of 2025.) Whether it can make snow right now depends on the wet-bulb temperature, which this page forecasts hour by hour.',
            SnowmakingFacts::sentence('big-peak', 'Big Peak')
        );
    }

    public function testANaturalSnowHillNeverCountsAsMakingSnow()
    {
        SnowmakingFacts::use(['resorts' => ['natural-hill' => ['none' => true, 'sources' => ['https://natural.example']], 'guns' => ['coveragePct' => 50]]]);
        $this->assertSame([true, false, false], [SnowmakingFacts::natural('natural-hill'), SnowmakingFacts::natural('guns'), SnowmakingFacts::natural(null)]);
        $this->assertSame(['natural-hill'], SnowmakingFacts::naturalSlugs());
        $card = \AlbrightLabs\CanTheyMakeSnow\Classes\Embed::data(['slug' => 'natural-hill', 'name' => 'Natural Hill', 'state' => 'VT', 'url' => '/x', 'tier' => 'ideal', 'smHours' => 48,
            'smNextStart' => null, 'timeZone' => 'America/New_York', 'checkedAt' => \Carbon\Carbon::parse('2026-12-28 12:00')], \Carbon\Carbon::parse('2026-12-28 12:30'));
        $this->assertSame(['no', true, null, null], [$card['answer'], $card['natural'], $card['snowmakingHours48'], $card['tier']]);
        SnowmakingFacts::use(null);
    }
}
