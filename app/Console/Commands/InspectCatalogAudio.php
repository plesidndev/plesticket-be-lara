<?php

namespace App\Console\Commands;

use App\Repositories\Contracts\CatalogRepositoryInterface;
use App\Services\Catalog\AudioInspector;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class InspectCatalogAudio extends Command
{
    protected $signature = 'catalog:inspect-audio';

    protected $description = 'Backfill technical headers for current catalog audio without deleting or rejecting existing files';

    public function handle(CatalogRepositoryInterface $catalog, AudioInspector $inspector): int
    {
        foreach ($catalog->uninspectedAudio() as $asset) {
            $temporary = tempnam(sys_get_temp_dir(), 'catalog-inspect-');
            try {
                if ($temporary === false) {
                    throw new \RuntimeException('Unable to stage audio.');
                }
                $input = Storage::disk($asset->disk)->readStream($asset->path);
                if (! is_resource($input)) {
                    throw new \RuntimeException('Audio file is unavailable.');
                }
                $output = fopen($temporary, 'wb');
                try {
                    if (stream_copy_to_stream($input, $output) === false) {
                        throw new \RuntimeException('Unable to copy audio.');
                    }
                } finally {
                    fclose($input);
                    fclose($output);
                }
                $technical = $inspector->inspect($temporary);
                $catalog->saveTechnical($asset, $technical->toArray());
                $violations = $technical->violations(config('catalog.audio'));
                if ($violations) {
                    $message = implode(' ', $violations);
                    Log::warning('Catalog audio below thresholds', ['asset_id' => $asset->id, 'violations' => $violations]);
                    $this->warn($asset->id.': '.$message);
                } else {
                    $this->info($asset->id.': inspected');
                }
            } catch (\Throwable $e) {
                Log::warning('Catalog audio inspection failed', ['asset_id' => $asset->id, 'error' => $e->getMessage()]);
                $this->warn($asset->id.': '.$e->getMessage());
            } finally {
                if ($temporary !== false) {
                    @unlink($temporary);
                }
            }
        }

        return self::SUCCESS;
    }
}
