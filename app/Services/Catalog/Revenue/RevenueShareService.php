<?php

namespace App\Services\Catalog\Revenue;

use App\Models\CatalogRevenueShare;
use App\Repositories\Contracts\CatalogRevenueRepositoryInterface;
use Closure;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * Artist share of the ONErpm Net: a release override beats an account override, which beats the default.
 * There is no built-in percentage; an admin sets the default before anything can be posted.
 */
class RevenueShareService
{
    public function __construct(private readonly CatalogRevenueRepositoryInterface $revenue) {}

    /** @return array{default: ?CatalogRevenueShare, accounts: array<int, CatalogRevenueShare>, releases: array<int, CatalogRevenueShare>} */
    public function overview(): array
    {
        $shares = $this->revenue->shares()->groupBy('scope');

        return [
            'default' => $shares->get('default')?->first(),
            'accounts' => $shares->get('account')?->values()->all() ?? [],
            'releases' => $shares->get('release')?->values()->all() ?? [],
        ];
    }

    public function hasDefault(): bool
    {
        return $this->revenue->share('default', CatalogRevenueShare::DEFAULT_SCOPE_ID) !== null;
    }

    public function set(string $scope, string $scopeId, string $sharePct, int $adminId): CatalogRevenueShare
    {
        return DB::transaction(fn () => $this->revenue->saveShare($scope, $scopeId, Decimal::ledger($sharePct), $adminId));
    }

    public function clear(string $scope, string $scopeId): void
    {
        if (! $this->revenue->deleteShare($scope, $scopeId)) {
            throw new ModelNotFoundException('There is no override to remove.');
        }
    }

    /** A lookup over the settings as they are now: release, then account, then default. */
    public function resolver(): Closure
    {
        $shares = $this->revenue->shares()->keyBy(fn (CatalogRevenueShare $share) => $share->scope.':'.$share->scope_id);

        return fn (string $releaseId, int $ownerId): string => ($shares->get('release:'.$releaseId) ?? $shares->get('account:'.$ownerId) ?? $shares->get('default:'.CatalogRevenueShare::DEFAULT_SCOPE_ID))->share_pct;
    }
}
