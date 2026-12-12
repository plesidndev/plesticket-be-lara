<?php

namespace App\Casts;

use App\Services\Catalog\Revenue\Decimal;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * Money columns are always read and written as decimal strings, never as the float a driver may hand back.
 * `DecimalString::class.':2'` for cents (ledger, shares); the default is ten decimals.
 */
class DecimalString implements CastsAttributes
{
    public function __construct(private readonly int $scale = Decimal::SCALE) {}

    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value === null ? null : $this->format($value);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value === null ? null : $this->format($value);
    }

    private function format(mixed $value): string
    {
        $decimal = Decimal::parse($value);

        return $this->scale === 2 ? Decimal::ledger($decimal) : $decimal;
    }
}
