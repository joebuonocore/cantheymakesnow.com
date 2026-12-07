<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

use October\Rain\Parse\Yaml;

/**
 * The history of snowmaking timeline (/snowmaking-history), from
 * data/snowmaking-history.yaml: eras with their events, and the sources
 * numbered in the order the page first cites them.
 */
class SnowmakingHistory
{
    const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

    public static function path(): string
    {
        return __DIR__ . '/../data/snowmaking-history.yaml';
    }

    /** The YAML as written: categories, eras, events and sources. */
    public static function raw(): array
    {
        return (new Yaml())->parseFile(self::path());
    }

    /**
     * Everything the page needs:
     * - categories: id => label
     * - eras: each with its events, every event with label, datetime,
     *   categoryLabel and cites (source numbers)
     * - sources: numbered list, [n, id, text, url]
     * - num: source id => number, for citations in the page's own text
     *
     * $textCites: source ids the page cites in its own text before the
     * timeline (numbered first, in that order).
     */
    public static function build(array $textCites = []): array
    {
        $data = self::raw();
        $num = [];
        $number = function (string $id) use (&$num) {
            return $num[$id] ??= count($num) + 1;
        };
        foreach ($textCites as $id) {
            $number($id);
        }

        $eras = [];
        foreach ($data['eras'] as $era) {
            $era['events'] = [];
            $eras[$era['id']] = $era;
        }
        foreach ($data['events'] as $event) {
            $event['label'] = self::label((string) $event['date'], $event['precision']);
            $event['datetime'] = self::datetime((string) $event['date'], $event['precision']);
            $event['categoryLabel'] = $data['categories'][$event['category']] ?? $event['category'];
            $event['cites'] = array_map($number, $event['sources']);
            $eras[$event['era']]['events'][] = $event;
        }

        // Sources cited nowhere yet (only in later page text) come last, in file order.
        $byId = array_column($data['sources'], null, 'id');
        foreach (array_keys($byId) as $id) {
            $number($id);
        }
        $sources = [];
        foreach ($num as $id => $n) {
            $sources[] = ['n' => $n, 'id' => $id, 'text' => $byId[$id]['text'] ?? $id, 'url' => $byId[$id]['url'] ?? null];
        }

        return [
            'categories' => $data['categories'],
            'eras' => array_values($eras),
            'sources' => $sources,
            'num' => $num,
        ];
    }

    /**
     * Date label by precision: "Dec 14, 1950", "Dec 1950", "1950",
     * "Winter 1950–51", "1940s", "c. 1966".
     */
    public static function label(string $date, string $precision): string
    {
        $parts = array_map('intval', explode('-', $date));
        $year = $parts[0];
        return match ($precision) {
            'day' => self::MONTHS[$parts[1] - 1] . ' ' . $parts[2] . ', ' . $year,
            'month' => self::MONTHS[$parts[1] - 1] . ' ' . $year,
            'season' => 'Winter ' . $year . '–' . sprintf('%02d', ($year + 1) % 100),
            'decade' => $year . 's',
            'circa' => 'c. ' . $year,
            default => (string) $year,
        };
    }

    /** Machine-readable date for <time datetime>. */
    public static function datetime(string $date, string $precision): string
    {
        $parts = explode('-', $date);
        return match ($precision) {
            'day' => implode('-', array_slice($parts, 0, 3)),
            'month' => implode('-', array_slice($parts, 0, 2)),
            default => $parts[0],
        };
    }
}
