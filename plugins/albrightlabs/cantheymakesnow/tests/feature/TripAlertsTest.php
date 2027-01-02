<?php

use Carbon\Carbon;
use AlbrightLabs\CanTheyMakeSnow\Classes\LiftHours;
use AlbrightLabs\CanTheyMakeSnow\Classes\NightSkiing;
use AlbrightLabs\CanTheyMakeSnow\Classes\Passes;
use AlbrightLabs\CanTheyMakeSnow\Classes\SeasonStatus;
use AlbrightLabs\CanTheyMakeSnow\Classes\TripFacts;
use AlbrightLabs\CanTheyMakeSnow\Models\Resort;
use AlbrightLabs\CanTheyMakeSnow\Models\Subscriber;
use AlbrightLabs\CanTheyMakeSnow\Models\Subscription;

require_once __DIR__ . '/SiteTestCase.php';

/** Trip watch, from the form on the trip planner to the day it's deleted. */
class TripAlertsTest extends SiteTestCase
{
    /** Every email sent, as [subject, text, html, message]. */
    private array $sent = [];

    public function setUp(): void
    {
        parent::setUp();
        Resort::query()->update(['is_enabled' => false]);
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Mail\Events\MessageSending::class, function ($e) {
            $this->sent[] = [$e->message->getSubject(), (string) $e->message->getTextBody(), (string) $e->message->getHtmlBody(), $e->message];
        });
        SeasonStatus::use(['resorts' => ['test-peak' => ['opens' => '2026-11-27', 'closes' => '2027-04-11', 'source' => 'https://example.com'], 'test-ridge' => ['opens' => '2026-12-05', 'closes' => '2027-02-15', 'source' => 'https://example.com']]]);
        LiftHours::use(['resorts' => ['test-peak' => ['weekday' => ['open' => '09:00', 'close' => '16:00'], 'days' => ['mon', 'wed', 'thu', 'fri', 'sat', 'sun']]]]);
        NightSkiing::use(['resorts' => ['test-peak' => ['schedule' => [['days' => ['sat', 'sun'], 'close' => '21:00']]]], 'none' => ['test-ridge' => ['checked' => '2026-12-28']]]);
        Passes::useSeasons([[
            'season' => '2026-27', 'starts' => '2026-10-01', 'ends' => '2027-10-31',
            'passes' => [['id' => 'ikon', 'name' => 'Ikon Pass', 'operator' => 'Alterra', 'url' => 'https://example.com', 'checkedOn' => '2026-12-18',
                'products' => [['id' => 'ikon', 'name' => 'Ikon Pass', 'url' => 'https://example.com'], ['id' => 'ikon-base', 'name' => 'Ikon Base Pass', 'url' => 'https://example.com']],
                'resorts' => [['slug' => 'test-peak', 'name' => 'Test-peak', 'state' => 'VT', 'source' => 'https://example.com',
                    'access' => ['ikon' => ['days' => 'unlimited', 'blackouts' => []], 'ikon-base' => ['days' => 5, 'blackouts' => [['2027-02-13', '2027-02-14']], 'reservations' => true]]]]]],
        ]]);
    }

    public function tearDown(): void
    {
        SeasonStatus::use(null);
        LiftHours::use(null);
        NightSkiing::use(null);
        Passes::useSeasons(null);
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function clock(string $local, string $zone = 'America/New_York'): void
    {
        Carbon::setTestNow(Carbon::parse($local, $zone));
    }

    /** A resort with a rating for each of the days ahead ([date => rating]), checked just now (or $hours ago). */
    private function rated(string $slug, array $days, float $hours = 0, float $lon = -72.78, string $zone = 'America/New_York', string $state = 'VT', float $lat = 44.53): Resort
    {
        $resort = Resort::where('slug', $slug)->first();
        if (!$resort) {
            $resort = new Resort();
            $resort->fill(['name' => ucfirst($slug), 'slug' => $slug, 'state' => $state, 'lat' => $lat, 'lon' => $lon, 'is_enabled' => true]);
            $resort->save();
        }
        $verdict = ['days' => array_map(fn ($date, $r) => ['date' => $date, 'rating' => $r, 'score' => \AlbrightLabs\CanTheyMakeSnow\Classes\DayVerdict::SCORES[$r], 'early' => false, 'new' => $r === 'powder' ? 8.0 : 0.0, 'kinds' => [],
            'reason' => ['kind' => 'snow', 'f' => "{$r} in inches", 'c' => "{$r} in cm"]], array_keys($days), $days)];
        $resort->newQuery()->whereKey($resort->id)->update(['time_zone' => $zone, 'last_checked_at' => now()->subMinutes((int) ($hours * 60)), 'last_verdict' => json_encode($verdict)]);
        return $resort->fresh();
    }

    private function ajax(string $handler, array $data, string $url = '/trip-planner')
    {
        foreach (['subscribe', 'lookup'] as $limit) {
            foreach (['', ':hour', ':day'] as $part) {
                \Illuminate\Support\Facades\RateLimiter::clear("ctms:{$limit}{$part}:127.0.0.1");
            }
        }
        return $this->post($url, $data, ['X-AJAX-HANDLER' => 'Alerts::' . $handler, 'X-Requested-With' => 'XMLHttpRequest'])->assertStatus(200);
    }

    private function signUp(array $data = []): array
    {
        return array_intersect_key($this->ajax('onSubscribeTrip', $data + ['email' => 'skier@example.test', 'from' => '2027-02-13', 'to' => '2027-02-16', 'where' => 'resorts', 'resorts' => 'test-peak', 'units' => 'f', 'website' => ''])->json(), ['ok' => 1, 'message' => 1]);
    }

    /** Press the button in the confirmation email. */
    private function confirm(?Subscription $sub = null)
    {
        $sub = $sub ?? Subscription::trips()->orderByDesc('id')->first();
        $response = $this->post(str_replace(url('/'), '', $sub->confirmUrl()));
        $this->sent = [];
        return $response;
    }

    /** Run the hourly job; returns the subjects it sent. */
    private function hourly(array $options = []): array
    {
        $this->sent = [];
        $this->assertSame(0, Artisan::call('ctms:send-trips', $options), Artisan::output());
        $this->assertStringNotContainsString('failed', Artisan::output());
        return array_column($this->sent, 0);
    }

    public function testWhatsKnownNow()
    {
        $this->clock('2027-01-01 12:00');
        $this->rated('test-peak', []);
        $this->rated('test-ridge', [], 0, -72.6);
        $look = fn (array $data) => $this->ajax('onTripLook', $data + ['from' => '2027-02-13', 'to' => '2027-02-16', 'where' => 'resorts', 'resorts' => 'test-peak,test-ridge', 'passes' => 'ikon-base', 'units' => 'f'])->json();
        $text = fn (string $html) => str_replace("\u{2060}", '', html_entity_decode(trim(preg_replace('/\s+/u', ' ', strip_tags(str_replace('<', ' <', $html))))));
        $answer = $look([]);
        $this->assertTrue($answer['ok']);
        $said = $text($answer['html']);
        foreach (['Feb 13–16', 'No forecast reaches that far yet. The first one comes on Saturday, February 6 .',
            // (Tuesday the 16th isn't a day Peak runs, but it's in the holiday week.)
            'It usually runs Wed to Mon, and may open Feb 16 for the holiday: check first. Planned last day: Apr 11.', 'Ikon Base Pass: covers Feb 15–16. Blacked out Feb 13–14. Reservations needed.',
            'Likely busy every day (Presidents’ week).', 'Until 9 PM Feb 13–14. None Feb 15–16.',
            'Closed Feb 16: its planned last day is Feb 15.', 'Not on your Ikon Base Pass.', 'None that we could find.', 'a last word on Friday, February 12', 'on February 17'] as $words) {
            $this->assertStringContainsString($words, $said);
        }
        $this->assertStringContainsString('name="resorts" value="test-peak,test-ridge"', $answer['html']);
        $this->assertStringNotContainsString('verdict-pill', $answer['html'], 'No ratings this far out');

        // Near a place: the nearest first, those closed then named and left out, and only what's on their passes when they ask.
        $near = $look(['where' => 'near', 'place' => 'Test-peak, VT', 'within' => '50', 'from' => '2027-03-05', 'to' => '2027-03-07']);
        $said = $text($near['html']);
        $this->assertStringContainsString('near Test-peak, VT', $said);
        $this->assertStringContainsString("2 resorts within 50 miles ( 80 km ) : here's the nearest. Left out, as they're closed on all your days: Test-ridge.", $said);
        $this->assertStringNotContainsString('value="test-', $near['html'], 'The watch keeps the place, sealed');
        $this->assertStringContainsString('One resort within 50 miles ( 80 km ) on your passes.', $text($look(['where' => 'near', 'place' => 'Test-peak, VT', 'within' => '50', 'pass_only' => '1'])['html']));
        $none = $look(['where' => 'near', 'place' => 'Test-peak, VT', 'within' => '50', 'from' => '2027-05-08', 'to' => '2027-05-09'])['html'];
        $this->assertStringContainsString('None of the 2 resorts within 50 miles ( 80 km ) plans to be open on your days. Closed then: Test-peak, Test-ridge.', $text($none));
        $this->assertStringNotContainsString('<form', $none, 'Nothing to watch');
        // No pass saved: no row about passes, and a word on adding them.
        $this->assertStringContainsString('Add your passes above', $text($look(['passes' => ''])['html']));

        // What can't be looked up says why.
        foreach ([['from' => '2027-02-16', 'to' => '2027-02-13'], ['to' => '2027-02-28'], ['from' => '2026-12-31'], ['from' => ''], ['from' => '2027-06-10', 'to' => '2027-06-12'], ['resorts' => 'nowhere'], ['resorts' => ''], ['where' => 'near', 'place' => ''], ['where' => 'near', 'area' => 'forged']] as $bad) {
            $answer = $look($bad);
            $this->assertSame([false, true], [$answer['ok'], strlen($answer['message']) > 10], json_encode($bad));
        }
        // A week away or less: the ratings there are.
        $this->clock('2027-02-09 12:00');
        $this->rated('test-peak', ['2027-02-13' => 'good', '2027-02-14' => 'powder']);
        $soon = $look([]);
        $this->assertStringContainsString('The forecast reaches Feb 13–14 so far.', $text($soon['html']));
        $this->assertMatchesRegularExpression('#data-rating="good".*?Sat Good#s', $soon['html']);
        $this->assertStringContainsString('No fresh forecast just now.', $text($soon['html']), 'for the other one');
        $this->assertStringContainsString("A first look this evening, an email if a day's rating changes, and a last word on Friday, February 12. We delete the trip on February 17.", $text($soon['html']));
        // From here the only evening left is the last one.
        $this->clock('2027-02-11 20:30');
        $this->assertStringContainsString('One email, tomorrow evening: the last word before you go.', $text($look([])['html']));
        // Tonight is too late to write about tomorrow.
        $this->clock('2027-02-12 20:30');
        $this->assertStringContainsString("too soon for an email", $text($look([])['html']));
        $this->assertFalse($this->signUp()['ok']);
    }

    /** Confirm, first look, no change, a wobble, a gap, a change, the last word, the trip, and gone. */
    public function testTheWholeLifeOfATrip()
    {
        $this->clock('2027-01-02 12:00');
        $days = fn (array $r) => array_combine(array_slice(['2027-02-13', '2027-02-14', '2027-02-15', '2027-02-16'], 0, count($r)), $r);
        $this->rated('test-peak', []);
        $this->rated('test-ridge', [], 0, -72.6);
        $answer = $this->signUp(['resorts' => 'test-peak,test-ridge', 'passes' => 'ikon-base']);
        $this->assertSame(['ok' => true, 'message' => 'Almost done. Check skier@example.test for a link to confirm.'], $answer);
        $this->assertSame('Confirm your alerts for your trip to Test-peak, VT and Test-ridge, VT, Feb 13–16', $this->sent[0][0]);
        $this->assertStringContainsString('a first look when the forecast reaches your days', $this->sent[0][1]);
        $this->assertStringContainsString('This link works for 7 days.', $this->sent[0][1]);
        $sub = Subscription::trips()->first();
        $this->assertSame(['test-peak', 'test-ridge'], $sub->tripSlugs());
        $this->assertSame('America/New_York', $sub->trip_zone);
        $this->assertSame('ikon-base', $sub->passes);

        // Not confirmed: nothing goes out, whatever the day.
        $this->clock('2027-02-06 17:15');
        $this->rated('test-peak', $days(['good']));
        $this->assertSame([], $this->hourly());
        $this->clock('2027-01-02 13:00');
        $this->get(str_replace(url('/'), '', $sub->confirmUrl()))->assertSee('Confirm alerts')->assertSee('your trip to Test-peak, VT and Test-ridge, VT, Feb 13–16');
        $this->confirm()->assertRedirect("alerts/manage/{$sub->subscriber->token}?confirmed=trip-{$sub->id}");

        // Five weeks early, and the evening before the forecast reaches it: nothing.
        $this->assertSame([], $this->hourly());
        $this->clock('2027-02-05 17:15');
        $this->assertSame([], $this->hourly());
        // The first look: a week before, at 5 PM there; not at noon, and once.
        $this->clock('2027-02-06 12:15');
        $this->rated('test-peak', $days(['good']));
        $this->rated('test-ridge', $days(['fair']));
        $this->assertSame([], $this->hourly());
        $this->clock('2027-02-06 17:15');
        $this->assertSame(['First look at your trip: Test-peak, Good on Saturday'], $this->hourly());
        [, $text, $html, $message] = $this->sent[0];
        foreach (['Feb 13–16, at Test-peak and Test-ridge', 'Sat, Feb 13: Good. good in inches', 'Feb 14–16: no forecast yet', 'Ikon Base Pass: covers Feb 15–16. Blacked out Feb 13–14. Reservations needed.', 'Not on your Ikon Base Pass.'] as $words) {
            $this->assertStringContainsString($words, $text);
        }
        $this->assertStringNotContainsString('What changed', $text);
        $this->assertMatchesRegularExpression('#/compare\?r=test-peak,test-ridge&(amp;)?utm_source=email#', $html);
        $this->assertStringContainsString('<h1', $html);
        $this->assertDoesNotMatchRegularExpression('#\*\*|&lt;(td|span|table)|&amp;nbsp|<(pre|code)#', $html);
        $this->assertDoesNotMatchRegularExpression('#<(td|span|table|p)\b#', $text);
        $this->assertStringContainsString('alerts/unsubscribe-now/' . $sub->subscriber->token, $message->getHeaders()->get('List-Unsubscribe')->getBodyAsString());
        $this->assertSame('List-Unsubscribe=One-Click', $message->getHeaders()->get('List-Unsubscribe-Post')->getBodyAsString());
        $this->assertStringContainsString('/alerts/manage/' . $sub->subscriber->token, $html);
        $this->clock('2027-02-06 18:15');
        $this->assertSame([], $this->hourly());

        // Sunday's first rating, and nothing else: no email. Then a wobble of one step: none either.
        $this->clock('2027-02-07 17:15');
        $this->rated('test-peak', $days(['good', 'good']));
        $this->rated('test-ridge', $days(['fair', 'fair']));
        $this->assertSame([], $this->hourly());
        $this->clock('2027-02-08 17:15');
        $this->rated('test-peak', $days(['fair', 'good', 'good']));
        $this->rated('test-ridge', $days(['fair', 'fair']));
        $this->assertSame([], $this->hourly());
        // Both forecasts hours old at 5 PM: not a change, and not "looked at" either. Back at 6 PM, as they were.
        $this->clock('2027-02-09 17:15');
        foreach (['test-peak', 'test-ridge'] as $slug) {
            Resort::where('slug', $slug)->update(['last_checked_at' => now()->subHours(9)]);
        }
        $this->assertSame([], $this->hourly());
        $this->assertSame('2027-02-08', $sub->fresh()->tripState()['checked']);
        $this->clock('2027-02-09 18:15');
        $this->rated('test-peak', $days(['good', 'good', 'good', 'fair']));
        $this->assertSame([], $this->hourly());
        $this->assertSame('2027-02-09', $sub->fresh()->tripState()['checked']);
        // Sunday falls two steps: told that evening, with what it was first, in the email's own units.
        $sub->subscriber->forceFill(['units' => 'c'])->save();
        $this->clock('2027-02-10 17:15');
        $this->rated('test-peak', $days(['good', 'poor', 'good', 'closed']));
        $this->rated('test-ridge', $days(['fair', 'fair', 'fair', 'closed']));
        $this->assertSame(['Your trip: Test-peak is now Poor on Sunday, was Good, and 1 more change'], $this->hourly());
        $text = $this->sent[0][1];
        $this->assertLessThan(strpos($text, '### Test-peak, VT'), strpos($text, 'Sunday, Feb 14: Test-peak is now Poor, was Good. poor in cm'));
        $this->assertStringContainsString('Tuesday, Feb 16: Test-peak is now Closed, was Fair', $text);
        $this->assertStringNotContainsString('inches', $text);
        $this->clock('2027-02-11 17:15');
        $this->assertSame([], $this->hourly());
        // The last word, the evening before, whatever's changed. Then nothing, though everything changes.
        $this->clock('2027-02-12 16:59');
        $this->rated('test-peak', $days(['powder', 'poor', 'good', 'closed']));
        $this->assertSame([], $this->hourly());
        $this->clock('2027-02-12 20:15');
        $this->assertSame(['Last word on your trip: Test-peak, Powder tomorrow'], $this->hourly());
        $this->assertStringContainsString('Saturday, Feb 13: Test-peak is now Powder, was Good', $this->sent[0][1]);
        foreach (['2027-02-13 17:15', '2027-02-14 17:15', '2027-02-16 17:15'] as $on) {
            $this->clock($on);
            $this->rated('test-peak', $days(['poor', 'powder', 'poor', 'powder']));
            $this->assertSame([], $this->hourly());
            $this->assertNotNull($sub->fresh());
        }
        // Over: the watch goes the day after. The address, with nothing left, by the usual rules.
        $this->clock('2027-02-17 00:15');
        $this->assertSame([], $this->hourly());
        $this->assertSame(0, Subscription::count());
        $this->assertSame(1, Subscriber::count());
        $this->assertSame([0, 1, 0], Subscription::prunePending());
        $this->assertSame(0, Subscriber::count());
    }

    public function testConfirmedOnceTheForecastIsThere()
    {
        // Four days before: the first look that evening. The link works until it's too late to write.
        $this->clock('2027-02-09 11:00');
        $this->rated('test-peak', ['2027-02-13' => 'good', '2027-02-14' => 'fair', '2027-02-15' => 'poor']);
        $this->assertTrue($this->signUp()['ok']);
        $this->assertStringContainsString('This link works for 3 days.', $this->sent[0][1]);
        $sub = Subscription::trips()->first();
        $link = str_replace(url('/'), '', $sub->confirmUrl());
        $this->clock('2027-02-12 20:01');
        $this->post($link)->assertRedirect('alerts?expired=1');
        $this->assertNull($sub->fresh()->confirmed_at);
        $this->clock('2027-02-09 11:10');
        $this->confirm()->assertRedirect();
        $this->assertSame([], $this->hourly());
        $this->clock('2027-02-09 17:15');
        $this->rated('test-peak', ['2027-02-13' => 'good', '2027-02-14' => 'fair', '2027-02-15' => 'poor']);
        $this->assertSame(['First look at your trip: Test-peak, Good on Saturday'], $this->hourly());
        $this->assertMatchesRegularExpression('#/resorts/test-peak\?utm_source=email[^"]*\#should-i-go"[^>]*>See the forecast#', $this->sent[0][2], 'One resort: nothing to compare');
        // A mail server that refuses is tried again the next hour.
        $this->clock('2027-02-10 17:15');
        $this->rated('test-peak', ['2027-02-13' => 'poor', '2027-02-14' => 'fair']);
        $refuse = true;
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Mail\Events\MessageSending::class, function () use (&$refuse) {
            if ($refuse) {
                throw new \RuntimeException('no');
            }
        });
        Artisan::call('ctms:send-trips');
        $refuse = false;
        $this->clock('2027-02-10 18:15');
        $this->assertSame(['Your trip: Test-peak is now Poor on Saturday, was Good'], $this->hourly());
    }

    public function testItNeverPassesForAnotherAlert()
    {
        $this->clock('2027-01-14 17:15'); // a Thursday
        $near = ['where' => 'near', 'place' => 'Test-peak, VT', 'within' => '100', 'resorts' => '', 'from' => '2027-01-20', 'to' => '2027-01-22'];
        $week = array_fill_keys(array_map(fn ($d) => "2027-01-{$d}", range(14, 20)), 'powder');
        $peak = $this->rated('test-peak', $week);
        Resort::whereKey($peak->id)->update(['last_storm_in' => 20, 'last_storm_start' => now()->addHours(5), 'last_storm_end' => now()->addHours(20), 'last_daily' => json_encode(array_map(fn ($d) => ['date' => $d, 'smHours' => 10, 'snowIn' => 5.0], array_keys($week)))]);
        $this->assertTrue($this->signUp($near)['ok']);
        $this->confirm();
        $trip = Subscription::trips()->first();
        $this->assertSame([false, true, false], [$trip->isArea(), $trip->isTrip(), $trip->isPassNews()]);
        $this->assertSame([0, 1, 1], [Subscription::areas()->count(), Subscription::trips()->count(), Subscription::active()->count()]);
        $this->assertSame('your trip near Test-peak, VT, Jan 20–22', $trip->placeLabel());
        $this->assertFalse((bool) $trip->powder);
        foreach (['ctms:send-alerts' => ['--force' => true], 'ctms:send-weekend' => ['--force' => true], 'ctms:send-good-days' => ['--force' => true], 'ctms:send-pass-news' => ['--dry-run' => true]] as $command => $options) {
            $this->sent = [];
            $this->assertSame(0, Artisan::call($command, $options), $command);
            $this->assertSame([], $this->sent, $command);
        }
        // Its place isn't an area alert's: one asked for there is its own, and has its three places.
        $area = $this->ajax('onSubscribeArea', ['email' => 'skier@example.test', 'place' => 'Test-peak, VT', 'radius' => 100, 'powder' => 1, 'powder_threshold_in' => 6], '/alerts')->json();
        $this->assertTrue($area['ok']);
        $this->assertSame(1, Subscription::areas()->count());
        $this->assertSame(2, Subscription::count());
        $this->assertNull(Subscription::areas()->first()->trip_from);
        Subscription::areas()->first()->confirm();
        $this->sent = [];
        Artisan::call('ctms:send-alerts', ['--force' => true]);
        $this->assertCount(1, $this->sent, 'the area alert, as ever');
        $this->assertStringContainsString('Powder near Test-peak', $this->sent[0][0]);
        // And the trip's own email is the trip's.
        $this->assertSame(['First look at your trip: Test-peak, Powder on Wednesday'], $this->hourly());
        $this->assertStringContainsString('within 100 miles of Test-peak, VT', $this->sent[0][1]);

        // The manage page: each in its own section, and saving the alerts leaves the trip alone.
        $token = $trip->subscriber->token;
        $page = $this->get("/alerts/manage/{$token}")->assertStatus(200)->assertSee('Trip near Test-peak, VT')->assertSee('Resorts near Test-peak, VT')->getContent();
        $this->assertSame(1, substr_count($page, 'Units in emails'));
        $this->assertStringNotContainsString("subs[{$trip->id}]", $page);
        $this->ajax('onSave', ['token' => $token, 'units' => 'f', 'subs' => [$trip->id => ['powder' => 1, 'weekend' => 1, 'good' => 1, 'good_days' => ['sat']]]], "/alerts/manage/{$token}");
        $this->assertSame([false, false, null], [(bool) $trip->fresh()->powder, (bool) $trip->fresh()->weekend, $trip->fresh()->good_days]);
        // Nothing else on: still not "No alerts yet", and units have a home.
        Subscription::areas()->delete();
        $page = $this->get("/alerts/manage/{$token}")->assertDontSee('No alerts yet')->getContent();
        $this->assertSame(1, substr_count($page, 'Units in emails'));
    }

    public function testNearATownTheBestAreShown()
    {
        $this->clock('2027-02-06 17:15');
        $ratings = ['a' => 'good', 'b' => 'fair', 'c' => 'fair', 'd' => 'fair', 'e' => 'fair', 'f' => 'poor'];
        foreach (array_keys($ratings) as $i => $k) {
            $this->rated("hill-{$k}", ['2027-02-13' => $ratings[$k]], 0, -72.78 + $i * 0.2);
        }
        $this->rated('far-hill', ['2027-02-13' => 'powder'], 0, -60.0);
        $this->assertTrue($this->signUp(['where' => 'near', 'place' => 'Hill-a, VT', 'within' => '100', 'resorts' => ''])['ok']);
        $this->confirm();
        $this->assertSame(['First look at your trip: Hill-a, Good on Saturday'], $this->hourly());
        $this->assertStringContainsString('The best 4 of 6 resorts with a forecast.', $this->sent[0][1]);
        preg_match_all('/^### (\S+), VT \(\d+ mi\)/m', $this->sent[0][1], $m);
        $this->assertSame(['Hill-a', 'Hill-b', 'Hill-c', 'Hill-d'], $m[1], 'Best first, then the nearest');
        // F, which we never named, turns Powder: a step better than A's Good, so it has to last. Then it's news, and it leads.
        foreach (['2027-02-07 17:15' => [], '2027-02-08 17:15' => ['Your trip: Hill-f is now Powder on Saturday'], '2027-02-09 17:15' => []] as $on => $subjects) {
            $this->clock($on);
            foreach (['f' => 'powder'] + $ratings as $k => $rating) {
                $this->rated("hill-{$k}", ['2027-02-13' => $rating]);
            }
            $this->assertSame($subjects, $this->hourly(), $on);
            if ($subjects) {
                $this->assertStringContainsString('Saturday, Feb 13: Hill-f is now Powder, better than the others we told you about', $this->sent[0][1]);
                preg_match_all('/^### (\S+), VT/m', $this->sent[0][1], $m);
                $this->assertSame(['Hill-f', 'Hill-a', 'Hill-b', 'Hill-c'], $m[1]);
            }
        }
    }

    public function testThreeTripsAnAddress()
    {
        $this->clock('2027-01-02 12:00');
        $this->rated('test-peak', []);
        foreach (['13', '14', '15', '16'] as $day) {
            \Illuminate\Support\Facades\RateLimiter::clear('ctms:mailto:' . sha1('skier@example.test'));
            $this->assertTrue($this->signUp(['from' => "2027-02-{$day}", 'to' => "2027-02-{$day}"])['ok']);
        }
        // The same one again is the same watch.
        $this->signUp(['from' => '2027-02-16', 'to' => '2027-02-16', 'passes' => 'ikon']);
        $this->assertSame(4, Subscription::trips()->count());
        $subs = Subscription::trips()->orderBy('id')->get()->all();
        $fourth = array_pop($subs);
        $this->assertSame('ikon', $fourth->passes);
        foreach ($subs as $sub) {
            $this->confirm($sub);
        }
        // A fourth waits until one goes; its link still works then.
        $token = $fourth->subscriber->token;
        $this->confirm($fourth)->assertRedirect("alerts/manage/{$token}?trips=full");
        $this->assertSame(3, Subscription::active()->trips()->count());
        $this->get("/alerts/manage/{$token}?trips=full")->assertSee('You already have three trips')->assertSee('Trip to');
        // A fifth, asked for now: their manage link, saying so; and the same answer on the page as ever.
        \Illuminate\Support\Facades\RateLimiter::clear('ctms:mailto:' . sha1('skier@example.test'));
        $this->assertSame('Almost done. Check skier@example.test for a link to confirm.', $this->signUp(['from' => '2027-03-01', 'to' => '2027-03-02'])['message']);
        $this->assertStringContainsString('this address already has 3, the most we allow', $this->sent[0][1]);
        $this->assertSame(4, Subscription::trips()->count());
        // One they have already.
        \Cache::flush();
        $this->sent = [];
        $this->signUp(['from' => '2027-02-13', 'to' => '2027-02-13']);
        $this->assertStringContainsString('your trip to Test-peak, VT, Feb 13**, which this address already gets', str_replace("\n", ' ', $this->sent[0][1]));
        $page = $this->ajax('onRemove', ['token' => $token, 'id' => $subs[0]->id], "/alerts/manage/{$token}")->getContent();
        $this->assertStringContainsString('Removed.', $page);
        $this->confirm($fourth)->assertRedirect("alerts/manage/{$token}?confirmed=trip-{$fourth->id}");
        $this->assertSame(3, Subscription::active()->trips()->count());

        // Two due the same evening are one email.
        $this->clock('2027-02-07 17:15');
        $this->rated('test-peak', ['2027-02-14' => 'good']);
        $this->assertSame(['First look at your trip: Test-peak, Good on Sunday'], $this->hourly());
        $this->clock('2027-02-09 17:15');
        $this->rated('test-peak', ['2027-02-14' => 'poor', '2027-02-15' => 'fair', '2027-02-16' => 'good']);
        $this->assertSame(['Your trips: Test-peak is now Poor on Sunday, was Good (Feb 14) · Test-peak, Fair on Monday (Feb 15) · Test-peak, Good on Tuesday (Feb 16)'], $this->hourly());
        $this->assertSame(1, Subscriber::count());
    }

    public function testChangingATripsDays()
    {
        $this->clock('2027-02-06 12:00');
        $this->rated('test-peak', ['2027-02-13' => 'good']);
        $this->signUp();
        $this->confirm();
        $sub = Subscription::trips()->first();
        $this->clock('2027-02-06 17:15');
        $this->assertCount(1, $this->hourly());
        $token = $sub->subscriber->token;
        $save = fn (string $from, string $to) => $this->ajax('onSaveTrips', ['token' => $token, 'trips' => [$sub->id => ['from' => $from, 'to' => $to]], 'units' => 'c'], "/alerts/manage/{$token}")->getContent();
        $this->get("/alerts/manage/{$token}")->assertSee("We'll write if a day's rating changes, and the last word on Friday, Feb 12.")->assertSee('We delete this trip on Wednesday, Feb 17.');
        // The same days: nothing starts over. Days that can't be: said, and nothing changed.
        $this->assertStringContainsString('Saved.', $save('2027-02-13', '2027-02-16'));
        $this->assertSame('first', $sub->fresh()->tripState()['stage']);
        $this->assertStringContainsString('wasn&#039;t changed. The last day is before the first.', html_entity_decode($save('2027-02-16', '2027-02-13'), ENT_NOQUOTES) ?: '');
        $this->assertSame(['2027-02-13', '2027-02-16'], $sub->fresh()->tripDates());
        $this->assertSame('c', $sub->subscriber->fresh()->units);
        // New days: a new first look, when they come into range; and not a second email today.
        $save('2027-02-12', '2027-02-14');
        $this->assertSame(['sent' => '2027-02-06'], $sub->fresh()->tripState());
        $this->rated('test-peak', ['2027-02-12' => 'fair', '2027-02-13' => 'good']);
        $this->assertSame([], $this->hourly());
        $this->clock('2027-02-07 17:15');
        $this->rated('test-peak', ['2027-02-12' => 'fair', '2027-02-13' => 'good']);
        $this->assertSame(['First look at your trip: Test-peak, Good on Saturday'], $this->hourly());
        $save('2027-03-20', '2027-03-22');
        $this->get("/alerts/manage/{$token}")->assertSee('The first look comes on Saturday, Mar 13');
        $this->clock('2027-02-16 17:15');
        $this->assertSame([], $this->hourly());
        $this->assertNotNull($sub->fresh());
        // Changed on the manage page while the evening's run has it in hand: what it remembers is for the old days, so it's dropped.
        $old = $sub->fresh();
        $save('2027-03-21', '2027-03-22');
        $remember = new \ReflectionMethod(\AlbrightLabs\CanTheyMakeSnow\Console\SendTrips::class, 'remember');
        $remember->invoke(new \AlbrightLabs\CanTheyMakeSnow\Console\SendTrips(), $old, ['stage' => 'first']);
        $this->assertArrayNotHasKey('stage', $sub->fresh()->tripState());
        // Someone else's token changes nothing of theirs.
        $other = $this->subscriber(['email' => 'other@example.test', 'confirmed_at' => now()]);
        $this->ajax('onSaveTrips', ['token' => $other->token, 'trips' => [$sub->id => ['from' => '2027-03-01', 'to' => '2027-03-02']]], "/alerts/manage/{$token}");
        $this->assertSame(['2027-03-21', '2027-03-22'], $sub->fresh()->tripDates());
    }

    public function testStoppingAndResortsThatGo()
    {
        $this->clock('2027-02-05 12:00');
        $this->rated('test-peak', []);
        $this->rated('test-ridge', [], 0, -72.6);
        $this->signUp(['resorts' => 'test-peak,test-ridge']);
        $this->confirm();
        $sub = Subscription::trips()->first();
        // A resort taken off the site: the other is still watched.
        Resort::where('slug', 'test-peak')->update(['is_enabled' => false]);
        $this->clock('2027-02-06 17:15');
        $this->rated('test-ridge', ['2027-02-13' => 'fair']);
        $this->get("/alerts/manage/{$sub->subscriber->token}")->assertSee('One resort you picked is no longer on this site');
        $this->assertSame(['First look at your trip: Test-ridge, Fair on Saturday'], $this->hourly());
        $this->assertSame('your trip to Test-ridge, VT, Feb 13–16', $sub->fresh()->placeLabel());
        // Both: nothing to say, and nothing breaks.
        Resort::query()->update(['is_enabled' => false]);
        $this->clock('2027-02-12 17:15');
        $this->assertSame([], $this->hourly());
        Resort::query()->update(['is_enabled' => true]);
        $this->rated('test-ridge', ['2027-02-13' => 'good']);
        // One click stops it, like every alert.
        $this->post('/alerts/unsubscribe-now/' . $sub->subscriber->token)->assertStatus(200);
        $this->assertSame([], $this->hourly());
        // Its trip over, the watch goes all the same; the address 30 days after they stopped.
        $this->clock('2027-02-17 09:15');
        $this->hourly();
        $this->assertSame([0, 1], [Subscription::count(), Subscriber::count()]);
        $this->clock('2027-03-15 09:15');
        $this->assertSame([0, 0, 1], Subscription::prunePending());
    }

    public function testJapanNewYearAndTheClocksGoingForward()
    {
        // Japan: its evening, its days. 5:15 PM on December 23 there is 3:15 AM in New York.
        $this->clock('2026-12-01 12:00');
        $this->rated('test-peak', [], 0, 140.7, 'Asia/Tokyo', 'HK', 42.8);
        $this->assertTrue($this->signUp(['from' => '2026-12-30', 'to' => '2027-01-02'])['ok']);
        $this->assertSame('Asia/Tokyo', Subscription::trips()->first()->trip_zone);
        $this->assertSame('Confirm your alerts for your trip to Test-peak, Hokkaido, Dec 30–Jan 2', $this->sent[0][0]);
        $this->confirm();
        $this->clock('2026-12-23 17:15', 'Asia/Tokyo');
        $this->rated('test-peak', ['2026-12-30' => 'powder']);
        $this->assertSame(['First look at your trip: Test-peak, Powder on Wednesday'], $this->hourly());
        $this->clock('2026-12-29 17:15', 'Asia/Tokyo');
        $this->rated('test-peak', ['2026-12-30' => 'powder', '2026-12-31' => 'good', '2027-01-01' => 'fair', '2027-01-02' => 'good']);
        $this->assertSame(['Last word on your trip: Test-peak, Powder tomorrow'], $this->hourly());
        $this->assertStringContainsString('Dec 30–Jan 2, at Test-peak', $this->sent[0][1]);
        $this->clock('2027-01-02 23:15', 'Asia/Tokyo');
        $this->hourly();
        $this->assertSame(1, Subscription::count());
        $this->clock('2027-01-03 00:15', 'Asia/Tokyo'); // (still January 2 in New York)
        $this->hourly();
        $this->assertSame(0, Subscription::count());

        // The last word the evening before the clocks change, and a check an hour earlier by UTC the evening after.
        $this->clock('2027-03-01 12:00');
        $this->rated('test-ridge', []);
        SeasonStatus::use(['resorts' => []]);
        $this->signUp(['resorts' => 'test-ridge', 'from' => '2027-03-14', 'to' => '2027-03-15']);
        $this->confirm();
        $this->signUp(['resorts' => 'test-ridge', 'from' => '2027-03-21', 'to' => '2027-03-21']);
        $this->confirm();
        $this->clock('2027-03-13 22:15', 'UTC');
        $this->rated('test-ridge', ['2027-03-14' => 'good', '2027-03-15' => 'fair']);
        $this->assertSame(['Last word on your trip: Test-ridge, Good tomorrow'], $this->hourly());
        $this->clock('2027-03-14 21:15', 'UTC');
        $this->rated('test-ridge', ['2027-03-15' => 'fair', '2027-03-21' => 'good']);
        $this->assertSame(['First look at your trip: Test-ridge, Good on Sunday'], $this->hourly());
    }

    public function testThePlannerOffersIt()
    {
        $this->clock('2027-01-02 12:00');
        $this->rated('test-peak', []);
        $this->rated('test-ridge', [], 0, -72.6);
        $page = $this->get('/trip-planner')->assertStatus(200)->getContent();
        $this->assertMatchesRegularExpression('#<details class="trip-later" id="going-later" data-trip-later>#', $page);
        $this->assertStringContainsString('name="from" class="form-control" value="" min="2027-01-03" max="2027-11-30"', $page);
        $this->assertSame(0, preg_match('/<form(?![^>]*method="post")[^>]*class="(trip-later__form|trip-watch)/', $page), 'Never into an address');
        // From a pass plan: its first dates, and the resorts that share them.
        $page = $this->get('/trip-planner?plan=test-peak:4@2027-02-13..2027-02-16,test-ridge:2@2027-03-01..2027-03-02,nowhere:4@2027-02-13..2027-02-16')->assertStatus(200)->getContent();
        $this->assertStringContainsString('data-trip-later open>', $page);
        $this->assertStringContainsString('name="from" class="form-control" value="2027-02-13"', $page);
        $this->assertSame(1, substr_count($page, 'data-trip-remove="'));
        // Without dates (from Compare): just the resorts. Nonsense: nothing.
        $this->assertSame(2, substr_count($this->get('/trip-planner?plan=test-peak:1,test-ridge:1')->getContent(), 'data-trip-remove="'));
        $this->get('/trip-planner?plan[]=x')->assertStatus(200);
        $this->get('/passes/planner?plan=test-peak:4@2027-02-13..2027-02-16')->assertStatus(200)->assertSee('/trip-planner?plan=test-peak:4@2027-02-13..2027-02-16#going-later', false);
    }

    public function testFactsInWords()
    {
        $now = Carbon::parse('2027-01-02 12:00', 'America/New_York');
        $peak = $this->rated('test-peak', []);
        $say = fn (array $season, string $from, string $to, array $hours = []) => [SeasonStatus::use(['resorts' => ['test-peak' => $season]]), LiftHours::use(['resorts' => ['test-peak' => $hours]]), TripFacts::resort($peak, $from, $to, [], $now)][2];
        $this->assertSame('Should be open all 4 days. Planned opening day: Jan 16. Its last day: not known.', $say(['opens' => '2027-01-16', 'closes' => null], '2027-02-13', '2027-02-16')['open']);
        $this->assertSame('Closed Jan 14–15: it plans to open Jan 16. Its last day: not known.', $say(['opens' => '2027-01-16', 'closes' => null], '2027-01-14', '2027-01-17')['open']);
        $shut = $say(['opens' => '2026-11-27', 'closes' => '2027-04-04', 'tentative' => ['closes']], '2027-04-10', '2027-04-11');
        $this->assertSame(['Closed on both days: its planned last day is Apr 4 (tentative).', ['2027-04-10', '2027-04-11'], 'None: it should be closed.'], [$shut['open'], $shut['shut'], $shut['night']]);
        $this->assertSame("Whether it's still open then: not known. We haven't found its last day, so check before you book.", $say(['opens' => '2026-11-27', 'closes' => null], '2027-04-10', '2027-04-11')['open']);
        $this->assertSame("It hadn't opened as of Dec 30, with no day given. Check before you book.", $say(['opens' => null, 'closes' => null, 'waiting' => '2026-12-30'], '2027-02-13', '2027-02-13')['open']);
        $this->assertSame('It had closed for now as of Dec 30, with no day given. Check before you book. Planned last day: Mar 28.', $say(['opens' => '2026-12-12', 'closes' => '2027-03-28', 'waiting' => '2026-12-30'], '2027-02-13', '2027-02-13')['open']);
        $this->assertSame('Its season dates: not known. Check before you book.', $say([], '2027-02-13', '2027-02-16')['open']);
        $this->assertSame('Not running this winter, by its own site.', $say(['off' => '2026-12-01'], '2027-02-13', '2027-02-16')['open']);
        // A hill that runs at weekends: shut on weekdays, and perhaps not on the holiday Monday.
        $weekends = $say(['opens' => '2026-12-12', 'closes' => '2027-03-28'], '2027-02-13', '2027-02-16', ['days' => ['sat', 'sun'], 'weekday' => ['open' => '09:00', 'close' => '16:00']]);
        $this->assertSame('Closed Feb 11–12: it usually runs Sat and Sun. Planned last day: Mar 28.', $say(['opens' => '2026-12-12', 'closes' => '2027-03-28'], '2027-02-11', '2027-02-14', ['days' => ['sat', 'sun']])['open']);
        $this->assertStringContainsString('It usually runs Sat and Sun, and may open Feb 15–16 for the holiday: check first.', $weekends['open']);
        $this->assertSame([], $weekends['shut']);
        // A season whose passes we don't have yet.
        $this->assertStringStartsWith('Not known yet', TripFacts::passes('test-peak', 'VT', ['2027-12-30'], [], ['ikon'])['texts'][0]);
    }
}
