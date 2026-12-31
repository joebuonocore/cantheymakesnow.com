<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

/**
 * An equation as plain text ("γ = 1005 · p / (0.622 · 2,501,000)") with its parts marked, so CSS can tell
 * them apart (.formula in custom.css): variables (var, in italics, as in the text around it), functions,
 * numbers and signs; brackets with none inside them stay on one line (fx-group). The text itself doesn't change, so it still copies, and reads aloud, as written.
 * Twig: {{ '...'|formula }}, or partials/formula.htm for a block of them. Every equation on the site goes through this.
 */
class Formula
{
    const PARTS = '/(?<fn>\be_s(?=\()|\be(?=\^))'
        . '|(?<var>(?<![\p{L}_])(?:RH|T[wd]?|t|p|z|γ)(?![\p{L}_]))'
        . '|(?<num>\d[\d,]*(?:\.\d+)?(?:×10[⁻⁺]?[⁰¹²³⁴⁵⁶⁷⁸⁹]+)?)'
        . '|(?<op>[=≈+−·×\/^()])/u';

    public static function html(string $text): string
    {
        $out = '';
        $at = 0;
        // Where the innermost brackets open and close: "(243.04 + t)" shouldn't break across lines.
        preg_match_all('/\([^()]*\)/', $text, $groups, PREG_OFFSET_CAPTURE);
        $opens = $closes = [];
        foreach ($groups[0] as [$group, $from]) {
            $opens[$from] = $closes[$from + strlen($group) - 1] = true;
        }
        preg_match_all(self::PARTS, $text, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL);
        foreach ($all as $m) {
            [$part, $from] = $m[0];
            $out .= e(substr($text, $at, $from - $at));
            $at = $from + strlen($part);
            $out .= (isset($opens[$from]) ? '<span class="fx-group">' : '') . match (true) {
                $m['var'][0] !== null => '<var>' . e($part) . '</var>',
                $m['fn'][0] !== null => '<span class="fx-fn">' . e($part) . '</span>',
                $m['num'][0] !== null => '<span class="fx-num">' . e($part) . '</span>',
                default => '<span class="fx-op">' . e($part) . '</span>',
            } . (isset($closes[$from]) ? '</span>' : '');
        }
        return $out . e(substr($text, $at));
    }
}
