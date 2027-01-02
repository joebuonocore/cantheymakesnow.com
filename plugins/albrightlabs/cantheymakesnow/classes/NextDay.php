<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

use Carbon\Carbon;
use Cms\Classes\Controller;

/**
 * The rating beside each resort in the lists, boards and tables ("Sat Good"): its first day still ahead, as
 * DayRatings::next() has it. A page shows up to a thousand, and only a dozen or two differ, so each kind of pill
 * (partials/rating-pill.htm) is worked out and drawn once.
 */
class NextDay
{
    /** By time zone: today's date there. By kind ("2027-01-02 good"): the pill. */
    protected array $today = [];
    protected array $pills = [];

    public function __construct(protected array $ratings, protected Carbon $now, protected \Closure $draw)
    {
    }

    /** A resort's pill as HTML, with the space before it, or '' without a current rating (Twig: ratingPill). The ratings are read once a request. */
    public static function pill(string $slug): string
    {
        $request = request();
        if (!$request->attributes->has(self::class)) {
            $controller = Controller::getController();
            $request->attributes->set(self::class, new self(DayRatings::all(), Carbon::now('UTC'), fn ($d) => ' ' . trim($controller->renderPartial('rating-pill', ['d' => $d]))));
        }
        return $request->attributes->get(self::class)->of($slug);
    }

    public function of(string $slug): string
    {
        $row = $this->ratings[$slug] ?? null;
        if (!$row) {
            return '';
        }
        // (The resort's own today: ratings kept since yesterday don't show yesterday's.)
        $today = $this->today[$row['zone']] ??= $this->now->copy()->setTimezone($row['zone'])->toDateString();
        foreach ($row['days'] as $date => [$rating, , $early, $check]) {
            if ($date >= $today) {
                return $this->pills["{$date} {$rating} {$early} {$check}"] ??= ($this->draw)(DayRatings::next($slug, $this->now, [$slug => $row]));
            }
        }
        return '';
    }
}
