<?php

namespace App\Repositories;

use App\Enums\CatalogStatus;
use App\Models\CatalogAsset;
use App\Models\CatalogRelease;
use App\Models\CatalogSubmission;
use App\Models\User;
use App\Repositories\Contracts\CatalogRepositoryInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\LazyCollection;

class CatalogRepository implements CatalogRepositoryInterface
{
    public function uninspectedAudio(): LazyCollection
    {
        return CatalogAsset::where('kind', 'audio')->where('is_current', true)->whereNull('technical')->lazyById(100);
    }

    public function saveTechnical(CatalogAsset $asset, array $technical): void
    {
        // Do not overwrite another inspection or alter any submission snapshot.
        CatalogAsset::whereKey($asset->id)->whereNull('technical')->update(['technical' => $technical]);
    }

    public function paginate(?int $ownerId, array $filters): LengthAwarePaginator
    {
        return CatalogRelease::query()
            ->when($ownerId !== null, fn ($q) => $q->where('user_id', $ownerId))
            ->when($filters['type'] ?? null, fn ($q, $type) => $q->where('type', $type))
            ->when($filters['status'] ?? null, fn ($q, $status) => $q->whereIn('status', explode(',', $status)))
            ->when($filters['assigned_admin_id'] ?? null, fn ($q, $id) => $q->where('assigned_admin_id', $id))
            ->when(array_key_exists('has_change_request', $filters), fn ($q) => $q->where('has_change_request', $filters['has_change_request']))
            ->when($filters['search'] ?? null, fn ($q, $search) => $q->whereRaw('LOWER(title) LIKE ?', ['%'.mb_strtolower($search).'%']))
            // Customers see their archive only when they ask for it.
            ->when($ownerId !== null && empty($filters['status']), fn ($q) => $q->where('status', '!=', CatalogStatus::Archived))
            ->when($filters['artist'] ?? null, fn ($q, $artist) => $this->whereArtistNamed($q, $artist))
            ->when($ownerId === null && ($filters['sort'] ?? null) === 'release_date', fn ($q) => $this->orderByReleaseDate($q), fn ($q) => $q->latest('updated_at'))
            ->orderBy('id')->paginate($filters['limit'] ?? 20);
    }

    /** Case-insensitive match on metadata.artists[].name on MySQL (production), PostgreSQL and SQLite (tests). */
    private function whereArtistNamed(Builder $query, string $artist): Builder
    {
        $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($artist)).'%';

        return match ($query->getConnection()->getDriverName()) {
            // JSON_SEARCH rather than JSON_TABLE in EXISTS, which MySQL can answer wrongly once the table has been churned.
            'mysql', 'mariadb' => $query->whereRaw("JSON_TYPE(JSON_EXTRACT(metadata, '\$.artists')) = 'ARRAY' AND JSON_SEARCH(CAST(LOWER(CAST(JSON_EXTRACT(metadata, '\$.artists[*].name') AS CHAR)) AS JSON), 'one', ?, '!') IS NOT NULL", [$like]),
            'pgsql' => $query->whereRaw("EXISTS (SELECT 1 FROM jsonb_array_elements(CASE WHEN jsonb_typeof(metadata::jsonb->'artists') = 'array' THEN metadata::jsonb->'artists' ELSE '[]'::jsonb END) AS artist WHERE LOWER(artist->>'name') LIKE ? ESCAPE '!')", [$like]),
            'sqlite' => $query->whereRaw("json_type(metadata, '\$.artists') = 'array' AND EXISTS (SELECT 1 FROM json_each(metadata, '\$.artists') WHERE LOWER(json_extract(metadata, '\$.artists[' || key || '].name')) LIKE ? ESCAPE '!')", [$like]),
            default => throw new \RuntimeException('The artist filter does not support this database.'),
        };
    }

    /** Nearest release date first; releases without a date come last. */
    private function orderByReleaseDate(Builder $query): Builder
    {
        $column = $query->getQuery()->getGrammar()->wrap('metadata->release_date');

        return $query->orderByRaw("NULLIF({$column}, 'null') IS NULL")->orderByRaw("{$column} ASC");
    }

    public function find(string $id, ?int $ownerId, bool $lock = false): CatalogRelease
    {
        $query = CatalogRelease::whereKey($id)->when($ownerId !== null, fn ($q) => $q->where('user_id', $ownerId));
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->firstOrFail();
    }

    public function create(array $data): CatalogRelease
    {
        return CatalogRelease::create($data);
    }

    public function details(CatalogRelease $release): CatalogRelease
    {
        return $release->load([
            'assets' => fn ($q) => $q->where('is_current', true),
            'submissions' => fn ($q) => $q->orderByDesc('version'),
            'activities' => fn ($q) => $q->orderBy('id'),
            'deliveries' => fn ($q) => $q->where('version', $release->version),
        ]);
    }

    public function update(CatalogRelease $release, array $data): CatalogRelease
    {
        $release->update($data);

        return $release;
    }

    public function delete(CatalogRelease $release): void
    {
        $release->delete();
    }

    public function assets(CatalogRelease $release, bool $currentOnly = true): Collection
    {
        return $release->assets()->when($currentOnly, fn ($q) => $q->where('is_current', true))->orderBy('created_at')->get();
    }

    public function asset(CatalogRelease $release, string $id): CatalogAsset
    {
        return $release->assets()->whereKey($id)->firstOrFail();
    }

    public function addAsset(CatalogRelease $release, array $data): CatalogAsset
    {
        $release->assets()->where('kind', $data['kind'])->where('track_id', $data['track_id'])->update(['is_current' => false]);

        return $release->assets()->create($data);
    }

    public function retireAsset(CatalogAsset $asset): void
    {
        $asset->update(['is_current' => false]);
    }

    public function submit(CatalogRelease $release, array $snapshot): CatalogSubmission
    {
        return $release->submissions()->create(['version' => $release->version, 'snapshot' => $snapshot, 'created_at' => now()]);
    }

    public function submission(CatalogRelease $release, int $version): CatalogSubmission
    {
        return $release->submissions()->where('version', $version)->firstOrFail();
    }

    public function activity(CatalogRelease $release, int $actorId, string $action, array $data = []): void
    {
        $release->activities()->create(array_merge($data, [
            'actor_id' => $actorId, 'action' => $action, 'version' => $release->version, 'created_at' => now(),
        ]));
    }

    public function deliveries(CatalogRelease $release): Collection
    {
        return $release->deliveries()->where('version', $release->version)->get();
    }

    public function delivery(CatalogRelease $release, string $store, array $data): void
    {
        $release->deliveries()->updateOrCreate(['version' => $release->version, 'store' => $store], $data);
    }

    public function isActiveAdmin(int $id): bool
    {
        return User::whereKey($id)->whereIn('role', ['SUPER_ADMIN', 'ADMIN'])->where('is_active', true)->exists();
    }

    public function eachMetadata(int $ownerId, callable $each): void
    {
        CatalogRelease::where('user_id', $ownerId)->select(['id', 'metadata'])->orderByDesc('created_at')->limit(200)->cursor()
            ->each(function (CatalogRelease $release) use ($each): void {
                $each($release->metadata ?? []);
            });
    }
}
