<?php

use PHPUnit\Framework\TestCase;
use AlbrightLabs\CanTheyMakeSnow\Classes\Formula;

require_once __DIR__ . '/../../classes/Formula.php';

/** Equations with their parts marked: the right parts, and not a character of the text changed. */
class FormulaTest extends TestCase
{
    const EQUATIONS = [
        'e_s(Tw) − γ · (T − Tw) = RH/100 · e_s(T)',
        '6.1094 · e^(17.625·t / (243.04 + t))',
        '1005 · p / (0.622 · 2,501,000)',
        '1013.25 · (1 − 2.25577×10⁻⁵ · z)^5.25588',
        'RH = 100 · e^(17.625·Td / (243.04 + Td)) / e^(17.625·T / (243.04 + T))',
    ];

    private function parts(string $html, string $pattern): array
    {
        preg_match_all($pattern, $html, $m);
        return $m[1];
    }

    public function testTheTextStaysAsWritten()
    {
        foreach (self::EQUATIONS as $text) {
            $html = Formula::html($text);
            $this->assertSame($text, html_entity_decode(strip_tags($html), ENT_QUOTES));
            foreach (['span', 'var'] as $tag) {
                $this->assertSame(substr_count($html, "<{$tag}"), substr_count($html, "</{$tag}>"), $text);
            }
        }
    }

    public function testEachPartIsMarkedForWhatItIs()
    {
        $html = Formula::html(self::EQUATIONS[0]);
        $this->assertSame(['Tw', 'γ', 'T', 'Tw', 'RH', 'T'], $this->parts($html, '#<var>(.*?)</var>#'));
        $this->assertSame(['e_s', 'e_s'], $this->parts($html, '#fx-fn">(.*?)<#'));
        $this->assertSame(['100'], $this->parts($html, '#fx-num">(.*?)<#'));
        // A number is one piece, with its commas and its power of ten.
        $this->assertSame(['1013.25', '1', '2.25577×10⁻⁵', '5.25588'], $this->parts(Formula::html(self::EQUATIONS[3]), '#fx-num">(.*?)<#'));
        $this->assertSame(['1005', '0.622', '2,501,000'], $this->parts(Formula::html(self::EQUATIONS[2]), '#fx-num">(.*?)<#'));
        // Td is a variable of its own, e before ^ a function; innermost brackets hold together.
        $html = Formula::html(self::EQUATIONS[4]);
        $this->assertSame(['RH', 'Td', 'Td', 'T', 'T'], $this->parts($html, '#<var>(.*?)</var>#'));
        $this->assertSame(2, substr_count($html, 'fx-group'));
        $this->assertStringContainsString('(243.04 + Td)', strip_tags(explode('fx-group">', $html)[1]));
    }

    public function testWordsAndMarkupAreLeftAlone()
    {
        $this->assertSame([], $this->parts(Formula::html('the temperature at the top'), '#<var>(.*?)</var>#'));
        $this->assertStringNotContainsString('<b>', Formula::html('<b>T</b> = 1'));
        $this->assertSame('', Formula::html(''));
    }
}
