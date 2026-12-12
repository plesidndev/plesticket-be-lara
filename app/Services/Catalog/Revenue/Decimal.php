<?php

namespace App\Services\Catalog\Revenue;

use InvalidArgumentException;

/**
 * The single entry point for revenue money math: exact decimal strings on top of bcmath.
 *
 * Input is parsed from the text of a number and never goes through a float calculation.
 * Results are canonical strings with ten decimals (two for {@see self::ledger()}). Rounding
 * is half away from zero and only happens where a method says so.
 */
final class Decimal
{
    public const SCALE = 10;

    /** Working precision for products, large enough that nothing is lost before the single rounding. */
    private const WORK = 24;

    /** Convert a spreadsheet or database value into a canonical decimal string (ten decimals). */
    public static function parse(mixed $value): string
    {
        return self::roundTo(self::plain($value), self::SCALE);
    }

    public static function add(string $a, string $b): string
    {
        return bcadd($a, $b, self::SCALE);
    }

    public static function sub(string $a, string $b): string
    {
        return bcsub($a, $b, self::SCALE);
    }

    /** Exact product, rounded half away from zero to ten decimals. */
    public static function mul(string $a, string $b): string
    {
        return self::roundTo(bcmul($a, $b, self::WORK), self::SCALE);
    }

    /** `$amount * $percent / 100`, rounded once at ten decimals. */
    public static function percentOf(string $amount, string $percent): string
    {
        return self::roundTo(bcdiv(bcmul($amount, $percent, self::WORK), '100', self::WORK), self::SCALE);
    }

    public static function compare(string $a, string $b): int
    {
        return bccomp($a, $b, self::WORK);
    }

    public static function isZero(string $value): bool
    {
        return bccomp($value, '0', self::WORK) === 0;
    }

    /** Whether the value fits a column with `$integerDigits` digits before the point, e.g. 10 for numeric(20,10). */
    public static function fits(string $value, int $integerDigits): bool
    {
        $limit = '1'.str_repeat('0', $integerDigits);

        return bccomp($value, $limit, self::WORK) < 0 && bccomp($value, '-'.$limit, self::WORK) > 0;
    }

    public static function negate(string $value): string
    {
        return self::isZero($value) ? bcadd('0', '0', self::SCALE) : bcmul($value, '-1', self::SCALE);
    }

    /** Round half away from zero to cents. The ledger is the only place money is rounded this way. */
    public static function ledger(string $value): string
    {
        return self::roundTo($value, 2);
    }

    public static function equalsWithin(string $a, string $b, string $tolerance): bool
    {
        $difference = bcsub($a, $b, self::WORK);

        return bccomp(bccomp($difference, '0', self::WORK) < 0 ? bcmul($difference, '-1', self::WORK) : $difference, $tolerance, self::WORK) <= 0;
    }

    /** Round half away from zero to `$scale` decimals. */
    private static function roundTo(string $value, int $scale): string
    {
        $negative = bccomp($value, '0', self::WORK) < 0;
        $magnitude = $negative ? bcmul($value, '-1', self::WORK) : $value;
        $rounded = bcadd($magnitude, '0.'.str_repeat('0', $scale).'5', $scale + 1);
        $rounded = bcadd($rounded, '0', $scale);

        return $negative && bccomp($rounded, '0', $scale) !== 0 ? '-'.$rounded : $rounded;
    }

    /** The number as a plain decimal string, read from its text (exponent form and thousands separators included). */
    private static function plain(mixed $value): string
    {
        if (is_int($value)) {
            return (string) $value;
        }
        if (is_float($value)) {
            if (! is_finite($value)) {
                throw new InvalidArgumentException('Not a finite number.');
            }
            // The shortest text that reads back as the same float (e.g. 1.5e-7), never a rounded one.
            $value = json_encode($value, JSON_PRESERVE_ZERO_FRACTION);
        } elseif (! is_string($value)) {
            throw new InvalidArgumentException('Not a number.');
        }
        $text = trim(str_replace("\u{00A0}", ' ', $value));
        if (preg_match('/^[+-]?\d{1,3}(,\d{3})+(\.\d+)?$/', $text)) {
            $text = str_replace(',', '', $text);
        }
        if (! preg_match('/^([+-]?)(\d*)(?:\.(\d*))?(?:[eE]([+-]?\d+))?$/', $text, $m) || ($m[2] === '' && ($m[3] ?? '') === '')) {
            throw new InvalidArgumentException('Not a number.');
        }
        $fraction = $m[3] ?? '';
        if (abs((int) ($m[4] ?? 0)) > 100 || strlen($m[2].$fraction) > 200) {
            throw new InvalidArgumentException('Number is out of range.');
        }
        $digits = $m[2].$fraction;
        $scale = strlen($fraction) - (int) ($m[4] ?? 0);
        if ($scale < 0) {
            $digits .= str_repeat('0', -$scale);
            $scale = 0;
        }
        $digits = ltrim($digits, '0');
        if ($digits === '') {
            return '0';
        }
        $digits = str_pad($digits, $scale + 1, '0', STR_PAD_LEFT);

        return ($m[1] === '-' ? '-' : '').($scale === 0 ? $digits : substr($digits, 0, -$scale).'.'.substr($digits, -$scale));
    }
}
