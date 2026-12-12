<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** @var array<string, string> */
    private const REGIONS = [
        'WORLD' => 'Worldwide', 'US' => 'United States', 'CA' => 'Canada', 'MX' => 'Mexico',
        'LATAM' => 'Latin America', 'BR' => 'Brazil', 'EUROPE' => 'Europe',
        'ANZ' => 'Australia/New Zealand', 'JP' => 'Japan', 'PAN_ASIA' => 'Pan-Asia', 'AFRICA' => 'Africa',
    ];

    /**
     * ONErpm distributes by region. Add the region codes and deactivate (never delete) the
     * country entries so existing drafts and submission snapshots keep resolving their labels.
     */
    public function up(): void
    {
        $order = 0;
        foreach (self::REGIONS as $code => $name) {
            $exists = DB::table('catalog_territories')->where('code', $code)->exists();
            if (! $exists) {
                DB::table('catalog_territories')->insert([
                    'code' => $code, 'name' => $name, 'is_active' => true, 'sort_order' => $order,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            } elseif (DB::table('catalog_territories')->where('code', $code)->value('sort_order') === 100) {
                // Only the untouched seeder default is re-ordered; admin-set ordering is preserved.
                DB::table('catalog_territories')->where('code', $code)->update(['sort_order' => $order]);
            }
            $order++;
        }
        DB::table('catalog_territories')->whereNotIn('code', array_keys(self::REGIONS))->update(['is_active' => false]);
    }

    public function down(): void
    {
        DB::table('catalog_territories')->whereNotIn('code', array_keys(self::REGIONS))->update(['is_active' => true]);
        DB::table('catalog_territories')->whereIn('code', ['LATAM', 'EUROPE', 'ANZ', 'PAN_ASIA', 'AFRICA'])->delete();
    }
};
