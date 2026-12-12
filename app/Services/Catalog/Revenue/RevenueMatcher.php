<?php

namespace App\Services\Catalog\Revenue;

use App\Models\CatalogRelease;

/**
 * Finds the release and track a report row belongs to, from identifiers preloaded once per import.
 * Anything that could mean two releases or two tracks stays unmatched for a human to decide.
 */
class RevenueMatcher
{
    /** @var array<string, array<string, array{release_id: string, track_id: ?string, owner_id: int}>> isrc => release:track */
    private array $isrcs = [];

    /** @var array<string, array<string, CatalogRelease>> upc => release id */
    private array $upcs = [];

    /** @var array<string, array<string, array<string, ?string>>> release id => normalized title => track ids */
    private array $titles = [];

    /**
     * Only identifiers an admin recorded for a release the distributor received are trusted: the ISRCs, video
     * ISRC and UPC of a distribution record with a partner reference. Whatever a creator typed in the metadata
     * can never decide who is paid. Track titles from the metadata only help tell tracks apart within a UPC.
     *
     * @param  iterable<CatalogRelease>  $releases
     */
    public function __construct(iterable $releases)
    {
        foreach ($releases as $release) {
            $distribution = $release->distribution ?? [];
            if (blank($distribution['reference'] ?? null)) {
                continue;
            }
            $owner = (int) $release->user_id;
            foreach ($distribution['isrcs'] ?? [] as $identifier) {
                $this->addIsrc($identifier['isrc'] ?? null, $release->id, $identifier['track_id'] ?? null, $owner);
            }
            foreach ($release->metadata['tracks'] ?? [] as $track) {
                foreach ($this->titleKeys($track) as $key) {
                    $this->titles[$release->id][$key][$track['id']] = $track['id'];
                }
            }
            $this->addIsrc($distribution['video_isrc'] ?? null, $release->id, null, $owner);
            $upc = self::code($distribution['upc'] ?? null);
            if ($upc !== null) {
                $this->upcs[$upc][$release->id] = $release;
            }
        }
    }

    /** @return array{release_id: string, track_id: ?string, owner_id: int, match_method: string}|null */
    public function match(?string $isrc, ?string $upc, ?string $title): ?array
    {
        $isrc = self::code($isrc);
        $upc = self::code($upc);
        if ($isrc !== null && isset($this->isrcs[$isrc])) {
            $candidates = $this->isrcs[$isrc];
            if ($upc !== null && count($candidates) > 1) {
                $sameUpc = array_filter($candidates, fn ($candidate) => isset($this->upcs[$upc][$candidate['release_id']]));
                $candidates = $sameUpc ?: $candidates;
            }

            return count($candidates) === 1 ? [...reset($candidates), 'match_method' => 'isrc'] : null;
        }
        if ($upc === null || ! isset($this->upcs[$upc]) || $title === null) {
            return null;
        }
        // A UPC recorded for releases of different owners cannot say whose money this is; a title must not decide.
        if (count(array_unique(array_map(fn (CatalogRelease $release) => (int) $release->user_id, $this->upcs[$upc]))) > 1) {
            return null;
        }
        $found = [];
        foreach ($this->upcs[$upc] as $release) {
            foreach ($this->titles[$release->id][self::title($title)] ?? [] as $trackId) {
                $found[] = ['release_id' => $release->id, 'track_id' => $trackId, 'owner_id' => (int) $release->user_id];
            }
        }

        return count($found) === 1 ? [...$found[0], 'match_method' => 'upc_title'] : null;
    }

    private function addIsrc(?string $isrc, string $release, ?string $track, int $owner): void
    {
        $isrc = self::code($isrc);
        if ($isrc !== null) {
            $this->isrcs[$isrc][$release.':'.$track] = ['release_id' => $release, 'track_id' => $track, 'owner_id' => $owner];
        }
    }

    /** @return array<int, string> the title, and the title with its alternative version */
    private function titleKeys(array $track): array
    {
        $title = (string) ($track['title'] ?? '');
        $keys = [self::title($title)];
        if (filled($track['version'] ?? null)) {
            $keys[] = self::title($title.' '.$track['version']);
        }

        return array_values(array_filter(array_unique($keys), fn (string $key) => $key !== ''));
    }

    public static function title(string $title): string
    {
        return preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($title)) ?? '';
    }

    private static function code(mixed $value): ?string
    {
        $code = is_string($value) || is_int($value) ? strtoupper(preg_replace('/[\s-]+/', '', (string) $value) ?? '') : '';

        return $code === '' ? null : $code;
    }
}
