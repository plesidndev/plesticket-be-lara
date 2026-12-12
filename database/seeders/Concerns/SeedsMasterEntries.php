<?php

namespace Database\Seeders\Concerns;

use App\Models\CatalogMasterEntry;
use App\Services\MasterDataCode;
use Illuminate\Support\Arr;

trait SeedsMasterEntries
{
    /**
     * Add missing entries only. An entry whose code, or whose name (ignoring case and punctuation),
     * already exists is left untouched, so admin edits to names, activation and ordering survive a reseed.
     *
     * @param  class-string<CatalogMasterEntry>  $model
     * @param  array<int|string, string>  $entries  names, or code => name
     * @param  array<string, mixed>|callable(string): array<string, mixed>  $attributes  extra columns for entries that get created
     */
    protected function seedMasterEntries(string $model, array $entries, int $firstOrder = 0, array|callable $attributes = []): void
    {
        $codes = $model::query()->pluck('code')->all();
        $names = $model::query()->pluck('name')->map(fn (string $name) => $this->nameKey($name))->all();
        $created = [];
        $order = $firstOrder;
        foreach ($entries as $key => $name) {
            $code = is_string($key) ? $key : MasterDataCode::generate($name, []);
            if (in_array($code, $codes, true) && ! in_array($code, $created, true)) {
                $order++;

                continue;
            }
            if (in_array($this->nameKey($name), $names, true)) {
                $order++;

                continue;
            }
            // Two entries of one list can share a slug; only those get a numeric suffix.
            $code = in_array($code, $created, true) ? MasterDataCode::generate($name, $codes) : $code;
            $model::create(['code' => $code, 'name' => $name, 'sort_order' => $order++, ...(is_callable($attributes) ? $attributes($name) : $attributes)]);
            $codes[] = $created[] = $code;
            $names[] = $this->nameKey($name);
        }
    }

    /** The ONErpm form options. Replacing database/data/onerpm-options.json re-seeds from a newer read. */
    protected function onerpmOptions(): array
    {
        return json_decode(file_get_contents(database_path('data/onerpm-options.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array<int, string> */
    protected function onerpmList(string $path): array
    {
        return array_values(array_unique(Arr::get($this->onerpmOptions(), $path, [])));
    }

    protected function nameKey(string $name): string
    {
        return preg_replace('/[^a-z0-9]/', '', mb_strtolower($name));
    }
}
