<?php

namespace App\Services\Catalog;

use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class ReleaseTypeValidator
{
    public function validate(array $metadata, Collection $assets): void
    {
        $durations = [];
        foreach ($metadata['tracks'] as $track) {
            $asset = $assets->first(fn ($asset) => $asset->kind === 'audio' && $asset->track_id === $track['id']);
            if (! isset($asset?->technical['duration_seconds'])) {
                return; // Legacy audio: completeness is checked separately.
            }
            $durations[] = $asset->technical['duration_seconds'];
        }
        $count = count($durations);
        $total = array_sum($durations);
        $rules = config('catalog.release_types');
        $r = $rules[$metadata['release_type']];
        $valid = match ($metadata['release_type']) {
            'single' => $count >= $r['min_tracks'] && $count <= $r['max_tracks'] && max($durations) < $r['max_track_seconds_exclusive'] && $total < $r['max_total_seconds_exclusive'],
            'ep' => $total < $r['max_total_seconds_exclusive'] && (($count >= $r['min_tracks'] && $count <= $r['max_tracks']) || ($count >= $r['long_track_min_tracks'] && $count <= $r['long_track_max_tracks'] && max($durations) >= $r['long_track_min_seconds'])),
            'album' => $count >= $r['min_tracks'] || $total >= $r['min_total_seconds'],
        };
        if (! $valid) {
            $rule = match ($metadata['release_type']) {
                'single' => "{$r['min_tracks']}–{$r['max_tracks']} tracks, each < {$r['max_track_seconds_exclusive']}s, total < {$r['max_total_seconds_exclusive']}s",
                'ep' => "{$r['min_tracks']}–{$r['max_tracks']} tracks, or {$r['long_track_min_tracks']}–{$r['long_track_max_tracks']} tracks with one ≥ {$r['long_track_min_seconds']}s; total < {$r['max_total_seconds_exclusive']}s",
                'album' => "at least {$r['min_tracks']} tracks or total ≥ {$r['min_total_seconds']}s",
            };
            throw ValidationException::withMessages(['metadata.release_type' => "Release type requires {$rule}; actual: {$count} tracks, ".round($total, 3).'s total.']);
        }
    }
}
