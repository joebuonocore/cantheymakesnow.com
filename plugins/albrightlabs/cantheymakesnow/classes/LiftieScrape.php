<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use Symfony\Component\CssSelector\CssSelectorConverter;

/**
 * Lift status read from resorts' own status pages (lifts only, no trails).
 *
 * The recipes are ported from Liftie (https://github.com/pirxpilot/liftie),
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
    const RECIPES = [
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
        'sasquatch-mountain-resort' => ['url' => 'https://skiron.intermaps.com/get_data.asp?link=http://sdds4.intermaps.com/sdds4_db_xml/default.aspx?region_id=3990', 'xml' => true, 'xpath' => "//ELEMENTGROUP[@NAME='LIFT']/ELEMENT", 'name' => 2, 'status' => ['child' => '4', 'fn' => 'intermaps']],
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

    /** A resort's lifts from its page: [['n', 's', 't' => null, 'a' => null], ...]. */
    public static function parse(string $slug, string $body): array
    {
        $recipe = self::RECIPES[$slug] ?? null;
        if (!$recipe) {
            throw new \InvalidArgumentException("No status recipe for {$slug}");
        }
        $doc = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        if (!empty($recipe['xml'])) {
            $doc->loadXML($body, LIBXML_NONET);
        } else {
            $doc->loadHTML('<?xml encoding="utf-8"?>' . $body, LIBXML_NONET);
        }
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $xpath = new DOMXPath($doc);
        $query = $recipe['xpath'] ?? (new CssSelectorConverter())->toXPath($recipe['css']);
        $lifts = [];
        foreach ($xpath->query($query) ?: [] as $node) {
            if (!$node instanceof DOMElement) {
                continue;
            }
            $name = self::value($node, $recipe['name']);
            $name = $name === null ? '' : trim(preg_replace('/\s+/u', ' ', $name), " \t\n\r\0\x0B\u{200B}:");
            if ($name === '' || in_array(strtolower($name), self::HEADINGS, true) || mb_strlen($name) > 60) {
                continue;
            }
            $status = self::coerce(self::value($node, $recipe['status']));
            if ($status === null) {
                continue;
            }
            $lifts[$name] = ['n' => $name, 's' => $status, 't' => null, 'a' => null];
        }
        return array_values($lifts);
    }

    /** A name or status from a node, by path or by ['child', 'attribute', 'regex', 'fn']. */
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
