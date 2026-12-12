<?php

namespace App\Services\Catalog;

/** The ONErpm distribution regions; releases pick exactly one. */
class CatalogTerritoryCodes
{
    public const REGIONS = [
        'WORLD' => 'Worldwide', 'US' => 'United States', 'CA' => 'Canada', 'MX' => 'Mexico',
        'LATAM' => 'Latin America', 'BR' => 'Brazil', 'EUROPE' => 'Europe',
        'ANZ' => 'Australia/New Zealand', 'JP' => 'Japan', 'PAN_ASIA' => 'Pan-Asia', 'AFRICA' => 'Africa',
    ];

    public static function entries(): array
    {
        return self::REGIONS;
    }
}
