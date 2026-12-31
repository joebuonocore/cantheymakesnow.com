<?php

use PHPUnit\Framework\TestCase;
use AlbrightLabs\CanTheyMakeSnow\Classes\Formula;

require_once __DIR__ . '/../../classes/Formula.php';

/** Equations typeset as MathML: what's drawn is what was written, and what How it works shows is the maths we use. */
class FormulaTest extends TestCase
{
    /** Without the wrapping and the annotation: what a reader sees. */
    private function drawn(string $line): string
    {
        $html = Formula::html($line);
        $this->assertStringContainsString('<annotation encoding="text/plain">' . e($line) . '</annotation>', $html);
        $math = new \DOMDocument();
        $this->assertTrue($math->loadXML($html), "well-formed: {$line}");
        return preg_replace('#^<math><semantics><mrow>|</mrow><annotation.*$#s', '', $html);
    }

    /** The drawn maths worked out, by reading it back from the MathML. */
    private function value(\DOMNode $n, array $v): string
    {
        $kids = array_values(array_filter(iterator_to_array($n->childNodes), fn ($c) => $c->nodeType === XML_ELEMENT_NODE));
        $all = fn () => implode('', array_map(fn ($c) => $this->value($c, $v), $kids));
        return match ($n->nodeName) {
            'mfrac' => '((' . $this->value($kids[0], $v) . ')/(' . $this->value($kids[1], $v) . '))',
            'msup' => '((' . $this->value($kids[0], $v) . ')**(' . $this->value($kids[1], $v) . '))',
            'msub' => '(' . $v[$n->textContent] . ')',
            'mn' => str_replace([',', '−'], ['', '-'], $n->textContent),
            'mi' => '(' . $v[$n->textContent] . ')',
            'mo' => ['·' => '*', '×' => '*', '−' => '-', '+' => '+', '(' => '(', ')' => ')'][$n->textContent],
            default => $all(),
        };
    }

    private function work(string $line, array $v): float
    {
        $math = new \DOMDocument();
        $math->loadXML('<x>' . $this->drawn($line) . '</x>');
        return eval('return ' . $this->value($math->documentElement, $v + ['e' => M_E]) . ';');
    }

    /** The equations on How it works, as they stand on the page. */
    private function shown(): array
    {
        $page = file_get_contents(__DIR__ . '/../../../../../themes/site/pages/how-it-works.htm');
        preg_match_all("/name: '([^']+)', is: '([^']+)'/", $page, $where);
        preg_match_all("/partial 'formula' main='([^']+)'/", $page, $main);
        return [array_combine($where[1], $where[2]), $main[1]];
    }

    public function testThePagesEquationsWorkOutRight()
    {
        [$where, $main] = $this->shown();
        $this->assertCount(2, $main);
        // Magnus: 6.1094 hPa at 0 °C, about 23.3 at 20 °C.
        $this->assertEqualsWithDelta(6.1094, $this->work($where['e_s(t)'], ['t' => 0]), 0.0001);
        $this->assertEqualsWithDelta(23.33, $this->work($where['e_s(t)'], ['t' => 20]), 0.05);
        // The standard atmosphere: sea level, and 3,000 m (701 hPa).
        $this->assertEqualsWithDelta(1013.25, $this->work($where['p'], ['z' => 0]), 0.001);
        $p = $this->work($where['p'], ['z' => 3000]);
        $this->assertEqualsWithDelta(701.1, $p, 0.3);
        $this->assertEqualsWithDelta(0.65, $this->work($where['γ'], ['p' => 1013.25]), 0.01);
        // The main one, solved with the page's own e_s and γ, gives the wet-bulbs the page quotes for 0 °C and 50%.
        $this->assertSame('e_s(Tw) − γ · (T − Tw) = RH/100 · e_s(T)', $main[0]);
        $es = fn (float $t) => $this->work($where['e_s(t)'], ['t' => $t]);
        foreach ([[0, -2.90], [3000, -3.62]] as [$z, $quoted]) {
            $gamma = $this->work($where['γ'], ['p' => $this->work($where['p'], ['z' => $z])]);
            for ([$low, $high] = [-20.0, 0.0]; $high - $low > 0.0001;) {
                $tw = ($low + $high) / 2;
                $es($tw) - $gamma * (0 - $tw) > 50 / 100 * $es(0) ? $high = $tw : $low = $tw;
            }
            $this->assertEqualsWithDelta($quoted, $tw, 0.02, "{$z} m");
        }
        // Humidity from a dewpoint: all of it at the dewpoint, and 53% for 0 °C over a dewpoint of -8.5.
        $rh = substr($main[1], strlen('RH = '));
        $this->assertEqualsWithDelta(100, $this->work($rh, ['T' => -5, 'Td' => -5]), 0.0001);
        $this->assertEqualsWithDelta(52.6, $this->work($rh, ['T' => 0, 'Td' => -8.5]), 0.6);
    }

    public function testFractionsStackAndBracketsGoWhereTheyAreNotNeeded()
    {
        $this->assertSame('<mfrac><mrow><mn>1005</mn><mo>·</mo><mi class="fx-var">p</mi></mrow><mrow><mn>0.622</mn><mo>·</mo><mn>2,501,000</mn></mrow></mfrac>', $this->drawn('1005 · p / (0.622 · 2,501,000)'));
        // Kept where they matter: a sum that's multiplied, and a fraction raised to a power.
        $this->assertStringContainsString('<mo>(</mo>', $this->drawn('γ · (T − Tw)'));
        $this->assertSame(2 ** 3 / 4 ** 3, $this->work('(2 / 4)^3', []));
        $this->assertStringNotContainsString('<mo>(</mo>', $this->drawn('100 · (T / p)'));
        $this->assertStringContainsString('<mo>(</mo>', $this->drawn('100 · (T / p + t / z)'));
        // A function keeps its brackets, whatever is in them; so does a power of ten that's raised again.
        $this->assertStringContainsString('</msub><mrow><mo>(</mo><mfrac>', $this->drawn('e_s(T / p)'));
        $this->assertStringContainsString('<msup><mrow><mrow><mo>(</mo>', $this->drawn('2×10⁻⁵^2'));
        $this->assertStringContainsString('<msup><mn>10</mn><mn>−5</mn></msup>', $this->drawn('2.25577×10⁻⁵'));
        $this->assertStringContainsString('<msub class="fx-var"><mi>T</mi><mi>w</mi></msub>', $this->drawn('Tw'));
    }

    public function testAnythingItCannotReadIsRefused()
    {
        foreach (['T +', '(T', 'T)', 'T % 2', 'Tq + 1', '<b>T</b>', ''] as $line) {
            try {
                Formula::html($line);
                $this->fail("accepted: {$line}");
            } catch (\InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }
}
