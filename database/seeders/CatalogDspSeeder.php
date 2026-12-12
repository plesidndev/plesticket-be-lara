<?php

namespace Database\Seeders;

use App\Models\CatalogDsp;
use Database\Seeders\Concerns\SeedsMasterEntries;
use Illuminate\Database\Seeder;

class CatalogDspSeeder extends Seeder
{
    use SeedsMasterEntries;

    /** ONErpm stores that are already served by an existing destination under another name. */
    private const ALIASES = ['iTunes' => 'apple_music', 'Bytedance TikTok' => 'tiktok'];

    public function run(): void
    {
        // Preserve the existing destinations and admin customizations on reseed.
        $groups = [
            'music' => ['spotify' => 'Spotify', 'apple_music' => 'Apple Music', 'youtube_music' => 'YouTube Music', 'amazon_music' => 'Amazon Music', 'deezer' => 'Deezer', 'tidal' => 'Tidal', 'tiktok' => 'TikTok'],
            'music_video' => ['apple_music_video' => 'Apple Music Video', 'tidal_video' => 'Tidal Video', 'boomplay_video' => 'Boomplay Video'],
        ];
        foreach ($groups as $type => $entries) {
            $order = 0;
            foreach ($entries as $code => $name) {
                CatalogDsp::firstOrCreate(['code' => $code], ['name' => $name, 'supported_types' => [$type], 'sort_order' => $order++]);
            }
        }
        // ONErpm's stores are music-only. Lissen only appears in ONErpm's status table, so it has no group.
        $groups = ['Essentials' => 'essentials', 'Neighbouring Rights' => 'neighbouring_rights', 'Ringtone Stores' => 'ringtone'];
        $stores = [];
        foreach ($this->onerpmOptions()['distribution']['store_groups'] ?? [] as $label => $names) {
            foreach ($names as $name) {
                $stores[$name] = $groups[$label] ?? null;
            }
        }
        foreach ($this->onerpmList('distribution.stores_only_in_status_table') as $name) {
            $stores[$name] ??= null;
        }
        $this->seedMasterEntries(CatalogDsp::class, array_values(array_diff(array_keys($stores), array_keys(self::ALIASES))), 100, fn (string $name): array => ['supported_types' => ['music'], 'group' => $stores[$name] ?? null]);
        // Existing destinations only gain a missing group; an assigned group is never replaced.
        foreach ($stores as $name => $group) {
            $entry = CatalogDsp::find(self::ALIASES[$name] ?? null) ?? CatalogDsp::all()->first(fn (CatalogDsp $dsp) => $this->nameKey($dsp->name) === $this->nameKey($name));
            if ($entry && $group !== null && $entry->group === null) {
                $entry->update(['group' => $group]);
            }
        }
    }
}
