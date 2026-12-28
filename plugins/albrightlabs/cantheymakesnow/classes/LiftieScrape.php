<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

use Carbon\Carbon;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use Symfony\Component\CssSelector\CssSelectorConverter;

/**
 * Lift status read from resorts' own status pages, and run status where a recipe has 'trails'.
 *
 * Most recipes are ported from Liftie (https://github.com/pirxpilot/liftie),
 * copyright (c) 2012 Damian Krzeminski, under the BSD 3-Clause licence; see
 * NOTICE-liftie.txt in this plugin. Each recipe picks one element per lift
 * ("css", or "xpath" where Liftie used selector extensions CSS doesn't have),
 * then reads the lift's name and status from it:
 *  - a path of steps separated by "/": a number is that child (from 0; elements
 *    and text that isn't blank both count, as in Liftie), "." the element itself, ".." its parent, "+" and "-" the next and previous
 *    sibling (an element, or else a text node);
 *  - or ['child' => path, 'attribute' => name, 'regex' => pattern (group 1),
 *    'fn' => one of the named transforms below].
 * Statuses are then read as ours by coerce(). Only recipes that read the
 * resort's page correctly when they were added (2026-12-19) are kept; the
 * others' pages had changed or load their lists by script.
 */
class LiftieScrape
{
    /** Japanese status marks: a circle is open, a cross closed, a triangle waiting (or, for a run, partly open). */
    const MARKS = ['/^[◯○〇]$/u' => 'open', '/^[×✕]$/u' => 'closed', '/^△$/u' => 'hold'];
    const RUN_MARKS = ['/^△$/u' => 'open'] + self::MARKS;

    const RECIPES = [
        // Japan and Australia/New Zealand (2026-12-27), each checked against its live page. 'trails' is a
        // recipe for the runs on the same page; 'words' reads the page's own status words first.
        'nozawa-onsen' => ['url' => 'https://en.nozawaski.com/the-mountain/moutain-info/slopes-lifts/', 'css' => 'table.tb_lift tr', 'name' => '1', 'status' => '3', 'words' => self::MARKS, 'skip' => '/\broad\b/i',
            'trails' => ['css' => 'table.table_course tr', 'name' => '1', 'status' => '2', 'words' => self::RUN_MARKS, 'skip' => '/snow park|half pipe/i'],
            'updated' => ['/Latest update[^<]*?(\d{1,2}\/[A-Z][a-z]{2}\/\d{4} \d{1,2}:\d{2})/', 'd/M/Y H:i', 'Asia/Tokyo']],
        'tomamu' => ['url' => 'https://www.snowtomamu.jp/winter/ski/ski-slope/condition/', 'css' => 'div.lift-name', 'name' => '.', 'status' => ['attribute' => 'class', 'regex' => '/is-(\w+)/'],
            'words' => ['/^running$/' => 'open', '/^schedule$/' => 'scheduled', '/^(survey|tempstop)$/' => 'hold', '/^stopped$/' => 'closed'],
            'trails' => ['css' => 'div.course-condition-item[data-course]', 'name' => '1', 'status' => ['attribute' => 'class', 'has' => 'is-running']],
            'updated' => ['/js-lift-updated">(\d{4}\.\d{2}\.\d{2} \d{2}:\d{2})/', 'Y.m.d H:i', 'Asia/Tokyo']],
        'sapporo-teine' => ['url' => 'https://sapporo-teine.com/snow/gelande-report-en', 'css' => '#LiftTab li.list-label__item', 'name' => '0', 'status' => '2', 'skip' => '/escal/i',
            'words' => ['/^operating/i' => 'open', '/stand-?by/i' => 'scheduled', '/weather|tempor/i' => 'hold', '/^suspended/i' => 'closed'],
            'trails' => ['css' => '#CourseTab li.list-label__item--zone', 'name' => '0', 'status' => '1', 'words' => ['/partial/i' => 'open']]],
        'kusatsu-onsen' => ['url' => 'https://www.932-onsen.com/winter/', 'css' => '.lift-body li.top-gelande-status_item', 'name' => '0', 'status' => ['child' => '1', 'attribute' => 'class', 'regex' => '/is-(\w+)/'], 'skip' => '/BanZip|SWING|エスカレーター/iu',
            'words' => ['/^suspend$/' => 'hold'],
            'trails' => ['css' => '.course-body li.top-gelande-status_item, .gelande-body li.top-gelande-status_item', 'name' => '0', 'status' => ['child' => '1', 'attribute' => 'class', 'regex' => '/is-(\w+)/'], 'words' => ['/^suspend$/' => 'hold'], 'skip' => '/キッズ|スノーシュー/u']],
        'marunuma-kogen' => ['url' => 'https://www.marunuma.jp/winter/status/', 'xpath' => "//th[normalize-space()='リフト名']/ancestor::table[1]//tr", 'name' => '0', 'status' => '1', 'words' => self::MARKS,
            'trails' => ['xpath' => "//th[normalize-space()='コース名']/ancestor::table[1]//tr", 'name' => '0', 'difficulty' => '1', 'status' => '2', 'words' => self::RUN_MARKS, 'skip' => '/キッズ/u']],
        'mt-hotham' => ['url' => 'https://www.mthotham.com.au/mountain/conditions/lifts-terrain', 'xpath' => "//div[contains(concat(' ', normalize-space(@class), ' '), ' lift--item ')][following::span[contains(., 'Big D Terrain Park')]]", 'name' => '1/1', 'status' => '2/0'],
        'turoa' => ['url' => 'https://www.pureturoa.nz/snow-report', 'xpath' => "//div[contains(@class, 'snow-report-column')][.//h6[normalize-space()='Lifts']]//div[contains(concat(' ', normalize-space(@class), ' '), ' lift-grid ')]", 'name' => '0/0/0', 'status' => '1/0'],
        // The status is an icon in the row's last cell.
        'tahoe-donner' => ['url' => 'https://www.tahoedonner.com/amenities/amenities/downhill-ski/trails-conditions/conditions/', 'xpath' => "//h2[normalize-space()='LIFT STATUS']/following-sibling::table[1]//td[last()]/i", 'name' => '../../0', 'status' => ['attribute' => 'class', 'regex' => '/fa-([a-z]+)-/'], 'words' => ['/^clock$/' => 'scheduled'],
            'trails' => ['xpath' => "//h2[normalize-space()='TRAIL STATUS']/following-sibling::table[1]//td[4]/i", 'name' => '../../0', 'difficulty' => '../../1', 'status' => ['attribute' => 'class', 'regex' => '/fa-([a-z]+)-/']]],
        'angel-fire' => ['url' => 'https://www.angelfireresort.com/trail-and-lift-status/', 'css' => '.lift-report tr', 'name' => 0, 'status' => '1/0'],
        'berkshire-east' => ['url' => 'https://berkshireeast.com/winter/mountain-conditions', 'css' => '#collapse1 .col-03', 'name' => '1', 'status' => ['child' => '0', 'attribute' => 'class', 'regex' => '/fa-(check|remove)/']],
        'big-white' => ['url' => 'https://www.bigwhite.com/mountain-info/mountain-reports/lift-status', 'css' => '.row.panel > .small-12', 'name' => 0, 'status' => 3],
        'bretton-woods' => ['url' => 'https://www.brettonwoods.com/snow-trail-report/', 'css' => '.trail-reports__lifts .trail-reports__table-item[data-status]', 'name' => '0/0', 'status' => ['attribute' => 'data-status']],
        'brian-head' => ['url' => 'https://www.brianhead.com/weather-conditions-webcams/', 'css' => 'li[class|=m-lift-status]', 'name' => '1/0', 'status' => ['attribute' => 'class', 'regex' => '/-(open|closed)$/']],
        'cannon-mountain' => ['url' => 'https://www.cannonmt.com/trails-lifts', 'css' => 'table.mb-16 tr', 'name' => '1/0', 'status' => ['child' => '0/0', 'attribute' => 'aria-label', 'regex' => '/(red|green)/i']],
        'cataloochee-ski-area' => ['url' => 'https://cataloochee.com/the-mountain/snow-report/', 'css' => '.lifts-table tbody tr', 'name' => 0, 'status' => '1/1'],
        'cranmore-mountain' => ['url' => 'https://cranmore.com/snow-report', 'xpath' => "//h2[contains(., 'Lifts')]/following-sibling::*[1][self::div][contains(concat(' ', normalize-space(@class), ' '), ' datatable ')]//div[contains(concat(' ', normalize-space(@class), ' '), ' row ')][@id]", 'name' => '0', 'status' => '1/0'],
        'grand-targhee' => ['url' => 'https://www.grandtarghee.com/mountain/reports-hours/lifts-trails-report', 'css' => '.node--type-lift', 'name' => '0/0/0', 'status' => ['child' => '2', 'attribute' => 'title']],
        'granite-peak' => ['url' => 'https://www.skigranitepeak.com/mountain-info/mountain-report', 'css' => 'div.lift-title', 'name' => '1', 'status' => ['child' => '0/0', 'attribute' => 'title']],
        'greek-peak' => ['url' => 'https://www.greekpeak.net/ski-ride/current-conditions/', 'xpath' => "//*[@id='gp-lift-table']//tr[td[contains(concat(' ', normalize-space(@class), ' '), ' lift-col-name ')]]", 'name' => '0', 'status' => ['child' => '1', 'attribute' => 'class', 'regex' => '/lift-(open|closed)/']],
        'grouse-mountain' => ['url' => 'https://www.grousemountain.com/current_conditions', 'css' => '#lifts li', 'name' => 0, 'status' => '2'],
        'hoodoo' => ['url' => 'https://skihoodoo.com/the-mountain/mountain-lift-status/', 'css' => '#tablepress-10 tbody tr', 'name' => 0, 'status' => ['child' => '1', 'fn' => 'closed-else-open']],
        'loveland-ski-area' => ['url' => 'https://skiloveland.com/trail-lift-report/', 'css' => '.tablepress-table-name', 'name' => ['child' => '.', 'regex' => '/^(.*?)\s*-[^-]*$/'], 'status' => ['child' => '.', 'regex' => '/-\s*([^-]*)$/']],
        'mad-river-glen' => ['url' => 'https://www.madriverglen.com/conditions/', 'css' => '.snowreport_sponsorarea:nth-child(2) table tbody tr', 'name' => 0, 'status' => ['child' => '1/0', 'attribute' => 'src', 'fn' => 'cross-closed']],
        'mission-ridge' => ['url' => 'https://www.missionridge.com/mountain-report/', 'xpath' => "//table[contains(concat(' ', normalize-space(@class), ' '), ' status ')][not(contains(concat(' ', normalize-space(@class), ' '), ' trail '))]//tr[td]", 'name' => '0', 'status' => '1/0'],
        'monarch-mountain' => ['url' => 'https://skimonarch.com/conditions/', 'css' => '.lifts-table tbody tr', 'name' => ['child' => '0', 'fn' => 'strip-paren'], 'status' => ['child' => '1', 'fn' => 'span-or-closed']],
        'mountain-high' => ['url' => 'https://www.mthigh.com/site/trails-and-conditions/conditions/alpine-grooming/@@alpine-grooming', 'css' => '.StatusReport--lifts tbody tr', 'name' => '1/0', 'status' => '2/0'],
        'mt-rose' => ['url' => 'https://skirose.com/snow-report/', 'css' => '#lift-status .rose-name', 'name' => '.', 'status' => '../../+/0'],
        'powderhorn-mountain-resort' => ['url' => 'https://www.powderhorn.com/conditions/', 'css' => '.pgri-clist--lifts .pgri-clist__row', 'name' => '0', 'status' => ['child' => '1', 'attribute' => 'class', 'regex' => '/pill--(\w+)/']],
        'red-lodge-mountain' => ['url' => 'https://www.redlodgemountain.com/mountain/snow-report/', 'css' => '.chair-header.row', 'name' => '1/0', 'status' => ['child' => '0/0/1/0', 'attribute' => 'alt']],
        'sierra-at-tahoe' => ['url' => 'https://sierraattahoe.com/lifts-trails-grooming/', 'css' => '[data-panel="lift-status"] h4', 'name' => '.', 'status' => '../+'],
        'smugglers-notch-resort' => ['url' => 'https://www.smuggs.com/conditions/winter-report/', 'xpath' => "//caption[contains(., 'Lifts')]/following-sibling::*[contains(concat(' ', normalize-space(@class), ' '), ' facility-report_item ')]", 'name' => '0/0', 'status' => '1/0'],
        'sugar-bowl' => ['url' => 'https://www.sugarbowl.com/conditions', 'css' => '.lift_status_top', 'name' => '0/0', 'status' => '1/0'],
        'sun-valley' => ['url' => 'https://www.sunvalley.com/the-mountain/mountain-report/', 'css' => '.mc-lifts__table tbody tr', 'name' => '0', 'status' => ['child' => '2/0', 'attribute' => 'class', 'regex' => '/mc__icon-(\w+)/']],
        'swain' => ['url' => 'https://swain.com/trail-report/', 'xpath' => "//h3[contains(., 'Ski Lifts')]/following-sibling::*[1][self::div]//table//tr[td]", 'name' => '0', 'status' => '1/0'],
        'telluride' => ['url' => 'https://tellurideskiresort.com/snow-report/', 'css' => '.tsr-report-app-lift-status tbody tr', 'name' => 1, 'status' => ['child' => '0/0', 'attribute' => 'class', 'regex' => '/icon-(.+)$/']],
    ];

    /** Intermaps status codes (Sasquatch), as Liftie reads them. */
    const INTERMAPS = [7 => 'closed', 94 => 'closed', 169 => 'open', 126 => 'hold', 205 => 'open', 412 => 'open', 128 => 'closed', 229 => 'closed'];

    /** Rows that are headings, not lifts. */
    const HEADINGS = ['lift', 'lifts', 'name', 'chair', 'chairs', 'status', 'lift name', 'lift status', 'hours'];

    /** A page that says it was last updated longer ago than this isn't today's: its own time is shown, so it reads as old. */
    const OLD_HOURS = 18;

    /** A resort's lifts and, where its recipe has them, runs: ['lifts', 'trails', 'reportedAt']. */
    public static function status(string $slug, string $body, ?Carbon $now = null): array
    {
        $recipe = self::RECIPES[$slug] ?? null;
        $lifts = self::parse($slug, $body);
        $at = null;
        // The newest of the page's update times (Nozawa's map, courses and lifts each have one).
        preg_match_all($recipe['updated'][0] ?? '/(?!)/', $body, $m);
        foreach ($m[1] ?? [] as $time) {
            try {
                $t = Carbon::createFromFormat($recipe['updated'][1], $time, $recipe['updated'][2])->utc();
                $at = !$at || $t->gt($at) ? $t : $at;
            } catch (\Throwable $e) {
                continue;
            }
        }
        return [
            'lifts' => $lifts,
            'trails' => isset($recipe['trails']) ? self::items($recipe['trails'], self::document($body, false), true) : [],
            'reportedAt' => $at && $at->lt(($now ?? Carbon::now())->copy()->subHours(self::OLD_HOURS)) ? $at : null,
        ];
    }

    /** A resort's lifts from its page: [['n', 's', 't' => null, 'a' => null], ...]. */
    public static function parse(string $slug, string $body): array
    {
        $recipe = self::RECIPES[$slug] ?? null;
        if (!$recipe) {
            throw new \InvalidArgumentException("No status recipe for {$slug}");
        }
        return self::items($recipe, self::document($body, !empty($recipe['xml'])));
    }

    protected static function document(string $body, bool $xml): DOMXPath
    {
        $doc = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        if ($xml) {
            $doc->loadXML($body, LIBXML_NONET);
        } else {
            // Dead rows are often left in comments.
            $doc->loadHTML('<?xml encoding="utf-8"?>' . preg_replace('/<!--.*?-->/s', '', $body), LIBXML_NONET);
        }
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        return new DOMXPath($doc);
    }

    /** What a recipe finds: lifts, or runs (with 'd', their rating, instead of a type). */
    protected static function items(array $recipe, DOMXPath $xpath, bool $runs = false): array
    {
        $query = $recipe['xpath'] ?? (new CssSelectorConverter())->toXPath($recipe['css']);
        $items = [];
        foreach ($xpath->query($query) ?: [] as $node) {
            if (!$node instanceof DOMElement) {
                continue;
            }
            $name = self::value($node, $recipe['name']);
            $name = $name === null ? '' : trim(preg_replace('/\s+/u', ' ', $name), " \t\n\r\0\x0B\u{200B}:");
            if ($name === '' || in_array(strtolower($name), self::HEADINGS, true) || mb_strlen($name) > 60 || (isset($recipe['skip']) && preg_match($recipe['skip'], $name))) {
                continue;
            }
            $status = self::word(self::value($node, $recipe['status']), $recipe['words'] ?? []);
            if ($status === null) {
                continue;
            }
            $items[$name] = ['n' => $name, 's' => $status] + ($runs
                ? ['d' => isset($recipe['difficulty']) ? LiftStatus::difficulty(self::value($node, $recipe['difficulty'])) : null, 'a' => null]
                : ['t' => null, 'a' => null]);
        }
        return array_values($items);
    }

    /** A status by the page's own words, else by coerce(). */
    protected static function word(?string $raw, array $words): ?string
    {
        foreach ($words as $pattern => $status) {
            if ($raw !== null && preg_match($pattern, trim($raw))) {
                return $status;
            }
        }
        return self::coerce($raw);
    }

    /** A name or status from a node, by path or by ['child', 'attribute', 'regex', 'fn'], or 'has' (open when it's there). */
    protected static function value(DOMElement $node, $spec): ?string
    {
        if (!is_array($spec)) {
            $spec = ['child' => $spec];
        }
        $target = self::walk($node, (string) ($spec['child'] ?? '.'));
        if (!$target) {
            return null;
        }
        if (($spec['fn'] ?? null) === 'span-or-closed') {
            $span = $target instanceof DOMElement ? $target->getElementsByTagName('span')->item(0) : null;
            return $span ? self::text($span) : 'closed';
        }
        $value = isset($spec['attribute'])
            ? ($target instanceof DOMElement && $target->hasAttribute($spec['attribute']) ? $target->getAttribute($spec['attribute']) : null)
            : self::text($target);
        if ($value === null) {
            return null;
        }
        if (isset($spec['has'])) {
            return str_contains($value, $spec['has']) ? 'open' : 'closed';
        }
        if (isset($spec['regex'])) {
            if (!preg_match($spec['regex'], $value, $m)) {
                return null;
            }
            $value = $m[1] ?? $m[0];
        }
        return match ($spec['fn'] ?? null) {
            'closed-else-open' => $value === '' ? null : (strtolower(trim($value)) === 'closed' ? 'closed' : 'open'),
            'open-else-closed' => preg_match('/open/i', $value) ? 'open' : 'closed',
            'cross-closed' => str_contains($value, 'cross') ? 'closed' : 'open',
            'last-dash' => substr(strrchr('-' . $value, '-'), 1),
            'last-word' => (string) last(preg_split('/\s+/', trim($value))),
            'strip-paren' => preg_replace('/\s+\(.+\)\s*$/', '', $value),
            'lift-prefix' => str_starts_with(trim($value), 'Lift') ? substr(trim($value), 5) : null,
            'intermaps' => self::INTERMAPS[(int) trim($value)] ?? null,
            default => $value,
        };
    }

    /** Follow a path of steps from a node. */
    protected static function walk(DOMNode $node, string $path): ?DOMNode
    {
        foreach (explode('/', $path) as $step) {
            if ($node === null) {
                return null;
            }
            $node = match (true) {
                $step === '.' || $step === '' => $node,
                $step === '..' => $node->parentNode,
                $step === '+' => self::sibling($node, 'nextSibling'),
                $step === '-' => self::sibling($node, 'previousSibling'),
                ctype_digit($step) => self::child($node, (int) $step),
                default => null,
            };
        }
        return $node;
    }

    protected static function child(DOMNode $node, int $index): ?DOMNode
    {
        $i = 0;
        foreach ($node->childNodes as $child) {
            $counts = $child instanceof DOMElement || ($child->nodeType === XML_TEXT_NODE && trim($child->textContent) !== '');
            if ($counts && $i++ === $index) {
                return $child;
            }
        }
        return null;
    }

    /** The next or previous element, or else the nearest text that isn't blank. */
    protected static function sibling(DOMNode $node, string $direction): ?DOMNode
    {
        $text = null;
        for ($n = $node->{$direction}; $n; $n = $n->{$direction}) {
            if ($n instanceof DOMElement) {
                return $n;
            }
            if ($text === null && trim($n->textContent) !== '') {
                $text = $n;
            }
        }
        return $text;
    }

    protected static function text(DOMNode $node): string
    {
        return trim(preg_replace('/\s+/u', ' ', $node->textContent));
    }

    /** A status word, colour or icon name as ours (open, closed, hold, scheduled), or null. */
    public static function coerce(?string $raw): ?string
    {
        $s = strtolower(trim((string) $raw));
        if ($s === '') {
            return null;
        }
        return match (true) {
            (bool) preg_match('/\b(hold|standby|wind|delay)/', $s) => 'hold',
            (bool) preg_match('/\b(sched|expected|opening|soon|pending|later|weekend|tbd)/', $s) => 'scheduled',
            (bool) preg_match('/\b(closed?|red|cross|remove|no|x|off|down|grey|gray|inactive|times)\b/', $s) => 'closed',
            (bool) preg_match('/\b(open|opened|green|yes|tick|check|running|operating|on)\b/', $s) => 'open',
            default => null,
        };
    }
}
