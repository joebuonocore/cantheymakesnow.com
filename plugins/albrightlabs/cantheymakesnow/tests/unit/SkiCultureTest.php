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
        $this->assertSame('Yes, in an RV or camper van, with a booking', $row['answer']);
        $this->assertSame("The rule doesn't say you can sleep in an ordinary car, so ask first. $49 a night (2026–27). Up to 7 nights. Toilets, no hookups.", $row['text']);
        $this->assertSame('hill.com', $row['host']);
        // Said to be no, it's said as no; and only a true makes it yes.
        $this->assertStringStartsWith('Not in an ordinary car.', $this->row(['overnight' => ['car' => false] + self::RV], 'overnight')['text']);
        $this->assertStringStartsWith('Not in an ordinary car or a tent.', $this->row(['overnight' => ['car' => false, 'tent' => false] + self::RV], 'overnight')['text']);
        $both = $this->row(['overnight' => ['car' => true, 'booking' => null] + self::RV], 'overnight');
        $this->assertSame('Yes, in a car, RV or camper van', $both['answer']);
        $this->assertStringNotContainsString('ask first', $both['text']);
        // A place for vans only doesn't invite RVs, nor one for cars.
        $van = $this->row(['overnight' => ['vanOnly' => true, 'booking' => null] + self::RV], 'overnight');
        $this->assertSame('Yes, in a camper van', $van['answer']);
        $this->assertStringStartsWith("The rule doesn't mention RVs or ordinary cars, so ask first.", $van['text']);
        $car = $this->row(['overnight' => ['rv' => null, 'car' => true, 'booking' => null] + self::RV], 'overnight');
        $this->assertSame('Yes, in a car', $car['answer']);
        $this->assertStringStartsWith("The rule doesn't mention RVs, so ask first.", $car['text']);
        // The list page says the same.
        $listed = SkiCulture::listed(['lot' => self::RV]);
        $this->assertSame('An RV or camper van', $listed['who']);
        $this->assertSame('ask about cars', $listed['cars']);
        $this->assertSame('ask about RVs', SkiCulture::listed(['lot' => ['rv' => null, 'car' => true] + self::RV])['cars']);
        $this->assertSame('ask about RVs and cars', SkiCulture::listed(['lot' => ['vanOnly' => true] + self::RV])['cars']);
        $this->assertStringEndsWith('From its 2025–26 page.', SkiCulture::listed(['lot' => ['page' => '2025-26'] + self::RV])['text']);
        $this->assertArrayNotHasKey('who', SkiCulture::listed(['lot' => ['lot' => 'park'] + self::RV]));
        $this->assertSame('not in a car', SkiCulture::listed(['lot' => ['car' => false] + self::RV])['cars']);
        $this->assertNull(SkiCulture::listed(['lot' => ['car' => true] + self::RV])['cars']);
    }

    public function testNoRuleIsNeitherYesNorNo()
    {
        $dogs = ['dogs' => ['allowed' => 'no', 'source' => 'https://hill.com/faq', 'checked' => '2026-12-30']];
        $row = $this->row($dogs, 'silent');
        $this->assertNull($row['answer']);
        $this->assertSame("We don't have a current rule we're sure of for sleeping in the lot or uphill skiing. Ask the resort.", $row['text']);
        // Only for what's missing, and last.
        $this->assertSame("We don't have a current rule we're sure of for sleeping in the lot. Ask the resort.", $this->row($dogs + ['uphill' => self::UP], 'silent')['text']);
        SkiCulture::use(['resorts' => ['hill' => $dogs]]);
        $this->assertSame('silent', collect(SkiCulture::summary('hill', Carbon::parse('2027-01-15'))['rows'])->last()['key']);
        $this->assertNull($this->row(['overnight' => self::RV, 'uphill' => self::UP], 'silent'));
        // A resort with nothing at all has no section.
        SkiCulture::use(['resorts' => []]);
        $this->assertNull(SkiCulture::summary('hill', Carbon::parse('2027-01-15')));
        $this->assertNull(SkiCulture::summary(null));
    }

    public function testLeavingAVehicleIsNotSleepingInIt()
    {
        $park = $this->row(['overnight' => ['lot' => 'park', 'nights' => 5] + array_intersect_key(self::RV, ['source' => 1, 'checked' => 1])], 'overnight');
        $this->assertSame('Ask first', $park['answer']);
        $this->assertSame("You can leave a vehicle overnight, but the resort doesn't say you may sleep in it. Up to 5 nights.", $park['text']);
        $this->assertSame('Only with permission', $this->row(['overnight' => ['lot' => 'ask'] + self::RV], 'overnight')['answer']);
        foreach (['park', 'ask', 'no'] as $lot) {
            $this->assertStringStartsNotWith('Yes', SkiCulture::quick('overnight', ['lot' => $lot] + self::RV, 'Test Hill'));
        }
        $this->assertStringStartsWith('Yes. Test Hill lets you stay overnight in an RV or camper van, with a booking, for up to 7 nights. It costs $49 a night (2026–27). The rule doesn\'t say you can sleep in an ordinary car, so ask first.', SkiCulture::quick('overnight', self::RV, 'Test Hill'));
    }

    public function testAnswersAreNotSaidTwice()
    {
        $no = fn (string $detail) => $this->row(['overnight' => ['lot' => 'no', 'detail' => $detail, 'source' => 'https://hill.com/p', 'checked' => '2026-12-30']], 'overnight');
        $this->assertSame(['No overnight parking in any lot', 'Vehicles are towed.'], array_values(array_intersect_key($no('No overnight parking in any lot. Vehicles are towed.'), ['answer' => 1, 'text' => 1])));
        $this->assertSame('No', $no('Vehicles are towed after 11 pm.')['answer']);
        $this->assertSame('Camping is not allowed in the lots', $no('Camping is not allowed in the lots. Ask at the desk.')['answer']);
        $parking = fn (string $detail) => $this->row(['parking' => ['cost' => 'free', 'detail' => $detail, 'source' => 'https://hill.com/p', 'checked' => '2026-12-30']], 'parking')['answer'];
        $this->assertSame('Free in most lots', $parking('Free in most lots. Lot A is paid.'));
        $this->assertSame('Free', $parking('Free shuttles run between the lots.'));
        $this->assertSame('Free', $parking('Shuttles between the areas are free too.'));
        $this->assertSame('The main lot is free', $parking('The main lot is free. Lot B is paid.'));
        $said = fn (string $detail) => SkiCulture::quick('uphill', ['allowed' => 'no', 'detail' => $detail] + self::UP, 'Test Hill');
        $this->assertSame("No, Test Hill doesn't allow uphill skiing.", $said('Uphill skiing is not allowed on the mountain.'));
        $this->assertSame("No, Test Hill doesn't allow uphill skiing. Uphill travel is banned, except on the Nordic trails.", $said('Uphill travel is banned, except on the Nordic trails.'));
        $this->assertSame("No, Test Hill doesn't allow uphill skiing. Only the Summer Road, to reach terrain outside it.", $said('No uphill travel inside the ski area. Only the Summer Road, to reach terrain outside it.'));
        // Feet get metres, and times one form.
        $this->assertSame('Vehicles up to 27 ft (8 m) are towed after 11 PM.', $no('Vehicles up to 27 ft are towed after 11 pm.')['text']);
        $this->assertSame('Towed from 2 AM to 7 AM for grooming, 150 m (490 ft) uphill.', $no('Towed from 2 a.m. to 7 a.m. for grooming, 150 m (490 ft) uphill.')['text']);
        $this->assertSame('Out by 7 AM. Dogs stay home.', $no('Out by 7 a.m. Dogs stay home.')['text']);
        $this->assertSame('Towed above 1,891 ft or 8.5 ft wide.', $no('Towed above 1,891 ft or 8.5 ft wide.')['text']);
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
        // Who may go is said when it isn't everyone with a ticket, and a suspension outweighs the policy.
        $answer = fn (array $more) => $this->row(['uphill' => $more + self::UP], 'uphill')['answer'];
        $this->assertSame('Allowed with limits, for season pass holders only', $answer(['only' => 'season']));
        $this->assertSame("Allowed with limits, with an uphill ticket (a lift ticket doesn't count)", $answer(['only' => 'uphill']));
        $this->assertSame('Allowed with limits, with a free uphill pass', $answer(['cost' => 'free']));
        $this->assertSame('Only with permission', $answer(['allowed' => 'ask']));
        $this->assertSame('Suspended when we checked, on Dec 30, 2026', $answer(['paused' => true]));
        // For three weeks: then the policy leads again.
        $this->assertStringStartsWith('Suspended', $this->row(['uphill' => ['paused' => true] + self::UP], 'uphill', '2027-01-20')['answer']);
        $this->assertStringStartsWith('Allowed', $this->row(['uphill' => ['paused' => true] + self::UP], 'uphill', '2027-01-21')['answer']);
        SkiCulture::use(['resorts' => ['hill' => ['uphill' => ['paused' => true] + self::UP]]]);
        $this->assertStringContainsString('It was suspended when we checked, on Dec 30, 2026.', SkiCulture::quick('uphill', SkiCulture::facts('hill', Carbon::parse('2027-02-15'))['uphill'], 'Test Hill'));
        // Suspended, it gives no hours or price; and every quick answer ends with the check to make.
        $this->assertStringNotContainsString('8:30', $this->row(['uphill' => ['paused' => true] + self::UP], 'uphill')['text']);
        $this->assertStringEndsWith('so check before every trip.', SkiCulture::quick('uphill', self::UP, 'Test Hill'));
        $this->assertSame('Permission', SkiCulture::listed(['skin' => ['allowed' => 'ask'] + self::UP])['up']['pass']);
        $this->assertSame('Suspended', SkiCulture::listed(['skin' => ['paused' => true] + self::UP])['up']['pass']);
        $this->assertStringStartsWith('Not when we checked, on Dec 30, 2026: Test Hill had suspended it.', SkiCulture::quick('uphill', ['paused' => true] + self::UP, 'Test Hill'));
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
        // And a price written into the words.
        $lot = ['parking' => ['cost' => 'free', 'detail' => 'The Main Lot is $20 a day. Shuttles run all day.', 'source' => 'https://hill.com/p', 'checked' => '2026-12-30']];
        $this->assertStringContainsString('$20', $this->row($lot, 'parking')['text']);
        $this->assertSame('Shuttles run all day.', $this->row($lot, 'parking', '2028-01-15')['text']);
        $this->assertStringNotContainsString('$', $this->row(['uphill' => ['when' => 'Tuesdays, $10 at the door'] + self::UP], 'uphill', '2028-01-15')['text']);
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
        // One that runs for days stays to its last.
        $skim['skim']['ends'] = '2027-04-12';
        $this->assertSame('Slush Cup, Apr 10 to 12, 2027', $this->row($skim, 'skim', '2027-04-12')['answer']);
        $this->assertNull($this->row($skim, 'skim', '2027-04-13'));
        $usual = $this->row(['skim' => ['name' => 'Slush Cup', 'usual' => 'early April', 'source' => 'https://hill.com/e', 'checked' => '2026-12-30']], 'skim');
        $this->assertSame('Usually early April.', $usual['text']);
    }

    public function testMapHostelsStayApartFromConfirmedOnes()
    {
        $stay = ['name' => 'Snow Bunk', 'kind' => 'hostel', 'by' => 'own', 'miles' => 4, 'winter' => true, 'source' => 'https://snowbunk.com', 'checked' => '2026-12-30'];
        SkiCulture::use(['resorts' => ['hill' => ['stays' => [$stay]]]], ['checked' => '2026-12-30', 'resorts' => ['hill' => [
            ['name' => 'The Snow Bunk Hostel', 'miles' => 4.1], ['name' => 'Old Mill Hostel', 'miles' => 9.6, 'url' => 'https://oldmill.com']]]]);
        $c = SkiCulture::summary('hill', Carbon::parse('2027-01-15'));
        $this->assertSame(['Snow Bunk'], array_column(collect($c['rows'])->firstWhere('key', 'stays')['links'], 'name'));
        $this->assertSame('hostel, about 4 miles (6 km) away.', collect($c['rows'])->firstWhere('key', 'stays')['links'][0]['text']);
        $this->assertSame([['name' => 'Old Mill Hostel', 'miles' => 9.6, 'url' => 'https://oldmill.com', 'away' => 'about 10 miles (16 km) away']], $c['map']);
    }

    /** The data file itself: every fact sourced, dated and complete, the way apply-culture.py lets them in. */
    public function testTheDataIsSound()
    {
        $all = SkiCulture::all();
        $this->assertGreaterThan(200, count($all['resorts']));
        // Links to unchecked hostels go to the map only: some of the websites it names now belong to someone else.
        foreach (SkiCulture::hostels()['resorts'] as $slug => $near) {
            foreach ($near as $h) {
                $this->assertMatchesRegularExpression('#^https://www\.openstreetmap\.org/(node|way|relation)/\d+$#', $h['url'] ?? 'https://www.openstreetmap.org/node/1', $slug);
            }
        }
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
            $up = ($facts['uphill']['when'] ?? '') . ' | ' . ($facts['uphill']['detail'] ?? '');
            $this->assertDoesNotMatchRegularExpression('/\b(is|are|now|currently) open\b|\bopen (today|now|daily)\b|^opens?\b|\b(trails?|routes?|uphill|access|track) opens?\b/i', $up, "{$slug}: uphill is a policy, never open");
        }
    }
}
