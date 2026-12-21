<?php

namespace App\Services\Catalog\Revenue;

use App\Models\CatalogReportImport;
use App\Models\CatalogRevenueLine;
use App\Repositories\Contracts\CatalogRevenueRepositoryInterface;
use App\Repositories\Contracts\CatalogWithdrawalRepositoryInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

class RevenueImportService
{
    private const CHUNK = 500;

    public function __construct(
        private readonly CatalogRevenueRepositoryInterface $revenue,
        private readonly DetailsReportParser $parser,
        private readonly RevenueShareService $shares,
        private readonly CatalogWithdrawalRepositoryInterface $withdrawals,
    ) {}

    /** Parse, match and keep the report as a preview. Nothing reaches the ledger until it is posted. */
    public function upload(int $adminId, UploadedFile $file, string $accountedMonth): CatalogReportImport
    {
        $disk = (string) config('catalog.disk');
        $id = (string) Str::uuid7();
        $path = 'revenue-imports/'.$id.'.xlsx';
        try {
            return DB::transaction(function () use ($adminId, $file, $accountedMonth, $disk, $id, $path) {
                $import = $this->revenue->createImport([
                    'id' => $id, 'accounted_month' => $accountedMonth.'-01', 'uploaded_by' => $adminId, 'path' => $path,
                    'original_name' => mb_substr(preg_replace('/[\x00-\x1F\x7F]/', '', basename(str_replace('\\', '/', $file->getClientOriginalName()))) ?? 'report.xlsx', 0, 255),
                    'sha256' => hash_file('sha256', $file->getRealPath()),
                ]);
                $matcher = new RevenueMatcher($this->revenue->matchableReleases());
                $buffer = [];
                $totals = ['gross' => '0.0000000000', 'net' => '0.0000000000'];
                $stores = [];
                $counts = ['matched' => 0, 'unmatched' => 0];
                $result = $this->parser->parse($file->getRealPath(), (int) config('catalog.revenue.max_rows'), function (array $line) use (&$buffer, &$totals, &$stores, &$counts, $matcher, $id) {
                    $match = $matcher->match($line['isrc'], $line['upc'], $line['track_title']);
                    $counts[$match ? 'matched' : 'unmatched']++;
                    $totals['gross'] = Decimal::add($totals['gross'], $line['gross']);
                    $totals['net'] = Decimal::add($totals['net'], $line['net']);
                    $store = $stores[$line['store']] ?? ['store' => $line['store'], 'rows' => 0, 'gross' => '0.0000000000', 'net' => '0.0000000000'];
                    $stores[$line['store']] = ['store' => $line['store'], 'rows' => $store['rows'] + 1, 'gross' => Decimal::add($store['gross'], $line['gross']), 'net' => Decimal::add($store['net'], $line['net'])];
                    $buffer[] = ['import_id' => $id, ...$line, 'release_id' => $match['release_id'] ?? null, 'track_id' => $match['track_id'] ?? null, 'owner_id' => $match['owner_id'] ?? null, 'match_method' => $match['match_method'] ?? null];
                    if (count($buffer) === self::CHUNK) {
                        $this->revenue->insertLines($buffer);
                        $buffer = [];
                    }
                });
                if ($buffer) {
                    $this->revenue->insertLines($buffer);
                }
                // Only the finished totals must fit their column; the order of positive and negative rows is irrelevant.
                foreach (['Gross' => $totals['gross'], 'Net' => $totals['net']] as $column => $total) {
                    if (! Decimal::fits($total, 10)) {
                        throw ValidationException::withMessages(['file' => "The {$column} total is out of range."]);
                    }
                }
                ksort($stores);
                $this->revenue->updateImport($import, [
                    'row_count' => $result['rows'], 'total_gross' => $totals['gross'], 'total_net' => $totals['net'],
                    'summary_net' => $result['summary_net'], 'summary_net_source' => $result['summary_net'] === null ? null : 'sheet',
                    'store_totals' => array_values($stores), 'matched_count' => $counts['matched'], 'unmatched_count' => $counts['unmatched'],
                ]);
                if (! Storage::disk($disk)->putFileAs('revenue-imports', $file, $id.'.xlsx', ['visibility' => 'private'])) {
                    throw new \RuntimeException('The report file could not be stored.');
                }

                return $import->refresh();
            });
        } catch (\Throwable $e) {
            Storage::disk($disk)->delete($path);
            throw $e;
        }
    }

    public function list(array $filters): LengthAwarePaginator
    {
        return $this->revenue->importsPaginate($filters);
    }

    public function find(string $id): CatalogReportImport
    {
        return $this->revenue->findImport($id) ?? throw new ModelNotFoundException('Import not found.');
    }

    public function lines(string $id, ?string $filter, int $limit): LengthAwarePaginator
    {
        return $this->revenue->lines($this->find($id), $filter, $limit);
    }

    /** An amount without the padding zeros, keeping at least two decimals. */
    private function readable(mixed $amount): string
    {
        return preg_replace('/(\.\d{2}\d*?)0+$/', '$1', Decimal::parse($amount));
    }

    /** Why this import cannot be posted yet, keyed like a validation error; empty when it can. */
    public function blockers(CatalogReportImport $import): array
    {
        $blockers = [];
        if ($import->unmatched_count > 0) {
            $blockers['lines'] = "{$import->unmatched_count} rows are not matched to a track yet. Map or ignore them.";
        }
        if ($import->summary_net === null) {
            $blockers['summary_net'] = 'The Summary Net total is unknown. Enter the figure shown by ONErpm before posting.';
        } elseif (! Decimal::equalsWithin(Decimal::parse($import->total_net), Decimal::parse($import->summary_net), config('catalog.revenue.tolerance'))) {
            $blockers['summary_net'] = 'The rows add up to '.$this->readable($import->total_net).' but the Summary shows '.$this->readable($import->summary_net).'.';
        }
        if (! $this->shares->hasDefault()) {
            $blockers['share'] = 'Set the default artist share before posting.';
        }

        return $blockers;
    }

    public function setSummaryNet(string $id, string $summaryNet): CatalogReportImport
    {
        return DB::transaction(function () use ($id, $summaryNet) {
            $import = $this->previewed($id);

            return $this->revenue->updateImport($import, ['summary_net' => Decimal::parse($summaryNet), 'summary_net_source' => 'admin']);
        });
    }

    /**
     * Map a row to a track, or ignore it. With `$similar`, the same choice also applies to the other unmatched
     * rows of this import with the same ISRC, UPC and title, and they are listed in the result.
     */
    public function mapLine(string $id, int $lineId, ?string $releaseId, ?string $trackId, bool $ignore, bool $similar): array
    {
        return DB::transaction(function () use ($id, $lineId, $releaseId, $trackId, $ignore, $similar) {
            $import = $this->previewed($id);
            $line = $this->revenue->findLine($import, $lineId) ?? throw new ModelNotFoundException('Line not found.');
            $data = $ignore
                ? ['release_id' => null, 'track_id' => null, 'owner_id' => null, 'match_method' => 'ignored']
                : $this->mapping($releaseId, $trackId);
            $others = $similar ? $this->revenue->similarUnmatched($import, $line) : collect();
            $this->revenue->updateLines($others, $data);
            $this->revenue->updateLine($line, $data);
            $counts = $this->revenue->matchCounts($import);
            $this->revenue->updateImport($import, ['matched_count' => $counts['matched'], 'unmatched_count' => $counts['unmatched'], 'ignored_count' => $counts['ignored']]);

            return ['line' => $this->revenue->findLine($import, $lineId), 'also_updated' => $others->map(fn (CatalogRevenueLine $other) => $other->only(['id', 'row_number', 'upc', 'isrc', 'track_title', 'store']))->all()];
        });
    }

    public function discard(string $id): void
    {
        DB::transaction(function () use ($id) {
            $import = $this->previewed($id);
            // The file goes first: if it cannot be removed the import stays a preview and discarding can be retried.
            $disk = Storage::disk((string) config('catalog.disk'));
            try {
                // Some disks report a failure by returning false, others (throw => true) by throwing.
                $deleted = $disk->delete($import->path) || ! $disk->exists($import->path);
            } catch (\Throwable $e) {
                report($e);
                $deleted = false;
            }
            if (! $deleted) {
                throw new ServiceUnavailableHttpException(null, 'The report file could not be deleted. Try again.');
            }
            $this->revenue->deleteLines($import);
            $this->revenue->updateImport($import, ['status' => 'discarded']);
        });
    }

    /**
     * Put a previewed import on the ledger, in one transaction: reverse the posted import it replaces (same
     * accounted month), freeze each row's share and artist Net, then add one entry per owner, store and
     * transaction month. Entries that round to 0.00 are skipped, so the ledger differs from the sum of the
     * rows by at most 0.005 per owner x store x month group, counting skipped groups too.
     */
    public function post(string $id, int $adminId): CatalogReportImport
    {
        try {
            return $this->postInTransaction($id, $adminId);
        } catch (UniqueConstraintViolationException) {
            // Another post won the race for this month (or these entries); this one was rolled back entirely.
            throw new ConflictHttpException('Another import was posted for this month at the same time. Refresh and try again.');
        }
    }

    private function postInTransaction(string $id, int $adminId): CatalogReportImport
    {
        // The month never changes, so it is read first and everything else only after the month is locked.
        $month = ($this->revenue->findImport($id) ?? throw new ModelNotFoundException('Import not found.'))->accounted_month->format('Y-m-d');

        return DB::transaction(function () use ($id, $adminId, $month) {
            $this->revenue->lockAccountedMonth($month);
            $import = $this->previewed($id, 'This import has already been posted or discarded.');
            if ($blockers = $this->blockers($import)) {
                throw ValidationException::withMessages($blockers);
            }
            $previous = $this->revenue->postedImportForMonth($month, $import->id);
            // The same lock a withdrawal takes, so none is accepted against a balance this post is about to change.
            // Ascending order keeps two posts from deadlocking each other.
            foreach ($this->revenue->affectedOwners($import, $previous) as $owner) {
                $this->withdrawals->lockAccount($owner);
            }
            if ($previous) {
                $this->reverse($previous, $adminId, $month);
                $this->revenue->updateImport($previous, ['status' => 'superseded']);
            }
            $share = $this->shares->resolver();
            $groups = [];
            $values = [];
            foreach ($this->revenue->postableLines($import) as $line) {
                $percent = $share($line->release_id, (int) $line->owner_id);
                $artist = Decimal::percentOf(Decimal::parse($line->net), Decimal::parse($percent));
                $values[$line->id] = ['share_pct' => $percent, 'artist_net' => $artist];
                $key = implode('|', [$line->owner_id, $line->transaction_month->format('Y-m-d'), $line->store]);
                $groups[$key] ??= ['owner_id' => (int) $line->owner_id, 'reference_month' => $line->transaction_month->format('Y-m-d'), 'store' => $line->store, 'total' => '0.0000000000'];
                $groups[$key]['total'] = Decimal::add($groups[$key]['total'], $artist);
                if (count($values) === self::CHUNK) {
                    $this->revenue->freezeLineShares($values);
                    $values = [];
                }
            }
            $this->revenue->freezeLineShares($values);
            ksort($groups);
            $entries = [];
            foreach ($groups as $group) {
                $amount = Decimal::ledger($group['total']);
                if (! Decimal::fits($amount, 12)) {
                    throw ValidationException::withMessages(['lines' => "The total for {$group['store']} in {$group['reference_month']} is too large for the ledger."]);
                }
                if (! Decimal::isZero($amount)) {
                    $entries[] = [
                        'owner_id' => $group['owner_id'], 'type' => 'revenue', 'amount' => $amount, 'currency' => 'USD',
                        'reference_month' => $group['reference_month'], 'store' => $group['store'], 'import_id' => $import->id, 'reverses_id' => null,
                        'description' => 'ONErpm report '.substr($month, 0, 7), 'created_by' => $adminId, 'created_at' => now(),
                    ];
                }
            }
            $this->revenue->insertLedgerEntries($entries);

            return $this->revenue->updateImport($import, ['status' => 'posted', 'posted_by' => $adminId, 'posted_at' => now()]);
        }, 3);
    }

    private function reverse(CatalogReportImport $previous, int $adminId, string $month): void
    {
        $rows = $this->revenue->liveEntries($previous)->map(fn ($entry) => [
            'owner_id' => $entry->owner_id, 'type' => 'reversal', 'amount' => Decimal::ledger(Decimal::negate(Decimal::parse($entry->amount))), 'currency' => $entry->currency,
            'reference_month' => $entry->reference_month->format('Y-m-d'), 'store' => $entry->store, 'import_id' => $previous->id, 'reverses_id' => $entry->id,
            'description' => 'Reversal: ONErpm report '.substr($month, 0, 7).' was imported again', 'created_by' => $adminId, 'created_at' => now(),
        ])->all();
        $this->revenue->insertLedgerEntries($rows);
    }

    private function mapping(?string $releaseId, ?string $trackId): array
    {
        $release = $releaseId === null ? null : $this->revenue->release($releaseId);
        if (! $release || $release->status->value === 'draft') {
            throw ValidationException::withMessages(['release_id' => 'Choose a release that has been submitted.']);
        }
        $tracks = array_column($release->metadata['tracks'] ?? [], 'id');
        if ($trackId === null && $release->type === 'music') {
            throw ValidationException::withMessages(['track_id' => 'Choose the track this row belongs to.']);
        }
        if ($trackId !== null && ! in_array($trackId, $tracks, true)) {
            throw ValidationException::withMessages(['track_id' => 'This track does not belong to the chosen release.']);
        }

        return ['release_id' => $release->id, 'track_id' => $trackId, 'owner_id' => $release->user_id, 'match_method' => 'manual'];
    }

    private function previewed(string $id, string $message = 'Only a previewed import can be changed.'): CatalogReportImport
    {
        $import = $this->revenue->findImport($id, true) ?? throw new ModelNotFoundException('Import not found.');
        if ($import->status !== 'previewed') {
            throw new ConflictHttpException($message);
        }

        return $import;
    }
}
