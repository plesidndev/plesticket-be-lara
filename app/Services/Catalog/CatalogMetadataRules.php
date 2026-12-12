<?php

namespace App\Services\Catalog;

use Illuminate\Validation\Rule;

class CatalogMetadataRules
{
    public const ARTIST_ROLES = ['primary', 'performer', 'featuring', 'remixer'];

    public const PRODUCER_ENGINEER_ROLES = ['arranger', 'assistant_producer', 'co_producer', 'cover_designer', 'designer', 'engineer', 'executive_producer', 'illustrator', 'mastering_engineer', 'mixing_engineer', 'photographer', 'producer', 'production_assistant', 'recording_engineer'];

    /** Roles offered to the customer (songwriter, then producer/engineer, then musician). */
    public const CONTRIBUTOR_ROLES = ['songwriter', ...self::PRODUCER_ENGINEER_ROLES, 'musician'];

    /** Accepted on save. `remixer` is kept for existing credits but is not offered. */
    public const ACCEPTED_CONTRIBUTOR_ROLES = [...self::CONTRIBUTOR_ROLES, 'remixer'];

    public const VIDEO_CONTRIBUTOR_ROLES = [...self::ACCEPTED_CONTRIBUTOR_ROLES, 'director'];

    public const AI_USAGE = ['human_no_ai', 'human_ai_assisted', 'human_partially_ai', 'fully_ai'];

    public const EXPLICIT = ['no', 'yes'];

    public const PRICING_TIERS = ['LOW', 'MID', 'HIGH', 'CUSTOM'];

    public const STORE_GROUPS = ['essentials', 'neighbouring_rights', 'ringtone'];

    public static function rules(bool $complete = false, string $type = 'music'): array
    {
        $required = $complete ? 'required' : 'sometimes';
        $rules = [
            'metadata' => ['sometimes', 'array:release_type,various_artists,artists,contributors,primary_genre,secondary_genre,language,label,copyright_year,copyright_owner,recording_year,recording_owner,upc,release_date,original_release_date,release_time,timezone,territories,stores,short_clips,preorder,preorder_date,no_preorder_preview,pricing_tier,tracks,explicit,ai_usage,instrumental,lyrics,isrc,version,rights_confirmed,origin,original_artist,original_title,cover_license_confirmed,publishing,publisher_name,contains_samples,samples_cleared,samples_note,is_remix'],
            'metadata.various_artists' => ['sometimes', 'boolean'],
            'metadata.release_type' => [$type === 'music' ? $required : 'prohibited', 'in:single,ep,album'],
            'metadata.primary_genre' => [$required, 'string', 'max:100'],
            'metadata.secondary_genre' => ['sometimes', 'nullable', 'string', 'max:100'],
            'metadata.language' => [$required, 'string', 'max:50'],
            'metadata.label' => $complete ? ['required', 'string', 'max:255'] : ['sometimes', 'nullable', 'string', 'max:255'],
            'metadata.copyright_year' => [$required, 'integer', 'between:1900,2200'],
            'metadata.copyright_owner' => ['sometimes', 'nullable', 'string', 'max:255'],
            'metadata.recording_year' => [$required, 'integer', 'between:1900,2200'],
            'metadata.recording_owner' => ['sometimes', 'nullable', 'string', 'max:255'],
            'metadata.upc' => ['sometimes', 'nullable', 'regex:/\A(?:[0-9]{12}|[0-9]{13})\z/'],
            'metadata.release_date' => [$required, 'date_format:Y-m-d'],
            'metadata.original_release_date' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'before_or_equal:metadata.release_date'],
            'metadata.release_time' => ['sometimes', 'nullable', 'date_format:H:i'],
            'metadata.timezone' => ['required_with:metadata.release_time', 'nullable', 'string', 'max:40', 'timezone'],
            'metadata.territories' => [$required, 'array', 'size:1'],
            'metadata.territories.*' => ['required', 'string', 'max:40'],
            'metadata.stores' => [$required, 'array', 'min:1', 'max:100'],
            'metadata.stores.*' => ['required', 'string', 'distinct', Rule::in(app(CatalogMasterDataService::class)->destinationCodes($type))],
            'metadata.short_clips' => ['sometimes', 'boolean'],
            'metadata.preorder' => ['sometimes', 'boolean'],
            'metadata.preorder_date' => ['required_if:metadata.preorder,true', 'nullable', 'date_format:Y-m-d', 'before:metadata.release_date'],
            'metadata.no_preorder_preview' => ['sometimes', 'boolean'],
            'metadata.pricing_tier' => ['sometimes', 'nullable', 'string', 'max:100', Rule::in(self::PRICING_TIERS)],
            'metadata.version' => ['sometimes', 'nullable', 'string', 'max:100'],
            'metadata.rights_confirmed' => $complete ? ['required', 'accepted'] : ['sometimes', 'boolean'],
            'metadata.tracks' => [$type === 'music' ? $required : 'prohibited', 'array', 'min:1', 'max:100'],
            'metadata.tracks.*' => ['array:id,title,version,artists,contributors,language,explicit,ai_usage,instrumental,lyrics,isrc,preview_start_seconds,origin,original_artist,original_title,cover_license_confirmed,publishing,publisher_name,contains_samples,samples_cleared,samples_note,is_remix'],
            'metadata.tracks.*.id' => ['required', 'uuid', 'distinct'],
            'metadata.tracks.*.title' => [$required, 'string', 'max:200'],
            'metadata.tracks.*.version' => ['sometimes', 'nullable', 'string', 'max:100'],
            'metadata.tracks.*.preview_start_seconds' => ['sometimes', 'nullable', 'integer', 'min:0'],
        ];
        $rules += self::people('metadata.artists', $required, self::ARTIST_ROLES);
        $rules += self::people('metadata.contributors', $type === 'music_video' ? $required : 'sometimes', self::VIDEO_CONTRIBUTOR_ROLES); // Preserve existing release-level director credits.
        $rules += self::people('metadata.tracks.*.artists', 'sometimes', self::ARTIST_ROLES, 0); // Additional artists beyond the album level; an empty list means none.
        $rules += self::people('metadata.tracks.*.contributors', $required, self::ACCEPTED_CONTRIBUTOR_ROLES);
        foreach (['metadata', 'metadata.tracks.*'] as $prefix) {
            $presence = $prefix === 'metadata' && $type === 'music' ? 'sometimes' : $required;
            $optional = $type === 'music' ? 'sometimes' : $presence; // Hidden in the music wizard but still accepted.
            $rules[$prefix.'.origin'] = [$optional, 'in:original,cover,public_domain'];
            $rules[$prefix.'.publishing'] = [$optional, 'in:none,self,publisher'];
            foreach (['original_artist', 'original_title', 'publisher_name'] as $field) {
                $rules[$prefix.'.'.$field] = ['sometimes', 'nullable', 'string', 'max:255'];
            }
            foreach (['cover_license_confirmed', 'samples_cleared', 'contains_samples', 'is_remix'] as $field) {
                $rules[$prefix.'.'.$field] = [in_array($field, ['contains_samples', 'is_remix']) ? $optional : 'sometimes', 'boolean'];
            }
            $rules[$prefix.'.samples_note'] = ['sometimes', 'nullable', 'string', 'max:2000'];
            $rules[$prefix.'.explicit'] = [$presence, Rule::in(self::EXPLICIT)];
            $rules[$prefix.'.ai_usage'] = [$presence, Rule::in(self::AI_USAGE)];
            $rules[$prefix.'.instrumental'] = [$presence, 'boolean'];
            $rules[$prefix.'.lyrics'] = ['sometimes', 'nullable', 'string', 'max:50000'];
            $rules[$prefix.'.isrc'] = ['sometimes', 'nullable', 'regex:/\A[A-Z]{2}[A-Z0-9]{3}[0-9]{7}\z/'];
        }
        // An instrumental track needs neither lyrics nor a language.
        $rules['metadata.tracks.*.language'] = [$complete ? 'required_unless:metadata.tracks.*.instrumental,true' : 'sometimes', 'nullable', 'string', 'max:50'];

        return $rules;
    }

    private static function people(string $prefix, string $presence, array $roles, int $min = 1): array
    {
        return [
            $prefix => [$presence, 'array', 'min:'.$min, 'max:50'],
            $prefix.'.*' => ['array:name,role,spotify_url,apple_music_url,legal_name,instrument'],
            $prefix.'.*.legal_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            $prefix.'.*.instrument' => ['sometimes', 'nullable', 'string', 'max:100'],
            $prefix.'.*.name' => ['required', 'string', 'max:255'],
            $prefix.'.*.role' => ['required', Rule::in($roles)],
            $prefix.'.*.spotify_url' => ['sometimes', 'nullable', 'url:https', 'max:2048'],
            $prefix.'.*.apple_music_url' => ['sometimes', 'nullable', 'url:https', 'max:2048'],
        ];
    }
}
