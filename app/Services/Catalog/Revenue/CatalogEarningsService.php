<?php

namespace App\Services\Catalog\Revenue;

use App\Repositories\Contracts\CatalogRevenueRepositoryInterface;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * What a creator may see of their revenue: their own artist Net, streams and dates. Gross, fees, ONErpm
 * and Ples+ shares and partner data are never read here, let alone returned.
 *
 * Balance and ledger come from ledger entries (rounded to cents); statistics come from the rows of posted
 * imports (ten decimals), so the two can differ by rounding. Each answer is read from one snapshot.
 */
class CatalogEarningsService
{
    private const ZERO = '0.0000000000';

    public function __construct(private readonly CatalogRevenueRepositoryInterface $revenue) {}

    /** Statistics list at most this many tracks, artists and countries; the rest is summed into `others`. */
    public const DEFAULT_LIMIT = 100;

    public const MAX_LIMIT = 500;

    public function balance(int $ownerId): string
    {
        return $this->revenue->inSnapshot(fn () => Decimal::ledger($this->sum($ownerId, null)));
    }

    /** @return array{0: LengthAwarePaginator, 1: array<int, array<string, mixed>>} newest first, with the running balance */
    public function ledger(int $ownerId, int $limit): array
    {
        return $this->revenue->inSnapshot(fn () => $this->ledgerRows($ownerId, $limit));
    }

    private function ledgerRows(int $ownerId, int $limit): array
    {
        $page = $this->revenue->ledgerPage($ownerId, $limit);
        $items = $page->items();
        $rows = [];
        if ($items !== []) {
            // The balance after the newest entry on this page is everything minus what came after it.
            $running = Decimal::sub($this->sum($ownerId, null), $this->sum($ownerId, $items[0]->id));
            foreach ($items as $entry) {
                $rows[] = [
                    'id' => $entry->id,
                    'type' => $entry->type,
                    'amount' => $entry->amount,
                    'currency' => $entry->currency,
                    'reference_month' => $entry->reference_month->format('Y-m'),
                    'store' => $entry->store,
                    'created_at' => $entry->created_at->toIso8601String(),
                    'running_balance' => Decimal::ledger($running),
                ];
                $running = Decimal::sub($running, $entry->amount);
            }
        }

        return [$page, $rows];
    }

    /** @return array<int, array{accounted_month: string, artist_net: string}> newest month first */
    public function monthly(int $ownerId): array
    {
        return $this->revenue->inSnapshot(fn () => $this->monthlyRows($ownerId));
    }

    private function monthlyRows(int $ownerId): array
    {
        $months = [];
        $this->revenue->eachPostedLine($ownerId, [], function ($line) use (&$months) {
            $month = substr((string) $line->accounted_month, 0, 7);
            $months[$month] = Decimal::add($months[$month] ?? self::ZERO, $line->artist_net);
        });
        krsort($months);

        return array_map(fn (string $month, string $net) => ['accounted_month' => $month, 'artist_net' => $net], array_keys($months), $months);
    }

    /** @param array{from?: ?string, to?: ?string, release_id?: ?string} $filters months as Y-m-01 */
    public function stats(int $ownerId, array $filters, int $limit = self::DEFAULT_LIMIT): array
    {
        return $this->revenue->inSnapshot(fn () => $this->statsRows($ownerId, $filters, min(self::MAX_LIMIT, max(1, $limit))));
    }

    private function statsRows(int $ownerId, array $filters, int $limit): array
    {
        $total = [self::ZERO, 0];
        $groups = ['month' => [], 'track' => [], 'store' => [], 'country' => []];
        $this->revenue->eachPostedLine($ownerId, $filters, function ($line) use (&$total, &$groups) {
            $keys = [
                'month' => $line->transaction_month->format('Y-m'),
                'track' => $line->release_id.'|'.$line->track_id,
                'store' => $line->store,
                'country' => (string) $line->territory,
            ];
            $total = [Decimal::add($total[0], $line->artist_net), $total[1] + $line->quantity];
            foreach ($keys as $group => $key) {
                $current = $groups[$group][$key] ?? [self::ZERO, 0, $line->track_title];
                $groups[$group][$key] = [Decimal::add($current[0], $line->artist_net), $current[1] + $line->quantity, $current[2]];
            }
        });
        ksort($groups['month']);
        $ranked = function (array $group): array {
            uksort($group, function (string $a, string $b) use ($group) {
                return Decimal::compare($group[$b][0], $group[$a][0]) ?: $group[$b][1] <=> $group[$a][1] ?: strcmp($a, $b);
            });

            return $group;
        };
        // Only the largest tracks and countries are listed; everything else is one `others` figure.
        $top = function (array $group) use ($ranked, $limit): array {
            $sorted = $ranked($group);
            $rest = array_slice($sorted, $limit, null, true);
            $others = [self::ZERO, 0];
            foreach ($rest as $value) {
                $others = [Decimal::add($others[0], $value[0]), $others[1] + $value[1]];
            }

            return [array_slice($sorted, 0, $limit, true), ['artist_net' => $others[0], 'quantity' => $others[1], 'count' => count($rest)]];
        };
        [$tracks, $otherTracks] = $top($groups['track']);
        [$countries, $otherCountries] = $top($groups['country']);
        [$artists, $otherArtists] = $top($this->byArtist($ownerId, $groups['track']));
        $releases = $this->revenue->releasesByIds($ownerId, array_values(array_unique(array_map(fn (string $key) => explode('|', $key)[0], array_keys($tracks)))));
        $figures = fn (array $value) => ['artist_net' => $value[0], 'quantity' => $value[1]];

        return [
            'totals' => ['artist_net' => $total[0], 'quantity' => $total[1]],
            'by_month' => array_map(fn (string $key, array $value) => ['month' => $key, ...$figures($value)], array_keys($groups['month']), $groups['month']),
            'by_track' => array_map(function (string $key, array $value) use ($releases, $figures) {
                [$releaseId, $trackId] = explode('|', $key);
                $release = $releases->get($releaseId);
                $track = collect($release?->metadata['tracks'] ?? [])->firstWhere('id', $trackId);

                return [
                    'release_id' => $releaseId, 'track_id' => $trackId === '' ? null : $trackId,
                    'release_title' => $release?->title, 'track_title' => $track['title'] ?? $value[2],
                    ...$figures($value),
                ];
            }, array_keys($tracks), $tracks),
            'by_artist' => array_map(fn (string $key, array $value) => ['artist' => $key === '' ? null : $key, ...$figures($value)], array_map(strval(...), array_keys($artists)), $artists),
            'by_store' => array_map(fn (string $key, array $value) => ['store' => $key, ...$figures($value)], array_keys($ranked($groups['store'])), $ranked($groups['store'])),
            'by_country' => array_map(fn (string $key, array $value) => ['country' => $key === '' ? null : $key, ...$figures($value)], array_keys($countries), $countries),
            'others' => ['by_track' => $otherTracks, 'by_artist' => $otherArtists, 'by_country' => $otherCountries],
        ];
    }

    /**
     * Track figures added up by the release's first primary artist.
     *
     * @param  array<string, array{0: string, 1: int, 2: ?string}>  $tracks  keyed "release|track"
     * @return array<string, array{0: string, 1: int}>
     */
    private function byArtist(int $ownerId, array $tracks): array
    {
        $ids = array_values(array_unique(array_map(fn (string $key) => explode('|', $key)[0], array_keys($tracks))));
        $names = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach ($this->revenue->releasesByIds($ownerId, $chunk) as $release) {
                $primary = collect($release->metadata['artists'] ?? [])->firstWhere('role', 'primary');
                $names[$release->id] = trim((string) ($primary['name'] ?? ''));
            }
        }
        $artists = [];
        foreach ($tracks as $key => $value) {
            $name = $names[explode('|', $key)[0]] ?? '';
            $current = $artists[$name] ?? [self::ZERO, 0];
            $artists[$name] = [Decimal::add($current[0], $value[0]), $current[1] + $value[1]];
        }

        return $artists;
    }

    /** Totals for one of the owner's releases, with streams and artist Net per track. */
    public function release(int $ownerId, string $releaseId): array
    {
        // A release has at most 100 tracks, so every one of them is listed.
        $stats = $this->stats($ownerId, ['release_id' => $releaseId], self::MAX_LIMIT);

        return [
            'artist_net' => $stats['totals']['artist_net'],
            'quantity' => $stats['totals']['quantity'],
            'tracks' => array_map(fn (array $track) => ['track_id' => $track['track_id'], 'quantity' => $track['quantity'], 'artist_net' => $track['artist_net']], $stats['by_track']),
        ];
    }

    private function sum(int $ownerId, ?int $afterId): string
    {
        $sum = self::ZERO;
        $this->revenue->eachLedgerAmount($ownerId, $afterId, function ($entry) use (&$sum) {
            $sum = Decimal::add($sum, $entry->amount);
        });

        return $sum;
    }
}
