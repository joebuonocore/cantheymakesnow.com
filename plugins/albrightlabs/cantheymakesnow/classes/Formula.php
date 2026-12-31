<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

/**
 * An equation written on one line ("γ = 1005 · p / (0.622 · 2,501,000)") as typeset maths: MathML, which every
 * current browser draws itself, with stacked fractions, raised powers and the parts marked for their colours
 * (.formula in custom.css): variables, functions, numbers. The line itself goes along as the annotation, for
 * whatever reads the page without drawing it. Twig: {{ '...'|formula }}, or partials/formula.htm for a block.
 *
 * What it understands: = ≈ + − · / ^ and brackets, numbers (2,501,000 and 2.25577×10⁻⁵), the variables RH, T, Tw,
 * Td, t, p, z and γ, and e and e_s. "a · b / c" has all of "a · b" over c. Brackets go where a fraction's line or a raised power
 * already says what belongs together. Anything else is an error, so a typo can't publish a wrong equation.
 */
class Formula
{
    const TOKENS = '/\s*(?:(?<fn>e_s|e)(?![\p{L}_])|(?<var>RH|T[wd]?|t|p|z|γ)(?![\p{L}_])|(?<num>\d[\d,]*(?:\.\d+)?)(?:×10(?<neg>⁻?)(?<pow>[⁰¹²³⁴⁵⁶⁷⁸⁹]+))?|(?<op>[=≈+−·\/^()]))/Au';

    protected array $tokens = [];
    protected int $at = 0;

    public static function html(string $line): string
    {
        $math = (new self($line))->equation();
        return '<math><semantics><mrow>' . $math . '</mrow><annotation encoding="text/plain">' . e($line) . '</annotation></semantics></math>';
    }

    public function __construct(string $line)
    {
        $line = trim($line);
        for ($at = 0; $at < strlen($line); $at += strlen($m[0])) {
            if (!preg_match(self::TOKENS, $line, $m, PREG_UNMATCHED_AS_NULL, $at)) {
                throw new \InvalidArgumentException('Not an equation Formula can read, from "' . substr($line, $at) . '"');
            }
            $this->tokens[] = array_filter($m, fn ($v, $k) => is_string($k) && $v !== null, ARRAY_FILTER_USE_BOTH);
        }
    }

    protected function op(string ...$ops): ?string
    {
        $op = $this->tokens[$this->at]['op'] ?? null;
        return $op !== null && in_array($op, $ops, true) ? $op : null;
    }

    protected function take(string ...$ops): ?string
    {
        $op = $this->op(...$ops);
        $this->at += $op !== null ? 1 : 0;
        return $op;
    }

    protected static function sign(string $sign): string
    {
        return '<mo>' . $sign . '</mo>';
    }

    protected function equation(): string
    {
        $out = $this->sum();
        while ($sign = $this->take('=', '≈')) {
            $out .= self::sign($sign) . $this->sum();
        }
        if ($this->at < count($this->tokens)) {
            throw new \InvalidArgumentException('Something is left over at the end of the equation');
        }
        return $out;
    }

    protected function sum(): string
    {
        $out = $this->product();
        while ($sign = $this->take('+', '−')) {
            $out .= self::sign($sign) . $this->product();
        }
        return $out;
    }

    /** Things multiplied and divided: everything before a "/" goes over what follows it. */
    protected function product(): string
    {
        $out = [$this->power()];
        while ($sign = $this->take('·', '/')) {
            $next = $this->power();
            if ($sign === '/') {
                $over = count($out) === 1 ? $out[0]['bare'] : implode(self::sign('·'), array_column($out, 'shown'));
                $fraction = '<mfrac><mrow>' . $over . '</mrow><mrow>' . $next['bare'] . '</mrow></mfrac>';
                $out = [['shown' => $fraction, 'bare' => $fraction]];
            } else {
                $out[] = $next;
            }
        }
        return implode(self::sign('·'), array_column($out, 'shown'));
    }

    /** ['shown' => with its brackets, 'bare' => without, for a fraction or a power]. */
    protected function power(): array
    {
        $base = $this->single();
        if (!$this->take('^')) {
            return $base;
        }
        $power = '<msup><mrow>' . ($base['held'] ?? $base['shown']) . '</mrow><mrow>' . $this->single()['bare'] . '</mrow></msup>';
        return ['shown' => $power, 'bare' => $power];
    }

    /** Where the fraction a text starts with ends (the start of its closing tag). */
    protected static function closes(string $html): int
    {
        preg_match_all('#</?mfrac>#', $html, $tags, PREG_OFFSET_CAPTURE);
        $deep = 0;
        foreach ($tags[0] as [$tag, $at]) {
            $deep += $tag === '<mfrac>' ? 1 : -1;
            if (!$deep) {
                return $at;
            }
        }
        return 0;
    }

    protected function single(): array
    {
        if ($this->take('(')) {
            $inside = $this->sum();
            if (!$this->take(')')) {
                throw new \InvalidArgumentException('A bracket is never closed');
            }
            $held = '<mrow><mo>(</mo>' . $inside . '<mo>)</mo></mrow>';
            // (A fraction by itself needs no brackets, unless it's raised to a power.)
            $alone = str_starts_with($inside, '<mfrac>') && strpos($inside, '</mfrac>', self::closes($inside)) === strlen($inside) - 8;
            return ['shown' => $alone ? $inside : $held, 'bare' => $inside, 'held' => $held];
        }
        $t = $this->tokens[$this->at] ?? [];
        $this->at++;
        if (isset($t['num'])) {
            $out = '<mn>' . $t['num'] . '</mn>';
            if (isset($t['pow'])) {
                $power = ($t['neg'] !== '' ? '−' : '') . strtr($t['pow'], ['⁰' => '0', '¹' => '1', '²' => '2', '³' => '3', '⁴' => '4', '⁵' => '5', '⁶' => '6', '⁷' => '7', '⁸' => '8', '⁹' => '9']);
                $out = '<mrow>' . $out . '<mo>×</mo><msup><mn>10</mn><mn>' . $power . '</mn></msup></mrow>';
                return ['shown' => $out, 'bare' => $out, 'held' => '<mrow><mo>(</mo>' . $out . '<mo>)</mo></mrow>'];
            }
        } elseif (isset($t['var'])) {
            // (T with its small w or d; RH stands upright, as two letters that are one name.)
            $out = match (true) {
                strlen($t['var']) === 2 && $t['var'][0] === 'T' => '<msub class="fx-var"><mi>T</mi><mi>' . $t['var'][1] . '</mi></msub>',
                default => '<mi class="fx-var">' . $t['var'] . '</mi>',
            };
        } elseif (isset($t['fn'])) {
            $out = $t['fn'] === 'e_s' ? '<msub class="fx-fn"><mi>e</mi><mi>s</mi></msub>' : '<mi class="fx-fn">e</mi>';
            // A function and what it's of: e_s(T).
            if ($t['fn'] === 'e_s' && $this->op('(')) {
                $out = '<mrow>' . $out . $this->single()['held'] . '</mrow>'; // (always with its brackets)
            }
        } else {
            throw new \InvalidArgumentException('Something is missing in the equation');
        }
        return ['shown' => $out, 'bare' => $out];
    }
}
