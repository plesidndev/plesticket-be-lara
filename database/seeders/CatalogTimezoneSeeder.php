<?php

namespace Database\Seeders;

use App\Models\CatalogTimezone;
use App\Services\Catalog\CatalogTimezoneChoices;
use Illuminate\Database\Seeder;

class CatalogTimezoneSeeder extends Seeder
{
    public function run(): void
    {
        $rows = [];
        $order = 0;
        foreach (CatalogTimezoneChoices::MAP as $label => $code) {
            $rows[] = [
                'code' => $code, 'name' => $label, 'is_active' => true, 'sort_order' => $order++,
                'created_at' => now(), 'updated_at' => now(),
            ];
        }
        // Add missing entries only; admin names, ordering and activation are preserved.
        CatalogTimezone::insertOrIgnore($rows);
    }
}
