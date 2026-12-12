<?php

namespace App\Services\Catalog;

use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use RuntimeException;

/**
 * Builds metadata.xlsx from an immutable submission snapshot: one row per track, columns in the
 * order of the ONErpm upload form (album info, track, distribution preferences) so an admin can
 * copy values straight across. Release-level values repeat on every track row.
 */
class CatalogMetadataSheet
{
    private const AI_LABELS = [
        'human_no_ai' => 'Human Created, No AI', 'human_ai_assisted' => 'Human Created, AI-Assisted',
        'human_partially_ai' => 'Human Created, Partially AI-Generated', 'fully_ai' => 'Fully AI-Generated',
    ];

    /** @var array<int, string> */
    public const COLUMNS = [
        'Album Title', 'Various Artists', 'Primary Artist', 'Additional Artists', 'Main Genre', 'Secondary Genre',
        'Language', 'Label', '© Year', '© Owner', '℗ Year', '℗ Owner', 'UPC',
        'Track #', 'Audio File', 'Track Title', 'Alternative Version', 'Track Artists', 'Producers & Engineers',
        'Songwriters', 'Musicians', 'AI Classification', 'Instrumental', 'Track Language', 'Lyrics', 'Explicit', 'ISRC',
        'Territory', 'Release Date', 'Timezone', 'Pricing', 'Short Clips', 'Stores',
    ];

    /** Writes the workbook to a temporary file and returns its path; the caller removes it. */
    public function build(array $snapshot): string
    {
        $path = tempnam(sys_get_temp_dir(), 'catalog-sheet-');
        if ($path === false) {
            throw new RuntimeException('Could not create the metadata spreadsheet.');
        }
        try {
            $writer = new Writer;
            $writer->openToFile($path);
            $writer->addRow($this->row(self::COLUMNS));
            foreach ($this->rows($snapshot) as $row) {
                $writer->addRow($this->row($row));
            }
            $writer->close();
        } catch (\Throwable $e) {
            @unlink($path);
            throw $e;
        }

        return $path;
    }

    /** @return array<int, array<int, string>> */
    public function rows(array $snapshot): array
    {
        $metadata = $snapshot['metadata'] ?? [];
        $names = collect($snapshot['master_data'] ?? [])->pluck('name', 'field')->all();
        $name = fn (string $field, mixed $code): string => (string) ($names['metadata.'.$field] ?? $code ?? '');
        $label = (string) ($metadata['label'] ?? '');
        $artists = $metadata['artists'] ?? [];
        $release = [
            (string) ($snapshot['title'] ?? ''),
            ! empty($metadata['various_artists']) ? 'Yes' : 'No',
            $this->people($artists, fn ($person) => $person['role'] === 'primary'),
            $this->people($artists, fn ($person) => $person['role'] !== 'primary', true),
            $name('primary_genre', $metadata['primary_genre'] ?? null),
            $name('secondary_genre', $metadata['secondary_genre'] ?? null),
            $name('language', $metadata['language'] ?? null),
            $label,
            (string) ($metadata['copyright_year'] ?? ''), $this->owner($metadata['copyright_owner'] ?? null, $label),
            (string) ($metadata['recording_year'] ?? ''), $this->owner($metadata['recording_owner'] ?? null, $label),
            (string) ($metadata['upc'] ?? ''),
        ];
        $distribution = [
            implode(', ', array_filter(array_map(fn ($index) => $names['metadata.territories.'.$index] ?? ($metadata['territories'][$index] ?? null), array_keys($metadata['territories'] ?? [])))),
            (string) ($metadata['release_date'] ?? ''),
            $name('timezone', $metadata['timezone'] ?? null),
            (string) ($metadata['pricing_tier'] ?? ''),
            ! empty($metadata['short_clips']) ? 'Yes' : 'No',
            implode(', ', array_filter(array_map(fn ($index) => $names['metadata.stores.'.$index] ?? ($metadata['stores'][$index] ?? null), array_keys($metadata['stores'] ?? [])))),
        ];
        $audio = collect($snapshot['assets'] ?? [])->where('kind', 'audio')->keyBy('track_id');
        $rows = [];
        foreach ($metadata['tracks'] ?? [] as $index => $track) {
            $credits = $track['contributors'] ?? [];
            $instrument = fn (array $person, int $position) => $names['metadata.tracks.'.$index.'.contributors.'.$position.'.instrument'] ?? $person['instrument'] ?? '';
            $rows[] = [
                ...$release,
                (string) ($index + 1),
                (string) ($audio[$track['id']]['original_name'] ?? ''),
                (string) ($track['title'] ?? ''),
                (string) ($track['version'] ?? ''),
                $this->people($track['artists'] ?? [], fn () => true, true),
                $this->people($credits, fn ($person) => in_array($person['role'], CatalogMetadataRules::PRODUCER_ENGINEER_ROLES, true), true),
                $this->people($credits, fn ($person) => $person['role'] === 'songwriter'),
                implode('; ', array_filter(array_map(
                    fn ($person, $position) => in_array($person['role'], ['musician', 'performer'], true) ? $person['name'].' ('.$instrument($person, $position).')' : null,
                    $credits, array_keys($credits),
                ))),
                self::AI_LABELS[$track['ai_usage'] ?? ''] ?? (string) ($track['ai_usage'] ?? ''),
                ! empty($track['instrumental']) ? 'Yes' : 'No',
                $name('tracks.'.$index.'.language', $track['language'] ?? null),
                (string) ($track['lyrics'] ?? ''),
                match ($track['explicit'] ?? null) {
                    'yes' => 'Yes', 'no' => 'No', default => (string) ($track['explicit'] ?? '')
                },
                (string) ($track['isrc'] ?? ''),
                ...$distribution,
            ];
        }

        return $rows;
    }

    private function owner(mixed $owner, string $label): string
    {
        return filled($owner) ? (string) $owner : $label;
    }

    /** @param  callable(array): bool  $filter */
    private function people(array $people, callable $filter, bool $withRole = false): string
    {
        return implode('; ', array_map(
            fn ($person) => $withRole ? $person['name'].' ('.str_replace('_', ' ', $person['role']).')' : $person['name'],
            array_filter($people, $filter),
        ));
    }

    /** @param  array<int, string>  $values */
    private function row(array $values): Row
    {
        // Every value is written as a string cell (formula detection is off), so leading = + - @ stay literal.
        return Row::fromValues($values, detectFormulas: false);
    }
}
