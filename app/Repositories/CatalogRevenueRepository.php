<?php

namespace App\Repositories;

use App\Models\CatalogLedgerEntry;
use App\Models\CatalogRelease;
use App\Models\CatalogReportImport;
use App\Models\CatalogRevenueLine;
use App\Models\CatalogRevenueShare;
use App\Repositories\Contracts\CatalogRevenueRepositoryInterface;
use App\Services\Catalog\Revenue\RevenueMatcher;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;

class CatalogRevenueRepository implements CatalogRevenueRepositoryInterface
{
    public function shares(): Collection
    {
        return CatalogRevenueShare::query()->orderBy('scope')->orderBy('scope_id')->get();
    }

    public function share(string $scope, string $scopeId): ?CatalogRevenueShare
    {
        return CatalogRevenueShare::where(['scope' => $scope, 'scope_id' => $scopeId])->first();
    }

    public function saveShare(string $scope, string $scopeId, string $sharePct, int $userId): CatalogRevenueShare
    {
        return CatalogRevenueShare::updateOrCreate(['scope' => $scope, 'scope_id' => $scopeId], ['share_pct' => $sharePct, 'updated_by' => $userId]);
    }

    public function deleteShare(string $scope, string $scopeId): bool
    {
        return CatalogRevenueShare::where(['scope' => $scope, 'scope_id' => $scopeId])->delete() > 0;
    }

    public function matchableReleases(): LazyCollection
    {
        // The matcher keeps only those with a partner reference; status does not matter (archived releases still earn).
        return CatalogRelease::query()->select(['id', 'user_id', 'type', 'metadata', 'distribution'])
            ->whereNotNull('distribution')->cursor();
    }

    public function lockAccountedMonth(string $accountedMonth): void
    {
        // Serializes posting for one month, including the first post when there is no row to lock yet.
        // An upsert takes the row's write lock on every driver, without the upgrade deadlock of insert-ignore then select.
        DB::table('catalog_revenue_locks')->upsert([['key' => $accountedMonth]], ['key'], ['key']);
    }

    public function release(string $id): ?CatalogRelease
    {
        return CatalogRelease::find($id);
    }

    public function createImport(array $data): CatalogReportImport
    {
        // The id is chosen by the caller because it also names the stored file.
        return CatalogReportImport::forceCreate($data);
    }

    public function findImport(string $id, bool $lock = false): ?CatalogReportImport
    {
        return CatalogReportImport::whereKey($id)->when($lock, fn ($query) => $query->lockForUpdate())->first();
    }

    public function updateImport(CatalogReportImport $import, array $data): CatalogReportImport
    {
        $import->update($data);

        return $import;
    }

    public function importsPaginate(array $filters): LengthAwarePaginator
    {
        return CatalogReportImport::query()
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($filters['accounted_month'] ?? null, fn ($query, $month) => $query->where('accounted_month', $month.'-01'))
            ->latest('accounted_month')->latest('created_at')->orderBy('id')->paginate($filters['limit'] ?? 20);
    }

    public function postedImportForMonth(string $accountedMonth, string $exceptId): ?CatalogReportImport
    {
        return CatalogReportImport::where('accounted_month', $accountedMonth)->where('status', 'posted')->where('id', '!=', $exceptId)->first();
    }

    public function insertLines(array $rows): void
    {
        foreach (array_chunk($rows, 200) as $chunk) {
            CatalogRevenueLine::insert($chunk);
        }
    }

    public function lines(CatalogReportImport $import, ?string $filter, int $limit): LengthAwarePaginator
    {
        return CatalogRevenueLine::where('import_id', $import->id)
            ->when($filter === 'unmatched', fn ($query) => $query->whereNull('match_method'))
            ->when($filter === 'matched', fn ($query) => $query->whereIn('match_method', ['isrc', 'upc_title', 'manual']))
            ->when($filter === 'ignored', fn ($query) => $query->where('match_method', 'ignored'))
            ->orderBy('row_number')->paginate($limit);
    }

    public function findLine(CatalogReportImport $import, int $lineId): ?CatalogRevenueLine
    {
        return CatalogRevenueLine::where('import_id', $import->id)->whereKey($lineId)->first();
    }

    public function updateLine(CatalogRevenueLine $line, array $data): void
    {
        $line->update($data);
    }

    public function similarUnmatched(CatalogReportImport $import, CatalogRevenueLine $line): Collection
    {
        // Same ISRC (both blank counts), same UPC, same normalized title. A blank UPC or a title with nothing
        // to compare (blank, or punctuation only) matches nothing.
        $title = RevenueMatcher::title((string) $line->track_title);
        if (blank($line->upc) || $title === '') {
            return collect();
        }

        return CatalogRevenueLine::where('import_id', $import->id)->whereNull('match_method')->whereKeyNot($line->id)
            ->where('upc', $line->upc)
            ->when(filled($line->isrc), fn ($query) => $query->where('isrc', $line->isrc), fn ($query) => $query->whereNull('isrc'))
            ->orderBy('row_number')->get()
            ->filter(fn (CatalogRevenueLine $other) => RevenueMatcher::title((string) $other->track_title) === $title)
            ->values();
    }

    public function updateLines(Collection $lines, array $data): void
    {
        if ($lines->isNotEmpty()) {
            CatalogRevenueLine::whereKey($lines->pluck('id')->all())->whereNull('match_method')->update($data);
        }
    }

    public function matchCounts(CatalogReportImport $import): array
    {
        $counts = CatalogRevenueLine::where('import_id', $import->id)
            ->selectRaw('match_method, COUNT(*) as total')->groupBy('match_method')->pluck('total', 'match_method');

        return [
            'matched' => (int) ($counts['isrc'] ?? 0) + (int) ($counts['upc_title'] ?? 0) + (int) ($counts['manual'] ?? 0),
            'unmatched' => (int) ($counts[''] ?? $counts[null] ?? 0),
            'ignored' => (int) ($counts['ignored'] ?? 0),
        ];
    }

    public function deleteLines(CatalogReportImport $import): void
    {
        CatalogRevenueLine::where('import_id', $import->id)->delete();
    }

    public function postableLines(CatalogReportImport $import): LazyCollection
    {
        return CatalogRevenueLine::where('import_id', $import->id)->whereIn('match_method', ['isrc', 'upc_title', 'manual'])
            ->select(['id', 'owner_id', 'release_id', 'store', 'transaction_month', 'net'])->orderBy('id')->cursor();
    }

    public function freezeLineShares(array $values): void
    {
        if ($values === []) {
            return;
        }
        // One statement per chunk; the amounts are computed in PHP and only stored here.
        $shareCases = $netCases = '';
        $bindings = $netBindings = [];
        foreach ($values as $id => $value) {
            $shareCases .= ' WHEN ? THEN CAST(? AS DECIMAL(20,10))';
            $netCases .= ' WHEN ? THEN CAST(? AS DECIMAL(20,10))';
            array_push($bindings, $id, $value['share_pct']);
            array_push($netBindings, $id, $value['artist_net']);
        }
        $ids = array_keys($values);
        DB::update(
            "UPDATE catalog_revenue_lines SET share_pct = CASE id{$shareCases} END, artist_net = CASE id{$netCases} END WHERE id IN (".implode(',', array_fill(0, count($ids), '?')).')',
            [...$bindings, ...$netBindings, ...$ids],
        );
    }

    public function liveEntries(CatalogReportImport $import): Collection
    {
        return CatalogLedgerEntry::where('import_id', $import->id)->where('type', 'revenue')
            ->whereNotIn('id', CatalogLedgerEntry::whereNotNull('reverses_id')->select('reverses_id'))->orderBy('id')->get();
    }

    public function affectedOwners(CatalogReportImport $import, ?CatalogReportImport $previous): array
    {
        $owners = CatalogRevenueLine::where('import_id', $import->id)->whereIn('match_method', ['isrc', 'upc_title', 'manual'])->distinct()->pluck('owner_id');
        if ($previous) {
            $owners = $owners->merge(CatalogLedgerEntry::where('import_id', $previous->id)->distinct()->pluck('owner_id'));
        }

        return $owners->map(fn ($owner) => (int) $owner)->unique()->sort()->values()->all();
    }

    public function insertLedgerEntries(array $rows): void
    {
        foreach (array_chunk($rows, 200) as $chunk) {
            CatalogLedgerEntry::insert($chunk);
        }
    }

    public function countEntries(CatalogReportImport $import): int
    {
        return CatalogLedgerEntry::where('import_id', $import->id)->count();
    }

    public function inSnapshot(callable $read): mixed
    {
        // The isolation can only be chosen before the first query of the outermost transaction.
        $outermost = DB::transactionLevel() === 0;

        return DB::transaction(function () use ($read, $outermost) {
            if ($outermost && DB::connection()->getDriverName() === 'pgsql') {
                // This transaction only; the connection's default isolation is not changed.
                DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            }

            return $read();
        });
    }

    public function ledgerPage(int $ownerId, int $limit): LengthAwarePaginator
    {
        return CatalogLedgerEntry::where('owner_id', $ownerId)->orderByDesc('id')->paginate($limit);
    }

    public function eachLedgerAmount(int $ownerId, ?int $afterId, callable $each): void
    {
        CatalogLedgerEntry::where('owner_id', $ownerId)->when($afterId !== null, fn ($query) => $query->where('id', '>', $afterId))
            // One statement, so a post committing while the sum is being read cannot be half counted.
            ->select(['id', 'amount'])->orderBy('id')->cursor()->each(function ($entry) use ($each): void {
                $each($entry);
            });
    }

    public function eachPostedLine(int $ownerId, array $filters, callable $each): void
    {
        CatalogRevenueLine::query()
            ->join('catalog_report_imports', 'catalog_report_imports.id', '=', 'catalog_revenue_lines.import_id')
            ->where('catalog_report_imports.status', 'posted')
            ->where('catalog_revenue_lines.owner_id', $ownerId)
            ->whereIn('catalog_revenue_lines.match_method', ['isrc', 'upc_title', 'manual'])
            ->whereNotNull('catalog_revenue_lines.artist_net')
            ->when($filters['from'] ?? null, fn ($query, $from) => $query->where('transaction_month', '>=', $from))
            ->when($filters['to'] ?? null, fn ($query, $to) => $query->where('transaction_month', '<=', $to))
            ->when($filters['release_id'] ?? null, fn ($query, $release) => $query->where('release_id', $release))
            // Nothing a creator must not see is even loaded.
            ->select(['catalog_revenue_lines.id', 'release_id', 'track_id', 'track_title', 'store', 'territory', 'transaction_month', 'artist_net', 'quantity', 'catalog_report_imports.accounted_month'])
            ->chunkById(1000, fn ($lines) => $lines->each($each), 'catalog_revenue_lines.id', 'id');
    }

    public function releasesByIds(int $ownerId, array $ids): Collection
    {
        return CatalogRelease::where('user_id', $ownerId)->whereKey($ids)->select(['id', 'title', 'metadata'])->get()->keyBy('id');
    }
}
