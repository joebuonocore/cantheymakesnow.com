<?php

use PHPUnit\Framework\TestCase;
use AlbrightLabs\CanTheyMakeSnow\Classes\SkiCulture;
use Carbon\Carbon;

require_once __DIR__ . '/../../classes/ResortHub.php';
require_once __DIR__ . '/../../classes/SkiCulture.php';

/** What a resort page may and may not say about sleeping in the lot, uphill skiing and the rest. */
class SkiCultureTest extends TestCase
{
    const RV = ['lot' => 'yes', 'rv' => true, 'booking' => true, 'cost' => '$49 a night', 'costSeason' => '2026-27', 'nights' => 7, 'toilets' => true, 'hookups' => false, 'source' => 'https://www.hill.com/rv', 'checked' => '2026-12-30'];
    const UP = ['allowed' => 'limited', 'pass' => true, 'when' => 'Before 8:30 AM', 'status' => 'https://hill.com/uphill', 'source' => 'https://hill.com/uphill-policy', 'checked' => '2026-12-30'];

    protected function tearDown(): void
    {
        SkiCulture::use(null);
        parent::tearDown();
    }

    protected function row(array $facts, string $key, string $day = '2027-01-15', array $more = []): ?array
    {
        SkiCulture::use(['resorts' => ['hill' => $facts]] + $more);
        return collect(SkiCulture::summary('hill', Carbon::parse($day))['rows'] ?? [])->firstWhere('key', $key);
    }

    public function testAnRvRuleNeverReadsAsOneForCars()
    {
        $row = $this->row(['overnight' => self::RV], 'overnight');
        $this->assertSame('Yes, in an RV or van, with a booking', $row['answer']);
        $this->assertSame("It doesn't mention sleeping in an ordinary car, so ask first. $49 a night (2026–27). Up to 7 nights. Toilets, no hookups.", $row['text']);
        $this->assertSame('hill.com', $row['host']);
        // Said to be no, it's said as no; and only a true makes it yes.
        $this->assertStringStartsWith('Not in an ordinary car.', $this->row(['overnight' => ['car' => false] + self::RV], 'overnight')['text']);
        $this->assertStringStartsWith('Not in an ordinary car or a tent.', $this->row(['overnight' => ['car' => false, 'tent' => false] + self::RV], 'overnight')['text']);
        $both = $this->row(['overnight' => ['car' => true, 'booking' => null] + self::RV], 'overnight');
        $this->assertSame('Yes, in a car, RV or van', $both['answer']);
        $this->assertStringNotContainsString('ask first', $both['text']);
        // A place for vans only doesn't invite RVs, nor one for cars.
        $van = $this->row(['overnight' => ['vanOnly' => true, 'booking' => null] + self::RV], 'overnight');
        $this->assertSame('Yes, in a camper van', $van['answer']);
        $this->assertStringStartsWith("It doesn't mention RVs or ordinary cars, so ask first.", $van['text']);
        $car = $this->row(['overnight' => ['rv' => null, 'car' => true, 'booking' => null] + self::RV], 'overnight');
        $this->assertSame('Yes, in a car', $car['answer']);
        $this->assertStringStartsWith("It doesn't mention RVs, so ask first.", $car['text']);
        // The list page says the same.
        $listed = SkiCulture::listed(['lot' => self::RV]);
        $this->assertSame('An RV or van', $listed['who']);
        $this->assertSame('ask about cars', $listed['cars']);
        $this->assertSame('not in a car', SkiCulture::listed(['lot' => ['car' => false] + self::RV])['cars']);
        $this->assertNull(SkiCulture::listed(['lot' => ['car' => true] + self::RV])['cars']);
    }

    public function testNothingPublishedIsNeitherYesNorNo()
    {
        $dogs = ['dogs' => ['allowed' => 'no', 'source' => 'https://hill.com/faq', 'checked' => '2026-12-30']];
        foreach (['overnight', 'uphill'] as $key) {
            $row = $this->row($dogs, $key, '2027-01-15', ['looked' => ['hill' => '2026-12-30']]);
            $this->assertNull($row['answer']);
            $this->assertSame(SkiCulture::ASK, $row['text']);
            // Not when its site was never read, or too long ago.
            $this->assertNull($this->row($dogs, $key));
            $this->assertNull($this->row($dogs, $key, '2028-01-15', ['looked' => ['hill' => '2026-01-30']]));
        }
        // A resort with nothing at all has no section, and one we never looked at neither.
        SkiCulture::use(['resorts' => [], 'looked' => ['hill' => '2026-12-30']]);
        $this->assertNull(SkiCulture::summary('hill', Carbon::parse('2027-01-15')));
        $this->assertNull(SkiCulture::summary(null));
    }

    public function testUphillIsAPolicyNeverOpen()
    {
        foreach (['yes', 'limited', 'no'] as $allowed) {
            $row = $this->row(['uphill' => ['allowed' => $allowed] + self::UP], 'uphill');
            $this->assertDoesNotMatchRegularExpression('/\bopen\b/i', $row['answer'] . ' ' . $row['text']);
            $this->assertSame($allowed !== 'no', str_contains($row['text'] ?? '', 'check before every trip'), $allowed);
        }
        $row = $this->row(['uphill' => self::UP], 'uphill');
        $this->assertSame('Allowed with limits, with a pass or ticket', $row['answer']);
        $this->assertSame([['name' => "Today's status", 'url' => 'https://hill.com/uphill', 'text' => null]], $row['links']);
        // A phone line is given as it is.
        $this->assertStringEndsWith('check before every trip: 406-555-0100.', $this->row(['uphill' => ['status' => '406-555-0100'] + self::UP], 'uphill')['text']);
    }

    public function testOldPricesAndFactsGo()
    {
        $say = fn (string $day) => $this->row(['overnight' => self::RV], 'overnight', $day)['text'] ?? null;
        $this->assertStringContainsString('$49 a night (2026–27)', $say('2027-12-30'));
        $this->assertStringNotContainsString('$', $say('2027-12-31'));
        $this->assertStringContainsString('It charges for this, so check the price.', $say('2027-12-31'));
        $this->assertNotNull($say('2028-06-30'));
        $this->assertNull($say('2028-07-01'));
        // "Free" isn't a price that goes out of date by itself.
        $this->assertStringStartsWith('Free', $this->row(['parking' => ['cost' => 'free', 'costSeason' => '2026-27', 'source' => 'https://hill.com/p', 'checked' => '2026-12-30']], 'parking', '2028-01-15')['answer']);
        // A page for an older winter says so.
        $this->assertStringEndsWith('From its 2025–26 page.', $this->row(['overnight' => ['page' => '2025-26'] + self::RV], 'overnight')['text']);
        $this->assertStringNotContainsString('From its', $this->row(['overnight' => ['page' => '2026-27'] + self::RV], 'overnight')['text']);
    }

    public function testAPondSkimGoesTheDayAfter()
    {
        $skim = ['skim' => ['name' => 'Slush Cup', 'date' => '2027-04-10', 'source' => 'https://hill.com/e', 'checked' => '2026-12-30']];
        $this->assertSame('Slush Cup, Apr 10, 2027', $this->row($skim, 'skim', '2027-04-10')['answer']);
        $this->assertNull($this->row($skim, 'skim', '2027-04-11'));
        $usual = $this->row(['skim' => ['name' => 'Slush Cup', 'usual' => 'early April', 'source' => 'https://hill.com/e', 'checked' => '2026-12-30']], 'skim');
        $this->assertSame("Usually early April. This year's date isn't out yet.", $usual['text']);
    }

    public function testMapHostelsStayApartFromConfirmedOnes()
    {
        $stay = ['name' => 'Snow Bunk', 'kind' => 'hostel', 'by' => 'own', 'miles' => 4, 'winter' => true, 'source' => 'https://snowbunk.com', 'checked' => '2026-12-30'];
        SkiCulture::use(['resorts' => ['hill' => ['stays' => [$stay]]]], ['checked' => '2026-12-30', 'resorts' => ['hill' => [
            ['name' => 'snow bunk', 'miles' => 4.1], ['name' => 'Old Mill Hostel', 'miles' => 9.6, 'url' => 'https://oldmill.com']]]]);
        $c = SkiCulture::summary('hill', Carbon::parse('2027-01-15'));
        $this->assertSame(['Snow Bunk'], array_column(collect($c['rows'])->firstWhere('key', 'stays')['links'], 'name'));
        $this->assertSame('Hostel, about 4 miles (6 km) away.', collect($c['rows'])->firstWhere('key', 'stays')['links'][0]['text']);
        $this->assertSame([['name' => 'Old Mill Hostel', 'miles' => 9.6, 'url' => 'https://oldmill.com', 'away' => 'About 10 miles (15 km) away']], $c['map']);
    }

    /** The data file itself: every fact sourced, dated and complete, the way apply-culture.py lets them in. */
    public function testTheDataIsSound()
    {
        $all = SkiCulture::all();
        $this->assertGreaterThan(200, count($all['resorts']));
        foreach ($all['resorts'] as $slug => $facts) {
            foreach ($facts as $key => $f) {
                foreach (array_is_list($f) ? $f : [$f] as $one) {
                    $where = "{$slug} {$key}";
                    $this->assertMatchesRegularExpression('#^https?://#', $one['source'], $where);
                    $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\d$/', $one['checked'], $where);
                    $this->assertTrue(empty($one['cost']) || $one['cost'] === 'free' || !empty($one['costSeason']), "{$where}: a price without its season");
                    if ($key === 'overnight' && $one['lot'] === 'yes') {
                        $this->assertNotSame('', SkiCulture::who($one), "{$where}: a yes for nobody");
                    }
                }
            }
            $words = json_encode(SkiCulture::summary($slug, Carbon::parse('2027-01-15')), JSON_UNESCAPED_UNICODE);
            $this->assertStringNotContainsString('—', $words, $slug);
        }
    }
}
