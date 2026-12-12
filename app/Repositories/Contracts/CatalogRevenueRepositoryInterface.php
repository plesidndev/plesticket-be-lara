<?php

namespace App\Repositories\Contracts;

use App\Models\CatalogRelease;
use App\Models\CatalogReportImport;
use App\Models\CatalogRevenueLine;
use App\Models\CatalogRevenueShare;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\LazyCollection;

interface CatalogRevenueRepositoryInterface
{
    /** @return Collection<int, CatalogRevenueShare> */
    public function shares(): Collection;

    public function share(string $scope, string $scopeId): ?CatalogRevenueShare;

    public function saveShare(string $scope, string $scopeId, string $sharePct, int $userId): CatalogRevenueShare;

    public function deleteShare(string $scope, string $scopeId): bool;

    /** Releases that can carry revenue: anything with distribution identifiers that is not a draft. */
    public function matchableReleases(): LazyCollection;

    public function release(string $id): ?CatalogRelease;

    /** Hold a lock for one accounted month until the current transaction ends. */
    public function lockAccountedMonth(string $accountedMonth): void;

    public function createImport(array $data): CatalogReportImport;

    public function findImport(string $id, bool $lock = false): ?CatalogReportImport;

    public function updateImport(CatalogReportImport $import, array $data): CatalogReportImport;

    public function importsPaginate(array $filters): LengthAwarePaginator;

    public function postedImportForMonth(string $accountedMonth, string $exceptId): ?CatalogReportImport;

    public function insertLines(array $rows): void;

    public function lines(CatalogReportImport $import, ?string $filter, int $limit): LengthAwarePaginator;

    public function findLine(CatalogReportImport $import, int $lineId): ?CatalogRevenueLine;

    public function updateLine(CatalogRevenueLine $line, array $data): void;

    /** Still-unmatched rows of the import with the same ISRC, UPC and normalized track title as the line. */
    public function similarUnmatched(CatalogReportImport $import, CatalogRevenueLine $line): Collection;

    public function updateLines(Collection $lines, array $data): void;

    /** @return array{matched: int, unmatched: int, ignored: int} */
    public function matchCounts(CatalogReportImport $import): array;

    public function deleteLines(CatalogReportImport $import): void;

    /** Lines to post (matched, not ignored) in id order. */
    public function postableLines(CatalogReportImport $import): LazyCollection;

    /** @param array<int, array{share_pct: string, artist_net: string}> $values keyed by line id */
    public function freezeLineShares(array $values): void;

    /** Revenue entries of an import that no reversal points at yet. */
    public function liveEntries(CatalogReportImport $import): Collection;

    public function insertLedgerEntries(array $rows): void;

    public function countEntries(CatalogReportImport $import): int;
}
