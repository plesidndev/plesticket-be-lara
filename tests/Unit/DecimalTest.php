<?php

namespace Tests\Unit;

use App\Services\Catalog\Revenue\Decimal;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class DecimalTest extends TestCase
{
    public function test_numbers_are_read_from_their_text_without_float_noise(): void
    {
        $cases = [
            [0.00001234, '0.0000123400'], [1.5E-7, '0.0000001500'], ['1.5E-7', '0.0000001500'], ['1.5e-7', '0.0000001500'],
            [0.1, '0.1000000000'], [0.30000000000000004, '0.3000000000'], [123.4567890123, '123.4567890123'],
            ['0.0123 ', '0.0123000000'], [" 12.50\u{00A0}", '12.5000000000'], ['1,234.5', '1234.5000000000'], ['-0.0123', '-0.0123000000'],
            [-0.00001234, '-0.0000123400'], ['-1.5E-7', '-0.0000001500'], ['2E3', '2000.0000000000'], ['2.5E+2', '250.0000000000'],
            [12, '12.0000000000'], [-7, '-7.0000000000'], [0, '0.0000000000'], ['-0', '0.0000000000'], ['-0.0000000000', '0.0000000000'],
            ['.5', '0.5000000000'], ['5.', '5.0000000000'], ['0.1234567890', '0.1234567890'], ['0.12345678905', '0.1234567891'], ['-0.12345678905', '-0.1234567891'],
            ['0.00000000004', '0.0000000000'], ['-0.00000000004', '0.0000000000'], [1.0E+25, '10000000000000000000000000.0000000000'],
        ];
        foreach ($cases as [$input, $expected]) {
            $this->assertSame($expected, Decimal::parse($input), var_export($input, true));
        }
    }

    public function test_anything_that_is_not_a_number_is_rejected(): void
    {
        foreach (['', ' ', 'abc', '1.2.3', '12,34', '1e', 'e5', '--1', '0x10', '1 000', null, true, [], NAN, INF] as $input) {
            try {
                Decimal::parse($input);
                $this->fail('Accepted '.var_export($input, true));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_addition_subtraction_and_negation_are_exact(): void
    {
        $this->assertSame('0.3000000000', Decimal::add('0.1000000000', '0.2000000000'));
        $this->assertSame('0.0000000001', Decimal::add('0.0000000000', '0.0000000001'));
        $this->assertSame('-0.1000000000', Decimal::sub('0.2000000000', '0.3000000000'));
        $this->assertSame('0.0000000000', Decimal::sub('1.2345678901', '1.2345678901'));
        $this->assertSame('99999999999.9999999999', Decimal::add('99999999999.9999999998', '0.0000000001'));
        $this->assertSame('-5.5000000000', Decimal::negate('5.5'));
        $this->assertSame('5.5000000000', Decimal::negate('-5.5'));
        $this->assertSame('0.0000000000', Decimal::negate('0'));
        $sum = '0.0000000000';
        for ($i = 0; $i < 1000; $i++) {
            $sum = Decimal::add($sum, '0.0000000001');
        }
        $this->assertSame('0.0000001000', $sum);
    }

    public function test_multiplication_and_percentages_round_once_half_away_from_zero(): void
    {
        $this->assertSame('0.7000000000', Decimal::percentOf('1', '70'));
        $this->assertSame('0.0000000002', Decimal::percentOf('0.0000000003', '70'));
        $this->assertSame('-0.0000000002', Decimal::percentOf('-0.0000000003', '70'));
        $this->assertSame('0.0000000000', Decimal::percentOf('0.0000000001', '49'));
        $this->assertSame('0.0000000001', Decimal::percentOf('0.0000000001', '50'));
        $this->assertSame('1479946.0000000000', Decimal::percentOf('1479946', '100'));
        $this->assertSame('0.0000000000', Decimal::percentOf('12345.6789', '0'));
        $this->assertSame('3.0000000000', Decimal::mul('1.5', '2'));
        $this->assertSame('-3.0000000000', Decimal::mul('-1.5', '2'));
        $this->assertSame('0.0000000001', Decimal::mul('0.00000001', '0.01'));
    }

    public function test_the_ledger_rounds_half_away_from_zero_to_cents(): void
    {
        foreach ([['0.004999999999', '0.00'], ['0.005', '0.01'], ['0.015', '0.02'], ['1.005', '1.01'], ['2.675', '2.68'], ['-0.005', '-0.01'], ['-0.004', '0.00'], ['-1.994', '-1.99'], ['123.455', '123.46'], ['0', '0.00'], ['1479946', '1479946.00']] as [$value, $expected]) {
            $this->assertSame($expected, Decimal::ledger($value), $value);
        }
    }

    public function test_comparison_and_tolerance(): void
    {
        $this->assertSame(0, Decimal::compare('1.0', '1.0000000000'));
        $this->assertSame(-1, Decimal::compare('-1', '0'));
        $this->assertSame(1, Decimal::compare('0.0000000001', '0'));
        $this->assertTrue(Decimal::isZero('0.0000000000'));
        $this->assertFalse(Decimal::isZero('0.0000000001'));
        $this->assertTrue(Decimal::equalsWithin('10.0000009', '10', '0.000001'));
        $this->assertTrue(Decimal::equalsWithin('10', '10.000001', '0.000001'));
        $this->assertFalse(Decimal::equalsWithin('10.0000011', '10', '0.000001'));
    }

    public function test_known_cases_hold_for_a_few_hundred_generated_values(): void
    {
        mt_srand(20261213);
        for ($i = 0; $i < 300; $i++) {
            $units = random_int(-9_000_000_000, 9_000_000_000);
            $other = random_int(-9_000_000_000, 9_000_000_000);
            $a = $this->fromUnits($units);
            $b = $this->fromUnits($other);
            $this->assertSame($this->fromUnits($units + $other), Decimal::add($a, $b));
            $this->assertSame($this->fromUnits($units - $other), Decimal::sub($a, $b));
            $this->assertSame($units <=> $other, Decimal::compare($a, $b));
            $this->assertSame($a, Decimal::parse($a));
            // x% of a value in whole units: the result is the integer division rounded half away from zero.
            $percent = random_int(0, 10000);
            $expected = $this->roundDiv($units * $percent, 10000);
            $this->assertSame($this->fromUnits($expected), Decimal::percentOf($a, number_format($percent / 100, 2, '.', '')), "$a x $percent/100");
        }
    }

    /** Ten-decimal text for a number of 1e-10 units. */
    private function fromUnits(int $units): string
    {
        $sign = $units < 0 ? '-' : '';
        $digits = str_pad((string) abs($units), 11, '0', STR_PAD_LEFT);

        return $sign.substr($digits, 0, -10).'.'.substr($digits, -10);
    }

    private function roundDiv(int $numerator, int $denominator): int
    {
        $quotient = intdiv(abs($numerator), $denominator);
        if ((abs($numerator) % $denominator) * 2 >= $denominator) {
            $quotient++;
        }

        return $numerator < 0 ? -$quotient : $quotient;
    }
}
