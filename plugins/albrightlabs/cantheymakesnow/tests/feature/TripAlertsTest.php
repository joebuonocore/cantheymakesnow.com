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
        $this->assertStringContainsString("A first look on Saturday, February 6, one when every day has a forecast, one if a day's rating changes, and a last word on Friday, February 12.", $said);
        $this->assertStringContainsString('At most one email a day for each trip, in the early evening there.', $said);
        $this->assertStringNotContainsString('when every day has', $text($look(['to' => '2027-02-13'])['html']), 'One day has it all at once');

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
        $this->assertStringContainsString("A first look this evening, one if a day's rating changes, and a last word on Friday, February 12. We delete the trip on February 17.", $text($soon['html']));
        // From here the only evening left is the last one.
        $this->clock('2027-02-11 20:30');
        $this->assertStringContainsString('One email tomorrow evening, the last word before you go.', $text($look([])['html']));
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
        $this->assertStringContainsString("a first look on Saturday, February 6, one when every day has a forecast, one if a day's rating changes, and a last word on Friday, February 12.", $this->sent[0][1]);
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
        // The first look: a week before, at 5 PM there; not at noon, and once. Saturday's blacked out, and Ridge isn't on the pass.
        $this->clock('2027-02-06 12:15');
        $this->rated('test-peak', $days(['good']));
        $this->rated('test-ridge', $days(['fair']));
        $this->assertSame([], $this->hourly());
        $this->clock('2027-02-06 17:15');
        $this->assertSame(['First look at your trip: no forecast yet for the days your pass covers'], $this->hourly());
        [, $text, $html, $message] = $this->sent[0];
        foreach (['Feb 13–16, at Test-peak and Test-ridge', "The days your Ikon Base Pass covers have no forecast yet. Test-peak is rated Good on Saturday, Feb 13, but your Ikon Base Pass doesn't cover it that day. Each later day gets its first rating about a week ahead. We'll write again when the last day has a forecast.",
            'Sat, Feb 13: Good (not covered by your pass). good in inches', 'Sat, Feb 13: Fair. fair', 'Feb 14–16: no forecast yet', 'Ikon Base Pass: covers Feb 15–16. Blacked out Feb 13–14. Reservations needed.', 'Not on your Ikon Base Pass.'] as $words) {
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
        $this->assertStringContainsString('We write when the forecast first reaches your days, when every day has one, when a day\'s rating changes, and the evening before you go.', $text);
        $this->get('/alerts/manage/' . $sub->subscriber->token)->assertSee("We'll write when every day has a forecast, or if a day's rating changes, and the last word on Friday, Feb 12.");
        $this->clock('2027-02-06 18:15');
        $this->assertSame([], $this->hourly());

        // Sunday's first rating, and nothing else: no email. Then a wobble of one step: none either.
        $this->clock('2027-02-07 17:15');
        $this->rated('test-peak', $days(['good', 'good']));
        $this->rated('test-ridge', $days(['fair', 'fair']));
        $this->assertSame([], $this->hourly());
        $this->clock('2027-02-08 17:15');
        $this->rated('test-peak', $days(['fair', 'good', 'good']));
        $this->rated('test-ridge', $days(['fair', 'fair', 'fair']));
        $this->assertSame([], $this->hourly());
        // Both forecasts hours old at 5 PM: not a change, and not "looked at" either. At 6 PM one is back: still not every day at both.
        $this->clock('2027-02-09 17:15');
        foreach (['test-peak', 'test-ridge'] as $slug) {
            Resort::where('slug', $slug)->update(['last_checked_at' => now()->subHours(9)]);
        }
        $this->assertSame([], $this->hourly());
        $this->assertSame('2027-02-08', $sub->fresh()->tripState()['checked']);
        $this->clock('2027-02-09 18:15');
        $this->rated('test-peak', $days(['good', 'good', 'good', 'fair']));
        $this->assertSame([], $this->hourly());
        // The evening the last day can get its first rating: looked at again each hour, in case it comes, until the last run.
        $this->assertSame('2027-02-08', $sub->fresh()->tripState()['checked']);
        $this->clock('2027-02-09 20:15');
        $this->rated('test-peak', $days(['good', 'good', 'good', 'fair']));
        $this->assertSame([], $this->hourly());
        $this->assertSame('2027-02-09', $sub->fresh()->tripState()['checked']);
        // Every day at both, the same evening Sunday falls two steps and Tuesday closes: one email, in their own units.
        $sub->subscriber->forceFill(['units' => 'c'])->save();
        $this->clock('2027-02-10 17:15');
        $this->rated('test-peak', $days(['good', 'poor', 'good', 'closed']));
        $this->rated('test-ridge', $days(['fair', 'fair', 'fair', 'closed']));
        $this->assertSame(['Your whole trip now has a forecast: Test-peak, Good on Monday'], $this->hourly());
        $text = $this->sent[0][1];
        $this->assertStringContainsString('## Your whole trip now has a forecast', $text);
        $this->assertLessThan(strpos($text, 'Best day your pass covers: Monday, Feb 15 at Test-peak, rated Good.'), strpos($text, 'Sunday, Feb 14: Test-peak is now Poor, was Good (not covered by your pass). poor in cm'), 'What changed comes first');
        $this->assertLessThan(strpos($text, '### Test-peak, VT'), strpos($text, 'Best day your pass covers: Monday'));
        $this->assertStringContainsString('Tuesday, Feb 16: Test-peak is now Closed, was Fair', $text);
        $this->assertStringNotContainsString('inches', $text);
        // A blacked-out day gets better: not why we'd write. Then a day the pass works gets worse: that is, and both are in it.
        $this->clock('2027-02-11 17:15');
        $this->rated('test-peak', $days(['good', 'good', 'poor', 'closed']));
        $this->rated('test-ridge', $days(['fair', 'fair', 'fair', 'closed']));
        $this->assertSame(['Your trip: Test-peak is now Poor on Monday, was Good, and 1 more change'], $this->hourly());
        $this->assertStringContainsString('Sunday, Feb 14: Test-peak is now Good, was Poor (not covered by your pass)', $this->sent[0][1]);
        $this->assertStringContainsString("No day your Ikon Base Pass covers is rated better than Poor. Test-peak is rated Good on Saturday, Feb 13, but your Ikon Base Pass doesn't cover it that day.", $this->sent[0][1]);
        // The last word, the evening before, whatever's changed. Then nothing, though everything changes.
        $this->clock('2027-02-12 16:59');
        $this->rated('test-peak', $days(['powder', 'poor', 'good', 'closed']));
        $this->assertSame([], $this->hourly());
        $this->clock('2027-02-12 20:15');
        $this->assertSame(['Last word on your trip: Test-peak, Good on Monday'], $this->hourly());
        $this->assertStringContainsString('Saturday, Feb 13: Test-peak is now Powder, was Good (not covered by your pass)', $this->sent[0][1]);
        $this->assertStringContainsString("Best day your pass covers: Monday, Feb 15 at Test-peak, rated Good. Test-peak is rated Powder on Saturday, Feb 13, but your Ikon Base Pass doesn't cover it that day.", $this->sent[0][1]);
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
        $this->assertSame(['First look at your trip: Test-peak, Powder on Wed, Jan 20'], $this->hourly());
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
        $this->assertSame(['First look at your trip: Hill-a, Good on Sat, Feb 13'], $this->hourly());
        $this->assertStringContainsString('The best 4 of 6 resorts with a forecast.', $this->sent[0][1]);
        preg_match_all('/^### (\S+), VT(?: \(\d+ mi\))?$/m', $this->sent[0][1], $m);
        $this->assertSame(['Hill-a', 'Hill-b', 'Hill-c', 'Hill-d'], $m[1], 'Best first, then the nearest');
        // F, which we never named, turns Powder: a step better than A's Good, so it has to last. Then it's news, and it leads.
        foreach (['2027-02-07 17:15' => [], '2027-02-08 17:15' => ['Your trip: Hill-f is now Powder on Saturday'], '2027-02-09 17:15' => []] as $on => $subjects) {
            $this->clock($on);
            foreach (['f' => 'powder'] + $ratings as $k => $rating) {
                $this->rated("hill-{$k}", ['2027-02-13' => $rating]);
            }
            $this->assertSame($subjects, $this->hourly(), $on);
            if ($subjects) {
                $this->assertStringContainsString('Saturday, Feb 13: Hill-f is now Powder, the best that day near Hill-a, VT', $this->sent[0][1]);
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

        // An email for each trip, however many are due.
        $this->clock('2027-02-07 17:15');
        $this->rated('test-peak', ['2027-02-14' => 'good']);
        $this->assertSame(['First look at your trip: Test-peak, Good on Sun, Feb 14'], $this->hourly());
        $this->clock('2027-02-09 17:15');
        $this->rated('test-peak', ['2027-02-14' => 'poor', '2027-02-15' => 'fair', '2027-02-16' => 'good']);
        $this->assertSame(['First look at your trip: Test-peak, Fair on Mon, Feb 15', 'First look at your trip: Test-peak, Good on Tue, Feb 16', 'Your trip: Test-peak is now Poor on Sunday, was Good'], collect($this->hourly())->sort()->values()->all());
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
        $save = fn (string $from, string $to) => $this->ajax('onSave', ['token' => $token, 'trips' => [$sub->id => ['from' => $from, 'to' => $to]], 'units' => 'c'], "/alerts/manage/{$token}")->getContent();
        $this->get("/alerts/manage/{$token}")->assertSee("We'll write when every day has a forecast, or if a day's rating changes, and the last word on Friday, Feb 12.")->assertSee('We delete this trip on Wednesday, Feb 17.');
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
        $this->assertSame(['First look at your trip: Test-peak, Good on Sat, Feb 13'], $this->hourly());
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
        // With another alert there's still one form and one Save: both are kept, and what couldn't be is said.
        $hill = new Subscription();
        $hill->forceFill(['subscriber_id' => $sub->subscriber_id, 'resort_id' => Resort::where('slug', 'test-peak')->value('id'), 'powder' => true, 'powder_threshold_in' => 6, 'confirmed_at' => now()])->save();
        $page = $this->get("/alerts/manage/{$token}")->getContent();
        $this->assertSame([1, 1], [substr_count($page, '<form class="alerts-manage'), substr_count($page, '>Save</button>')]);
        $both = fn (string $from, string $to, array $fields) => html_entity_decode($this->ajax('onSave', ['token' => $token, 'trips' => [$sub->id => ['from' => $from, 'to' => $to]], 'subs' => [$hill->id => $fields], 'units' => 'f'], "/alerts/manage/{$token}")->getContent(), ENT_QUOTES);
        $this->assertStringContainsString('Saved.', $both('2027-03-22', '2027-03-23', ['powder' => '1', 'powder_threshold_in' => '12']));
        $this->assertSame([['2027-03-22', '2027-03-23'], 12], [$sub->fresh()->tripDates(), $hill->fresh()->powder_threshold_in]);
        $this->assertStringContainsString("wasn't changed. The last day is before the first. Everything else is saved.", $both('2027-03-23', '2027-03-22', ['powder' => '1', 'powder_threshold_in' => '6']));
        $this->assertSame([['2027-03-22', '2027-03-23'], 6], [$sub->fresh()->tripDates(), $hill->fresh()->powder_threshold_in]);
        // Emptied: said too, and the old days stay.
        $this->assertStringContainsString("wasn't changed.", $both('', '', ['powder' => '1']));
        $this->assertSame(['2027-03-22', '2027-03-23'], $sub->fresh()->tripDates());
        $both('2027-03-21', '2027-03-22', ['powder' => '1']);
        // Someone else's token changes nothing of theirs.
        $other = $this->subscriber(['email' => 'other@example.test', 'confirmed_at' => now()]);
        $this->ajax('onSave', ['token' => $other->token, 'trips' => [$sub->id => ['from' => '2027-03-01', 'to' => '2027-03-02']]], "/alerts/manage/{$token}");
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
        $this->assertSame(['First look at your trip: Test-ridge, Fair on Sat, Feb 13'], $this->hourly());
        $this->assertSame('your trip to Test-ridge, VT, Feb 13–16', $sub->fresh()->placeLabel());
        // Both: nothing to say, nothing breaks, and the manage page says so rather than promise a last word.
        Resort::query()->update(['is_enabled' => false]);
        $page = $this->get("/alerts/manage/{$sub->subscriber->token}")->assertSee('Your trip, Feb 13–16')->assertSee("The resorts you picked are no longer on this site, so there's nothing for us to send. We delete this trip on Wednesday, Feb 17, or remove it now.", false)
            ->assertSee('Remove this trip')->assertDontSee('last word')->getContent();
        $this->assertStringNotContainsString("trips[{$sub->id}][from]", $page);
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
        $this->assertSame(['First look at your trip: Test-peak, Powder on Wed, Dec 30'], $this->hourly());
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
        $this->assertSame(['First look at your trip: Test-ridge, Good on Sun, Mar 21'], $this->hourly());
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
        $this->get('/passes/planner?plan=test-peak:4@2027-02-13..2027-02-16')->assertStatus(200)->assertSee('/trip-planner?plan=test-peak:4@2027-02-13..2027-02-16#going-later" rel="nofollow">Watch these dates</a>', false);
        // Two sets of dates: a link for each, with its own resorts. Dates gone by have none.
        $page = $this->get('/passes/planner?plan=test-ridge:2@2027-03-01..2027-03-02,test-peak:4@2027-02-13..2027-02-16')->assertStatus(200)->getContent();
        preg_match_all('/plan=([^"#]+)#going-later" rel="nofollow">([^<]+)</', $page, $m);
        $this->assertSame([['test-peak:4@2027-02-13..2027-02-16', 'test-ridge:2@2027-03-01..2027-03-02'], ['Feb 13–16', 'Mar 1–2']], [$m[1], $m[2]]);
        $this->assertStringNotContainsString('going-later', substr($p = $this->get('/passes/planner?plan=test-peak:4')->getContent(), strpos($p, 'planner-summary')));
        // Without scripts, it says why there's no form that works.
        $this->assertMatchesRegularExpression('#<noscript><p class="trip-later__noscript">Looking ahead needs JavaScript#', $this->get('/trip-planner')->getContent());
    }

    /** Hour by hour over some evenings: [date => [slug => [date => rating], or null for a forecast hours old]]; the subjects, by day. */
    private function evenings(array $evenings): array
    {
        $out = [];
        foreach ($evenings as $date => $hills) {
            $this->clock("{$date} 16:30");
            foreach ($hills as $slug => $days) {
                $days === null ? Resort::where('slug', $slug)->update(['last_checked_at' => now()->subHours(9)]) : $this->rated($slug, $days);
            }
            foreach ([17, 18, 19, 20] as $hour) {
                $this->clock("{$date} {$hour}:15");
                foreach ($this->hourly() as $i => $subject) {
                    $out[substr($date, 5)] = $subject;
                    $this->bodies[substr($date, 5)] = $this->sent[$i][1];
                }
            }
        }
        return $out;
    }

    private array $bodies = [];

    public function testEverythingClosingIsNews()
    {
        $both = fn (string $rating) => ['2027-02-13' => $rating, '2027-02-14' => $rating];
        SeasonStatus::use(['resorts' => []]);
        LiftHours::use(['resorts' => []]);
        $start = function (array $slugs, array $trip) {
            Resort::query()->update(['is_enabled' => false]);
            Subscription::query()->delete();
            \Cache::flush();
            $this->clock('2027-01-10 12:00');
            foreach ($slugs as $i => $slug) {
                $this->rated($slug, [], 0, -72.78 + $i * 0.1);
                Resort::where('slug', $slug)->update(['is_enabled' => true]);
            }
            $this->assertTrue($this->signUp($trip + ['from' => '2027-02-13', 'to' => '2027-02-14'])['ok']);
            $this->confirm();
            $this->bodies = [];
        };
        $near = ['where' => 'near', 'place' => 'Hill-one, VT', 'within' => '25', 'resorts' => ''];
        $saturday = ['2027-02-13' => 'good'];

        // One hill in range: Good, then it closes, then it opens again.
        $start(['hill-one'], $near);
        $this->assertSame([
            '02-06' => 'First look at your trip: Hill-one, Good on Sat, Feb 13',
            '02-07' => 'Your whole trip now has a forecast: Hill-one, Good on Sat, Feb 13',
            '02-09' => 'Your trip: nothing near Hill-one, VT is open on Feb 13–14',
            '02-11' => 'Your trip: Hill-one is now Fair on Saturday, was Closed, and 1 more change',
            '02-12' => 'Last word on your trip: Hill-one, Fair tomorrow',
        ], $this->evenings(['2027-02-06' => ['hill-one' => $saturday], '2027-02-07' => ['hill-one' => $both('good')], '2027-02-08' => ['hill-one' => $both('good')], '2027-02-09' => ['hill-one' => $both('closed')],
            '2027-02-10' => ['hill-one' => $both('closed')], '2027-02-11' => ['hill-one' => $both('fair')], '2027-02-12' => ['hill-one' => $both('fair')]]));
        $this->assertStringContainsString("What changed:\n\n- Feb 13–14: Hill-one is now closed\n\nThe one resort", $this->bodies['02-09']);
        $this->assertStringContainsString("\nThe one resort with a forecast within 25 miles of Hill-one, VT is closed on Feb 13–14.\n", $this->bodies['02-09']);
        $this->assertStringContainsString('- Sat, Feb 13: Closed', $this->bodies['02-09']);

        // Six hills: an evening with no forecast for any is a gap; then they all close, which is news.
        $start($six = ['hill-one', 'hill-two', 'hill-three', 'hill-four', 'hill-five', 'hill-six'], $near);
        $all = fn (string $rating, array $but = []) => $but + array_fill_keys($six, $both($rating));
        $this->assertSame([
            '02-07' => 'First look at your trip: Hill-one, Good on Sat, Feb 13',
            '02-10' => 'Your trip: nothing near Hill-one, VT is open on Feb 13–14',
            '02-12' => 'Last word on your trip: nothing near Hill-one, VT is open on Feb 13–14',
        ], $this->evenings(['2027-02-07' => $all('good'), '2027-02-08' => array_fill_keys($six, null), '2027-02-10' => $all('closed'), '2027-02-11' => $all('closed'), '2027-02-12' => $all('closed')]));
        $this->assertStringContainsString("\nNone of the 6 resorts with a forecast within 25 miles of Hill-one, VT is open on Feb 13–14. These are the nearest.\n", $this->bodies['02-12']);
        preg_match_all('/^### (\S+), VT/m', $this->bodies['02-12'], $m);
        $this->assertSame(['Hill-one', 'Hill-two', 'Hill-three', 'Hill-four'], $m[1]);
        $this->assertStringNotContainsString('The best', $this->bodies['02-12']);

        // All closed from the first: said so. A hill we hadn't named opens, Fair: news at once.
        $start($six, $near);
        $this->assertSame([
            '02-06' => 'First look at your trip: nothing near Hill-one, VT is open on Saturday, Feb 13',
            '02-07' => 'Your whole trip now has a forecast: nothing near Hill-one, VT is open on Feb 13–14',
            '02-08' => 'Your trip: Hill-six is now Fair on Saturday, and 1 more change',
            '02-12' => 'Last word on your trip: Hill-six, Fair tomorrow',
        ], $this->evenings(['2027-02-06' => array_fill_keys($six, ['2027-02-13' => 'closed']), '2027-02-07' => $all('closed'), '2027-02-08' => $all('closed', ['hill-six' => $both('fair')]), '2027-02-12' => $all('closed', ['hill-six' => $both('fair')])]));

        // The forecasts go missing and never come back: nothing to say, and no false closure.
        $start(['hill-one', 'hill-two'], $near);
        $gone = ['hill-one' => null, 'hill-two' => $both('closed')];
        $this->assertSame(['02-07' => 'First look at your trip: Hill-one, Good on Sat, Feb 13'], $this->evenings(['2027-02-07' => ['hill-one' => $both('good'), 'hill-two' => $both('closed')], '2027-02-08' => ['hill-one' => null, 'hill-two' => null], '2027-02-09' => ['hill-one' => null, 'hill-two' => null]]));
        // One is closed and the other's forecast is down: a gap until the last evening's last run, which says what it can.
        $this->assertSame([], $this->evenings(['2027-02-10' => $gone]));
        $this->assertSame(['02-12' => 'Last word on your trip: nothing near Hill-one, VT is open on Feb 13–14'], $this->evenings(['2027-02-12' => $gone]));
        $this->assertStringContainsString('The one resort with a forecast within 25 miles of Hill-one, VT is closed on Feb 13–14.', $this->bodies['02-12']);

        // A hill that may not open ("?"): its rating hasn't changed, so no email, and the last word says so.
        $start(['hill-one'], $near);
        $doubt = function () use ($both) {
            $v = ['days' => array_map(fn ($d) => ['date' => $d, 'rating' => 'good', 'score' => 2, 'kinds' => ['unopened'], 'reason' => null], array_keys($both('good')))];
            Resort::where('slug', 'hill-one')->update(['last_checked_at' => now(), 'last_verdict' => json_encode($v)]);
        };
        $this->evenings(['2027-02-07' => ['hill-one' => $both('good')]]);
        $this->clock('2027-02-09 17:15');
        $doubt();
        $this->assertSame([], $this->hourly());
        $this->clock('2027-02-12 17:15');
        $doubt();
        $this->assertSame(["Last word on your trip: Hill-one, Good tomorrow if it's open"], $this->hourly());
        $this->assertStringContainsString('Best day: Saturday, Feb 13 at Hill-one, rated Good, but it may not be open that day.', $this->sent[0][1]);

        // Picked: the same news, by name.
        $start(['hill-one', 'hill-two'], ['resorts' => 'hill-one,hill-two']);
        $this->assertSame(['02-07' => 'First look at your trip: Hill-one, Good on Sat, Feb 13', '02-09' => 'Your trip: Hill-one and Hill-two are closed on Feb 13–14', '02-12' => 'Last word on your trip: Hill-one and Hill-two are closed on Feb 13–14'],
            $this->evenings(['2027-02-07' => ['hill-one' => $both('good'), 'hill-two' => $both('good')], '2027-02-09' => ['hill-one' => $both('closed'), 'hill-two' => $both('closed')], '2027-02-12' => ['hill-one' => $both('closed'), 'hill-two' => $both('closed')]]));
        $this->assertStringContainsString("\nHill-one and Hill-two are closed on Feb 13–14.\n", $this->bodies['02-12']);
    }

    public function testOnlyCoveredDaysLead()
    {
        $d = fn (string ...$r) => array_combine(array_slice(['2027-02-13', '2027-02-14', '2027-02-15', '2027-02-16'], 0, count($r)), $r);
        LiftHours::use(['resorts' => []]);
        $this->clock('2027-01-10 12:00');
        $this->rated('test-peak', []);
        $this->rated('test-ridge', [], 0, -72.6);
        // Near a town, kept to their pass (Peak is, blacked out on the 13th and 14th; Ridge isn't on it).
        $this->signUp(['where' => 'near', 'place' => 'Test-peak, VT', 'within' => '50', 'resorts' => '', 'passes' => 'ikon-base', 'pass_only' => '1']);
        $this->confirm();
        $this->assertSame([
            '02-08' => 'First look at your trip: Test-peak, Fair on Mon, Feb 15',
            '02-09' => 'Your whole trip now has a forecast: Test-peak, Fair on Mon, Feb 15',
            '02-11' => 'Your trip: Test-peak is now Poor on Tuesday, was Fair',
            '02-12' => 'Last word on your trip: Test-peak, Fair on Monday',
        ], $this->evenings([
            '2027-02-08' => ['test-peak' => $d('powder', 'good', 'fair'), 'test-ridge' => $d('powder', 'powder', 'powder')], '2027-02-09' => ['test-peak' => $d('powder', 'good', 'fair', 'fair')],
            // The blacked-out days fall: nothing. A covered one does, and stays.
            '2027-02-10' => ['test-peak' => $d('poor', 'poor', 'fair', 'poor')], '2027-02-11' => ['test-peak' => $d('poor', 'poor', 'fair', 'poor')], '2027-02-12' => ['test-peak' => $d('poor', 'poor', 'fair', 'poor')],
        ]));
        $this->assertStringContainsString("Best day your pass covers so far: Monday, Feb 15 at Test-peak, rated Fair. Test-peak is rated Powder on Saturday, Feb 13, but your Ikon Base Pass doesn't cover it that day.", $this->bodies['02-08']);
        $this->assertStringNotContainsString('Test-ridge', implode($this->bodies));
        $this->assertSame(1, substr_count($this->bodies['02-11'], 'is now'), 'The blacked-out days are no change to them');

        // None of the resorts they picked is on their pass: they'd buy tickets, so every day counts.
        Subscription::query()->delete();
        \Cache::flush();
        $this->clock('2027-01-10 12:00');
        $this->signUp(['resorts' => 'test-ridge', 'passes' => 'ikon-base', 'to' => '2027-02-13']);
        $this->confirm();
        $this->assertSame(['02-06' => 'First look at your trip: Test-ridge, Good on Sat, Feb 13', '02-08' => 'Your trip: Test-ridge is now Poor on Saturday, was Good', '02-12' => 'Last word on your trip: no day better than Poor'],
            $this->evenings(['2027-02-06' => ['test-ridge' => $d('good')], '2027-02-08' => ['test-ridge' => $d('poor')], '2027-02-12' => ['test-ridge' => $d('poor')]]));
        $this->assertStringContainsString("\nNo day is rated better than Poor. Your Ikon Base Pass doesn't cover that day there.\n", $this->bodies['02-12']);
        // Beside one that is: it can't lead, and when it changes they still hear.
        Subscription::query()->delete();
        \Cache::flush();
        $this->clock('2027-01-10 12:00');
        $this->signUp(['resorts' => 'test-peak,test-ridge', 'passes' => 'ikon-base,ikon', 'to' => '2027-02-13']);
        $this->confirm();
        $this->assertSame(['02-06' => 'First look at your trip: Test-peak, Fair on Sat, Feb 13', '02-08' => 'Your trip: Test-ridge is now Poor on Saturday, was Powder'],
            $this->evenings(['2027-02-06' => ['test-peak' => $d('fair'), 'test-ridge' => $d('powder')], '2027-02-08' => ['test-peak' => $d('fair'), 'test-ridge' => $d('poor')]]));
        $this->assertStringContainsString('Best day your passes cover: Saturday, Feb 13 at Test-peak, rated Fair. Test-ridge is rated Powder on Saturday, Feb 13, but it isn\'t on any of your passes.', $this->bodies['02-06']);
    }

    /** Presidents' weekend on a pass that's blacked out for all of it: they're going anyway. */
    public function testATripTheirPassCoversNoneOf()
    {
        $both = fn (string $rating) => ['2027-02-13' => $rating, '2027-02-14' => $rating];
        LiftHours::use(['resorts' => []]);
        $evenings = fn (callable $at) => ['2027-02-06' => $at(['2027-02-13' => 'good']), '2027-02-07' => $at($both('good')), '2027-02-09' => $at($both('poor')), '2027-02-12' => $at($both('fair'))];
        $start = function (array $trip) {
            Subscription::query()->delete();
            \Cache::flush();
            $this->clock('2027-01-10 12:00');
            $this->rated('test-peak', []);
            $this->rated('test-ridge', [], 0, -72.6);
            $this->assertTrue($this->signUp($trip + ['passes' => 'ikon-base', 'to' => '2027-02-14'])['ok']);
            $this->confirm();
            $this->bodies = [];
        };
        $expect = [
            '02-06' => 'First look at your trip: Test-peak, Good on Sat, Feb 13',
            '02-07' => 'Your whole trip now has a forecast: Test-peak, Good on Sat, Feb 13',
            '02-09' => 'Your trip: Test-peak is now Poor on Saturday, was Good, and 1 more change',
            '02-12' => 'Last word on your trip: Test-peak, Fair tomorrow',
        ];
        // Picked.
        $start(['resorts' => 'test-peak']);
        $this->assertSame($expect, $this->evenings($evenings(fn ($days) => ['test-peak' => $days])));
        $this->assertStringContainsString("\nBest day so far: Saturday, Feb 13 at Test-peak, rated Good. Your Ikon Base Pass doesn't cover any of these days there. Each later day", $this->bodies['02-06']);
        $this->assertStringContainsString("\nNo day is rated better than Poor. Your Ikon Base Pass doesn't cover any of these days there.\n", $this->bodies['02-09']);
        $this->assertStringContainsString('- Ikon Base Pass: blacked out on both days.', $this->bodies['02-06']);
        foreach ($this->bodies as $body) {
            $this->assertSame(1, substr_count($body, "doesn't cover"), 'Said once');
            $this->assertStringNotContainsString('not covered', $body);
            $this->assertStringNotContainsString('days your pass covers', $body);
        }
        // Only on their passes, near a town: the hills on that pass (not Ridge), watched the same.
        $start(['where' => 'near', 'place' => 'Test-peak, VT', 'within' => '50', 'resorts' => '', 'pass_only' => '1']);
        $this->assertSame($expect, $this->evenings($evenings(fn ($days) => ['test-peak' => $days, 'test-ridge' => array_fill_keys(array_keys($days), 'powder')])));
        $this->assertStringContainsString("\nBest day: Saturday, Feb 13 at Test-peak, rated Good. Your Ikon Base Pass doesn't cover any of these days at any resort in range.\n", $this->bodies['02-07']);
        $this->assertStringNotContainsString('Test-ridge', implode($this->bodies));
        // Nothing in range is on the pass any more: everything there, and it says so.
        Passes::useSeasons([['season' => '2026-27', 'starts' => '2026-10-01', 'ends' => '2027-10-31', 'passes' => [['id' => 'ikon', 'name' => 'Ikon Pass', 'operator' => 'x', 'url' => 'https://example.com', 'checkedOn' => '2026-12-18', 'products' => [['id' => 'ikon-base', 'name' => 'Ikon Base Pass', 'url' => 'https://example.com']], 'resorts' => []]]]]);
        $sub = Subscription::trips()->first();
        $sub->trip_state = null;
        $sub->save();
        $this->assertSame(['02-12' => 'Last word on your trip: Test-ridge, Powder tomorrow'], $this->evenings(['2027-02-12' => ['test-peak' => $both('fair'), 'test-ridge' => $both('powder')]]));
        $this->assertStringContainsString("Your Ikon Base Pass doesn't cover any of these days at any resort in range.", $this->bodies['02-12']);
    }

    /** Near a town the email shows four, and speaks for them all. */
    public function testTheLeadSpeaksForTheWholeArea()
    {
        LiftHours::use(['resorts' => []]);
        SeasonStatus::use(['resorts' => []]);
        $access = fn (string $slug, string $pass, array $black) => ['slug' => $slug, 'name' => $slug, 'state' => 'VT', 'source' => 'https://example.com', 'access' => [$pass => ['days' => 'unlimited', 'blackouts' => $black]]];
        $weekend = [['2027-02-13', '2027-02-14']];
        Passes::useSeasons([['season' => '2026-27', 'starts' => '2026-10-01', 'ends' => '2027-10-31', 'passes' => [
            ['id' => 'ikon', 'name' => 'Ikon Pass', 'operator' => 'x', 'url' => 'https://example.com', 'checkedOn' => '2026-12-18', 'products' => [['id' => 'ikon-base', 'name' => 'Ikon Base Pass', 'url' => 'https://example.com']],
                'resorts' => [$access('killington', 'ikon-base', $weekend), $access('pico', 'ikon-base', $weekend), $access('stratton', 'ikon-base', $weekend), $access('sugarbush', 'ikon-base', $weekend)]],
            ['id' => 'epic', 'name' => 'Epic Pass', 'operator' => 'x', 'url' => 'https://example.com', 'checkedOn' => '2026-12-18', 'products' => [['id' => 'epic-local', 'name' => 'Epic Local Pass', 'url' => 'https://example.com']], 'resorts' => [$access('okemo', 'epic-local', $weekend)]],
        ]]]);
        $hills = ['killington', 'pico', 'okemo', 'bromley', 'stratton', 'sugarbush'];
        $start = function (array $trip) use ($hills) {
            Subscription::query()->delete();
            \Cache::flush();
            $this->clock('2027-01-04 12:00');
            foreach ($hills as $i => $slug) {
                $this->rated($slug, [], 0, -72.78 + $i * 0.1);
            }
            $this->assertTrue($this->signUp($trip + ['where' => 'near', 'place' => 'Killington, VT', 'within' => '50', 'resorts' => ''])['ok']);
            $this->confirm();
            $this->bodies = [];
        };
        $named = function (string $day) {
            preg_match_all('/^### (\S+), VT/m', $this->bodies[$day], $m);
            return $m[1];
        };
        $days = fn (string $from, string $to, callable $rating) => array_combine($d = \AlbrightLabs\CanTheyMakeSnow\Classes\TripWatch::dates($from, $to), array_map($rating, $d));

        // Sugarbush: the farthest, Fair on every day but a Powder Monday, among four hills that are Good throughout.
        $at = fn (string $to, bool $powder = true) => array_combine($hills, array_map(fn ($h) => $days('2027-01-23', $to, fn ($d) => $h === 'sugarbush' ? ($powder && $d === '2027-01-25' ? 'powder' : 'fair') : ($h === 'stratton' ? 'fair' : 'good')), $hills));
        $start(['from' => '2027-01-23', 'to' => '2027-01-27']);
        $this->assertSame([
            '01-16' => 'First look at your trip: Killington, Good on Sat, Jan 23', '01-20' => 'Your whole trip now has a forecast: Sugarbush, Powder on Monday', '01-22' => 'Last word on your trip: Sugarbush, Powder on Monday',
        ], $this->evenings(['2027-01-16' => $at('2027-01-23'), '2027-01-18' => $at('2027-01-25'), '2027-01-19' => $at('2027-01-26'), '2027-01-20' => $at('2027-01-27'), '2027-01-21' => $at('2027-01-27'), '2027-01-22' => $at('2027-01-27')]), 'Powder from its first rating isn\'t a change');
        $this->assertStringContainsString("\nBest day: Monday, Jan 25 at Sugarbush, rated Powder.\n", $this->bodies['01-20']);
        $this->assertSame(['Sugarbush', 'Killington', 'Pico', 'Okemo'], $named('01-20'));
        // It turns Powder after the whole trip is in sight: an email, once it has lasted an evening.
        $start(['from' => '2027-01-23', 'to' => '2027-01-25']);
        $this->assertSame([
            '01-18' => 'First look at your trip: Killington, Good on Saturday', '01-20' => 'Your trip: Sugarbush is now Powder on Monday', '01-22' => 'Last word on your trip: Sugarbush, Powder on Monday',
        ], $this->evenings(['2027-01-18' => $at('2027-01-25', false), '2027-01-19' => $at('2027-01-25'), '2027-01-20' => $at('2027-01-25'), '2027-01-21' => $at('2027-01-25'), '2027-01-22' => $at('2027-01-25')]));
        $this->assertStringContainsString('- Monday, Jan 25: Sugarbush is now Powder, the best that day near Killington, VT', $this->bodies['01-20']);

        // Okemo, on their other pass, is Fair on the one day that's covered; the nearer four are Good when they're blacked out and Poor when not.
        $start(['from' => '2027-02-13', 'to' => '2027-02-15', 'passes' => 'ikon-base,epic-local']);
        $at = fn (string $to) => array_combine($hills, array_map(fn ($h) => $days('2027-02-13', $to, fn ($d) => $h === 'okemo' ? 'fair' : ($d === '2027-02-15' ? 'poor' : 'good')), $hills));
        $this->assertSame([
            '02-07' => 'First look at your trip: no forecast yet for the days your passes cover', '02-08' => 'Your whole trip now has a forecast: Okemo, Fair on Mon, Feb 15', '02-12' => 'Last word on your trip: Okemo, Fair on Monday',
        ], $this->evenings(['2027-02-07' => $at('2027-02-14'), '2027-02-08' => $at('2027-02-15'), '2027-02-09' => $at('2027-02-15'), '2027-02-12' => $at('2027-02-15')]));
        $this->assertStringContainsString("\nBest day your passes cover: Monday, Feb 15 at Okemo, rated Fair. Killington is rated Good on Saturday, Feb 13, but none of your passes covers it that day.\n", $this->bodies['02-08']);
        $this->assertSame(['Okemo', 'Killington'], array_slice($named('02-08'), 0, 2));
        // "No day is better than Poor" means at any of them.
        $start(['from' => '2027-02-15', 'to' => '2027-02-15', 'passes' => 'ikon-base,epic-local']);
        $this->evenings(['2027-02-14' => array_combine($hills, array_fill(0, 6, ['2027-02-15' => 'poor']))]);
        $this->assertStringContainsString("\nNo day your passes cover is rated better than Poor at any resort in range.\n", $this->bodies['02-14']);
    }

    /** Each trip is promised only what it can have: in the form, the email that asks them to confirm, its page, and the footer. */
    public function testWhatIsPromisedIsWhatComes()
    {
        $this->clock('2027-01-10 12:00');
        $this->rated('test-peak', []);
        $whole = 'one when every day has a forecast';
        foreach (['2027-02-13' => false, '2027-02-15' => true, '2027-02-19' => false, '2027-02-22' => false] as $to => $has) {
            \Cache::flush();
            $this->sent = [];
            $form = $this->ajax('onTripLook', ['from' => '2027-02-13', 'to' => $to, 'where' => 'resorts', 'resorts' => 'test-peak'])->json()['html'];
            $this->signUp(['to' => $to]);
            $page = $this->get(str_replace(url('/'), '', Subscription::trips()->orderByDesc('id')->first()->confirmUrl()))->getContent();
            foreach (['the form' => $form, 'the email' => $this->sent[0][1], 'its page' => $page] as $where => $text) {
                $this->assertStringContainsString('irst look on Saturday, February 6', $text, "{$where}, {$to}");
                $this->assertSame($has, str_contains($text, $whole), "{$where}, {$to}");
                $this->assertStringContainsString('last word on Friday, February 12', $text, "{$where}, {$to}");
            }
        }
        Subscription::trips()->get()->each->confirm();
        $this->clock('2027-02-06 17:15');
        $this->rated('test-peak', ['2027-02-13' => 'good']);
        $this->hourly();
        $footers = array_map(fn ($m) => [str_contains($m[1], 'when every day has one'), str_contains($m[1], 'when its rating changes')], $this->sent);
        $this->assertSame([[false, true], [true, false], [false, false], [false, false]], $footers);
        // Late: one email, and nothing else is promised.
        \Cache::flush();
        $this->sent = [];
        $this->clock('2027-02-12 10:00');
        $this->rated('test-peak', ['2027-02-13' => 'good']);
        $this->signUp(['email' => 'late@example.test', 'to' => '2027-02-15']);
        $this->assertStringContainsString('Feb 13–15**: one email this evening, the last word before you go.', str_replace("\n", ' ', $this->sent[0][1]));
        $this->get('/alerts')->assertSee('one when every day has a forecast (for trips of two to six days)');
    }

    /** With only an evening hill, the promised email comes the evening its last day is first rated, if that's after 5. */
    public function testOnlyAnEveningHill()
    {
        SeasonStatus::use(['resorts' => []]);
        LiftHours::use(['resorts' => []]);
        $this->clock('2027-01-04 12:00');
        $this->rated('boulder-hill', []);
        $this->signUp(['resorts' => 'boulder-hill', 'from' => '2027-01-15', 'to' => '2027-01-17']);
        $this->confirm();
        $this->clock('2027-01-08 17:15');
        $this->rated('boulder-hill', ['2027-01-15' => 'good']);
        $this->assertSame(['First look at your trip: Boulder-hill, Good on Fri, Jan 15'], $this->hourly());
        $this->clock('2027-01-09 17:15');
        $this->rated('boulder-hill', ['2027-01-15' => 'good', '2027-01-16' => 'good']);
        $this->assertSame([], $this->hourly());
        $this->clock('2027-01-10 17:15');
        $this->assertSame([], $this->hourly());
        $this->clock('2027-01-10 19:15');
        $this->rated('boulder-hill', ['2027-01-15' => 'good', '2027-01-16' => 'fair', '2027-01-17' => 'good']);
        $this->assertSame(['Your whole trip now has a forecast: Boulder-hill, Good on Friday'], $this->hourly());
        // Saturday's one step, just now, is named: the last email said Good.
        $this->assertStringContainsString('Saturday, Jan 16: Boulder-hill is now Fair, was Good', $this->sent[0][1]);
        $this->clock('2027-01-10 20:15');
        $this->assertSame([], $this->hourly());
    }

    /** Big Boulder opens in the evening on weekdays, so its forecast reaches a day less: that isn't a missing one. */
    public function testAnEveningHillOnAFriday()
    {
        SeasonStatus::use(['resorts' => []]);
        LiftHours::use(['resorts' => []]);
        $this->clock('2027-01-04 12:00');
        $this->rated('frost-hill', []);
        $this->rated('boulder-hill', [], 0, -72.6);
        $this->signUp(['resorts' => 'frost-hill,boulder-hill', 'from' => '2027-01-15', 'to' => '2027-01-20']);
        $this->confirm();
        $shift = fn ($d, $n) => \AlbrightLabs\CanTheyMakeSnow\Classes\TripWatch::shift($d, $n);
        $week = fn (string $from, string $rating) => array_fill_keys(\AlbrightLabs\CanTheyMakeSnow\Classes\TripWatch::dates($from, $shift($from, 6)), $rating);
        $evenings = [];
        foreach (\AlbrightLabs\CanTheyMakeSnow\Classes\TripWatch::dates('2027-01-08', '2027-01-14') as $today) {
            $evenings[$today] = ['frost-hill' => $week($shift($today, 1), 'fair'), 'boulder-hill' => $week(\Carbon\Carbon::parse($today)->isWeekend() ? $shift($today, 1) : $today, 'good')];
        }
        $this->assertSame([
            '01-08' => 'First look at your trip: Frost-hill, Fair on Fri, Jan 15',
            '01-13' => 'Your whole trip now has a forecast: Boulder-hill, Good on Friday',
            '01-14' => 'Last word on your trip: Boulder-hill, Good tomorrow',
        ], $this->evenings($evenings));
        $this->assertStringContainsString("### Boulder-hill, VT\n- Jan 15–20: no forecast yet\n", $this->bodies['01-08']);
        $this->assertStringContainsString("- Tue, Jan 19: Good. good in inches\n- Jan 20: no forecast yet\n", $this->bodies['01-13'], 'The first look said we would write; it can be a day short at one of them');
        $this->assertStringNotContainsString('this evening', implode($this->bodies));
        // One that really hasn't come through is still called that.
        Subscription::query()->update(['trip_state' => null]);
        $this->evenings(['2027-01-14' => ['frost-hill' => $week('2027-01-15', 'fair'), 'boulder-hill' => null]]);
        $this->assertStringContainsString("### Boulder-hill, VT\n- No forecast this evening\n", $this->bodies['01-14']);
    }

    public function testTheWholeTripInSight()
    {
        $all = fn (string $today, int $n) => array_filter(array_combine($dates = \AlbrightLabs\CanTheyMakeSnow\Classes\TripWatch::dates('2027-02-13', \AlbrightLabs\CanTheyMakeSnow\Classes\TripWatch::shift('2027-02-13', $n - 1)), array_slice(['fair', 'good', 'powder', 'poor', 'fair', 'fair', 'fair', 'good', 'good', 'good'], 0, $n)),
            fn ($d) => $d > $today && $d <= \AlbrightLabs\CanTheyMakeSnow\Classes\TripWatch::shift($today, 7), ARRAY_FILTER_USE_KEY);
        SeasonStatus::use(['resorts' => []]);
        LiftHours::use(['resorts' => []]);
        $this->clock('2027-01-10 12:00');
        $this->rated('test-peak', []);
        $got = [];
        foreach ([1, 2, 3, 10] as $n) {
            Subscription::query()->delete();
            \Cache::flush();
            $this->clock('2027-01-10 12:00');
            $this->signUp(['to' => \AlbrightLabs\CanTheyMakeSnow\Classes\TripWatch::shift('2027-02-13', $n - 1)]);
            $this->confirm();
            $this->bodies = [];
            $evenings = [];
            foreach (\AlbrightLabs\CanTheyMakeSnow\Classes\TripWatch::dates('2027-02-05', '2027-02-14') as $today) {
                $evenings[$today] = ['test-peak' => $all($today, $n)];
            }
            $got[$n] = $this->evenings($evenings);
            $first[$n] = $this->bodies['02-06'];
            $last[$n] = $this->bodies['02-12'];
        }
        $look = 'First look at your trip: Test-peak, Fair on Sat, Feb 13';
        $this->assertSame([
            1 => ['02-06' => $look, '02-12' => 'Last word on your trip: Test-peak, Fair tomorrow'],
            2 => ['02-06' => $look, '02-07' => 'Your whole trip now has a forecast: Test-peak, Good on Sun, Feb 14', '02-12' => 'Last word on your trip: Test-peak, Good on Sunday'],
            3 => ['02-06' => $look, '02-08' => 'Your whole trip now has a forecast: Test-peak, Powder on Mon, Feb 15', '02-12' => 'Last word on your trip: Test-peak, Powder on Monday'],
            10 => ['02-06' => $look, '02-12' => 'Last word on your trip: Test-peak, Powder on Monday'],
        ], $got);
        $this->assertStringContainsString("\nBest day: Saturday, Feb 13 at Test-peak, rated Fair.\n", $first[1]);
        $this->assertStringContainsString("Best day so far: Saturday, Feb 13 at Test-peak, rated Fair. Each later day gets its first rating about a week ahead. We'll write again when the last day has a forecast.", $first[3]);
        $this->assertStringContainsString("Each later day gets its first rating about a week ahead. Feb 20–22 only get theirs once you're there.", $first[10]);
        $this->assertStringContainsString("The days without a rating get one about a week ahead, on each resort's page.", $last[10]);
    }

    public function testALinkThatStopsTonightSaysWhen()
    {
        $this->clock('2027-02-12 09:00');
        $this->rated('test-peak', ['2027-02-13' => 'good']);
        $this->assertSame('Almost done. Check skier@example.test for a link to confirm. It works until 8 PM tonight, Eastern.', $this->signUp(['to' => '2027-02-13'])['message']);
        $this->assertStringContainsString("This link works until 8 PM tonight, Eastern. If you didn't ask", $this->sent[0][1]);
        $link = str_replace(url('/'), '', Subscription::trips()->first()->confirmUrl());
        $this->get($link)->assertSee('Press the button by 8 PM tonight, Eastern.');
        // The evening before that: tomorrow. And with days to go, the days.
        \Cache::flush();
        $this->clock('2027-02-11 21:30');
        $this->assertStringContainsString('It works until 8 PM tomorrow, Eastern.', $this->signUp(['from' => '2027-02-13', 'to' => '2027-02-14'])['message']);
        \Cache::flush();
        $this->sent = [];
        $this->clock('2027-02-10 09:00');
        $this->assertStringEndsWith('for a link to confirm.', $this->signUp(['from' => '2027-02-13', 'to' => '2027-02-15'])['message']);
        $this->assertStringContainsString('This link works for 2 days.', $this->sent[0][1]);
        $this->get(str_replace(url('/'), '', Subscription::trips()->orderByDesc('id')->first()->confirmUrl()))->assertDontSee('Press the button by');
    }

    public function testPassesForASeasonWeDontHaveYet()
    {
        $this->clock('2027-06-05 12:00');
        $this->rated('test-peak', []);
        $this->rated('test-ridge', [], 0, -72.6);
        $trip = ['where' => 'near', 'place' => 'Test-peak, VT', 'within' => '50', 'resorts' => '', 'passes' => 'ikon-base', 'pass_only' => '1', 'from' => '2027-12-18', 'to' => '2027-12-18'];
        $html = $this->ajax('onTripLook', $trip)->json()['html'];
        $said = html_entity_decode(preg_replace('/\s+/u', ' ', strip_tags($html)));
        $this->assertStringContainsString('2 resorts within 50 miles', $said);
        $this->assertStringContainsString('Which resorts are on your passes that season: not known yet.', $said);
        $this->assertSame(2, substr_count($said, "Not known yet: we don't have the passes for that season."));
        // It's watched as they asked, and isn't silent if the passes never come.
        $this->assertStringContainsString('name="pass_only" value="1"', $html);
        $this->signUp($trip);
        $this->confirm();
        $this->assertTrue((bool) Subscription::trips()->first()->trip_pass_only);
        $this->clock('2027-12-11 17:15');
        $this->rated('test-ridge', ['2027-12-18' => 'good']);
        $this->rated('test-peak', ['2027-12-18' => 'fair']);
        $this->assertSame(['First look at your trip: Test-ridge, Good on Sat, Dec 18'], $this->hourly());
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
        // In spring, with no last day, that comes first, and its nights aren't promised; nor are those of a hill still to open.
        NightSkiing::use(['resorts' => ['test-peak' => ['schedule' => [['days' => ['thu', 'fri', 'sat', 'sun'], 'close' => '19:00']]]]]);
        $spring = $say(['opens' => null, 'closes' => null, 'waiting' => '2026-12-30'], '2027-05-20', '2027-05-20');
        $this->assertSame(["Whether it's still open then: not known. We haven't found its last day, so check before you book.", 'Not known.'], [$spring['open'], $spring['night']]);
        $this->assertSame("If it's open by then: until 7 PM that night.", $say(['opens' => null, 'closes' => null, 'waiting' => '2026-12-30'], '2027-02-13', '2027-02-13')['night']);
        $this->assertSame('Not known.', $say([], '2027-04-15', '2027-04-15')['night']);
        $this->assertSame('Until 7 PM that night.', $say(['opens' => '2026-11-27', 'closes' => '2027-05-02'], '2027-04-15', '2027-04-15')['night']);
        NightSkiing::use(['resorts' => []]);
        // A hill that runs at weekends: shut on weekdays, and perhaps not on the holiday Monday.
        $weekends = $say(['opens' => '2026-12-12', 'closes' => '2027-03-28'], '2027-02-13', '2027-02-16', ['days' => ['sat', 'sun'], 'weekday' => ['open' => '09:00', 'close' => '16:00']]);
        $this->assertSame('Closed Feb 11–12: it usually runs Sat and Sun. Planned last day: Mar 28.', $say(['opens' => '2026-12-12', 'closes' => '2027-03-28'], '2027-02-11', '2027-02-14', ['days' => ['sat', 'sun']])['open']);
        $this->assertStringContainsString('It usually runs Sat and Sun, and may open Feb 15–16 for the holiday: check first.', $weekends['open']);
        $this->assertSame([], $weekends['shut']);
        // A season whose passes we don't have yet.
        $this->assertStringStartsWith('Not known yet', TripFacts::passes('test-peak', 'VT', ['2027-12-30'], [], ['ikon'])['texts'][0]);
    }
}
