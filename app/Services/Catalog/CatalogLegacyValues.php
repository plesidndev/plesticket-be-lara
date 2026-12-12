<?php

namespace App\Services\Catalog;

/**
 * Maps values from earlier catalog vocabularies to the current ones.
 *
 * Applied to metadata being saved (and to the stored copy it is compared with). It never
 * touches submission snapshots, and values it does not recognise are left as they are.
 */
class CatalogLegacyValues
{
    private const AI_USAGE = ['none' => 'human_no_ai', 'assisted' => 'human_ai_assisted', 'generated' => 'fully_ai'];

    private const ARTIST_ROLES = ['featured' => 'featuring'];

    private const CONTRIBUTOR_ROLES = ['composer' => 'songwriter', 'lyricist' => 'songwriter', 'performer' => 'musician'];

    /** @param array<string, mixed> $metadata */
    public static function normalize(array $metadata): array
    {
        $metadata = self::level($metadata);
        if (isset($metadata['tracks']) && is_array($metadata['tracks'])) {
            foreach ($metadata['tracks'] as $index => $track) {
                if (is_array($track)) {
                    $metadata['tracks'][$index] = self::level($track);
                }
            }
        }

        return $metadata;
    }

    /** @param array<string, mixed> $data */
    private static function level(array $data): array
    {
        if (is_string($data['ai_usage'] ?? null)) {
            $data['ai_usage'] = self::AI_USAGE[$data['ai_usage']] ?? $data['ai_usage'];
        }
        if (is_string($data['pricing_tier'] ?? null) && in_array(strtoupper($data['pricing_tier']), CatalogMetadataRules::PRICING_TIERS, true)) {
            $data['pricing_tier'] = strtoupper($data['pricing_tier']);
        }
        if (isset($data['artists']) && is_array($data['artists'])) {
            $data['artists'] = self::roles($data['artists'], self::ARTIST_ROLES);
        }
        if (isset($data['contributors']) && is_array($data['contributors'])) {
            $data['contributors'] = self::roles($data['contributors'], self::CONTRIBUTOR_ROLES);
        }

        return $data;
    }

    /**
     * @param  array<int, mixed>  $people
     * @param  array<string, string>  $map
     */
    private static function roles(array $people, array $map): array
    {
        $seen = [];
        $result = [];
        foreach ($people as $person) {
            if (is_array($person) && is_string($person['role'] ?? null) && isset($map[$person['role']])) {
                $person['role'] = $map[$person['role']];
                // Two legacy roles (composer + lyricist) can collapse into one credit.
                $key = is_string($person['name'] ?? null) ? mb_strtolower($person['name']).'|'.$person['role'] : null;
                if ($key !== null && isset($seen[$key])) {
                    continue;
                }
                if ($key !== null) {
                    $seen[$key] = true;
                }
            }
            $result[] = $person;
        }

        return $result;
    }
}
