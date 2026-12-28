<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

/**
 * Text formatting for one unit system: 'f' (°F, inches, mph, feet, miles, acres) or 'c'
 * (°C, cm, km/h, metres, kilometres, hectares). Used by the theme's markup filters, which render both
 * systems and let CSS show one, and by emails, which use the
 * subscriber's choice. Negative numbers use a true minus sign.
 */
class Units
{
    public static function temp(float $celsius, string $system, int $decimals = 0): string
    {
        $value = $system === 'f' ? $celsius * 9 / 5 + 32 : $celsius;
        return self::number($value, $decimals) . ($system === 'f' ? '°F' : '°C');
    }

    /**
     * Snow depth: tenths below one inch (or 2 cm), whole numbers above.
     */
    public static function snow(float $inches, string $system): string
    {
        if ($system === 'f') {
            return self::number($inches, $inches >= 0.05 && $inches < 0.95 ? 1 : 0) . '″';
        }
        $cm = $inches * 2.54;
        return self::number($cm, $cm >= 0.05 && $cm < 1.95 ? 1 : 0) . ' cm'; // never "0.0"
    }

    /**
     * "4–8″" / "10–20 cm"; "<1″" when the low end is zero.
     */
    public static function snowRange(float $lo, float $hi, string $system): string
    {
        if ($lo <= 0) {
            return '<' . self::snow($hi, $system);
        }
        $suffix = $system === 'f' ? '″' : ' cm';
        $factor = $system === 'f' ? 1 : 2.54;
        // Ends that round to the same number: one amount.
        if (self::number($lo * $factor, 0) === self::number($hi * $factor, 0)) {
            return self::snow($hi, $system);
        }
        return self::number($lo * $factor, 0) . '–' . self::number($hi * $factor, 0) . $suffix;
    }

    public static function speed(float $mph, string $system): string
    {
        return $system === 'f'
            ? self::number($mph, 0) . ' mph'
            : self::number($mph * 1.609344, 0) . ' km/h';
    }

    /** A height or a vertical drop: "3,882 ft" / "1,183 m". */
    public static function height(float $feet, string $system): string
    {
        return $system === 'f' ? self::number($feet, 0) . ' ft' : self::number($feet / 3.28084, 0) . ' m';
    }

    /** A distance: "124 mi" / "200 km". */
    public static function distance(float $miles, string $system): string
    {
        return $system === 'f' ? self::number($miles, 0) . ' mi' : self::number($miles * 1.609344, 0) . ' km';
    }

    /** A length of runs: one decimal under ten, since a green run can be a few hundred metres. */
    public static function length(float $miles, string $system): string
    {
        $value = $system === 'f' ? $miles : $miles * 1.609344;
        $text = $value > 0 && $value < 0.05 ? 'under 0.1' : preg_replace('/\.0$/', '', self::number($value, $value < 9.95 ? 1 : 0));
        return $text . ($system === 'f' ? ' mi' : ' km');
    }

    /** An area, or part of a larger one: "600 acres", "600 of 1,509 acres" / "243 of 611 ha". */
    public static function area(float $acres, string $system, ?float $of = null): string
    {
        $factor = $system === 'f' ? 1 : 0.404686;
        $text = fn (float $a) => self::number($a * $factor, $a * $factor < 10 ? 1 : 0);
        $unit = $system === 'c' ? ' ha' : ($of === null && $acres == 1 ? ' acre' : ' acres');
        return preg_replace('/\.0\b/', '', $text($acres) . ($of === null ? '' : ' of ' . $text($of))) . $unit;
    }

    /** A price in its own currency: "$1,529", "¥77,800", "A$1,169", "NZ$1,579", "C$489", "€412", "CHF 389". */
    public static function money(float $amount, ?string $currency = 'USD'): string
    {
        $signs = ['USD' => '$', 'JPY' => '¥', 'AUD' => 'A$', 'NZD' => 'NZ$', 'CAD' => 'C$', 'EUR' => '€', 'CHF' => 'CHF '];
        $currency = $currency ?: 'USD';
        return ($signs[$currency] ?? $currency . ' ') . number_format($amount);
    }

    protected static function number(float $value, int $decimals): string
    {
        $text = number_format(round($value, $decimals), $decimals);
        if ((float) $text == 0) {
            $text = ltrim($text, '-');
        }
        return str_replace('-', "\u{2212}", $text);
    }
}
