<?php

namespace App\Services\Catalog;

use App\Enums\CatalogStatus;
use App\Models\CatalogAsset;
use App\Models\CatalogRelease;
use App\Models\CatalogSubmission;
use App\Repositories\Contracts\CatalogRepositoryInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class CatalogService
{
    public function __construct(
        private readonly CatalogRepositoryInterface $catalog,
        private readonly CatalogMasterDataService $masters,
    ) {}

    public function list(?int $ownerId, array $filters): LengthAwarePaginator
    {
        return $this->catalog->paginate($ownerId, $filters);
    }

    /**
     * Every name this account has already credited, for the form to suggest. They are never a constraint.
     *
     * @return list<string>
     */
    public function contributorNames(int $ownerId): array
    {
        $names = [];
        $this->catalog->eachMetadata($ownerId, function (array $metadata) use (&$names): void {
            $lists = [$metadata['artists'] ?? [], $metadata['contributors'] ?? []];
            foreach (is_array($metadata['tracks'] ?? null) ? $metadata['tracks'] : [] as $track) {
                array_push($lists, $track['artists'] ?? [], $track['contributors'] ?? []);
            }
            foreach ($lists as $people) {
                foreach (is_array($people) ? $people : [] as $person) {
                    $name = is_string($person['name'] ?? null) ? trim($person['name']) : '';
                    // Releases are read newest first, so the latest spelling of a name wins.
                    if ($name !== '' && count($names) < 500) {
                        $names[mb_strtolower($name)] ??= $name;
                    }
                }
            }
        });
        ksort($names);

        return array_values($names);
    }

    public function show(string $id, ?int $ownerId): CatalogRelease
    {
        return $this->catalog->details($this->catalog->find($id, $ownerId));
    }

    public function create(int $ownerId, array $data): CatalogRelease
    {
        $metadata = $this->metadata($data['metadata'] ?? [], $data['type']);
        // A new music draft starts with every active music store selected; creators deselect what they do not want.
        if ($data['type'] === 'music' && empty($metadata['stores']) && $stores = $this->masters->destinationCodes('music')) {
            $metadata['stores'] = $stores;
        }
        if ($data['type'] === 'music' && empty($metadata['timezone']) && $this->masters->list('timezones')->contains('code', CatalogTimezoneChoices::DEFAULT_CODE)) {
            $metadata['timezone'] = CatalogTimezoneChoices::DEFAULT_CODE;
        }

        return DB::transaction(function () use ($ownerId, $data, $metadata) {
            $release = $this->catalog->create([
                'user_id' => $ownerId, 'type' => $data['type'], 'title' => $data['title'],
                'metadata' => $metadata, 'status' => CatalogStatus::Draft,
            ]);
            $this->catalog->activity($release, $ownerId, 'created');

            return $release;
        });
    }

    public function update(string $id, int $ownerId, array $data): CatalogRelease
    {
        return DB::transaction(function () use ($id, $ownerId, $data) {
            $release = $this->catalog->find($id, $ownerId, true);
            $this->editable($release);
            $changes = array_intersect_key($data, array_flip(['title', 'metadata']));
            if (array_key_exists('metadata', $changes)) {
                $changes['metadata'] = $this->metadata($changes['metadata'], $release->type, false, $release->metadata ?? []);
                $trackIds = array_column($changes['metadata']['tracks'] ?? [], 'id');
                foreach ($this->catalog->assets($release) as $asset) {
                    if ($asset->kind === 'audio' && ! in_array($asset->track_id, $trackIds, true)) {
                        $this->catalog->retireAsset($asset);
                    }
                }
            }
            $this->catalog->update($release, $changes);
            $this->catalog->activity($release, $ownerId, 'draft_updated');

            return $this->catalog->details($release);
        });
    }

    public function delete(string $id, int $ownerId): void
    {
        $assets = DB::transaction(function () use ($id, $ownerId) {
            $release = $this->catalog->find($id, $ownerId, true);
            if ($release->status !== CatalogStatus::Draft || $release->version !== 0) {
                throw new ConflictHttpException('Only an unsubmitted draft can be deleted.');
            }
            $assets = $this->catalog->assets($release, false);
            $this->catalog->delete($release);

            return $assets;
        });
        foreach ($assets as $asset) {
            Storage::disk($asset->disk)->delete($asset->path);
        }
    }

    public function upload(string $id, int $ownerId, UploadedFile $file, array $data): CatalogRelease
    {
        $release = $this->catalog->find($id, $ownerId);
        $this->editable($release);
        $technical = null;
        if ($data['kind'] === 'audio') {
            try {
                $inspection = app(AudioInspector::class)->inspect($file->getRealPath());
            } catch (\InvalidArgumentException $e) {
                throw ValidationException::withMessages(['file' => $e->getMessage()]);
            }
            if ($violations = $inspection->violations(config('catalog.audio'))) {
                throw ValidationException::withMessages(['file' => $violations]);
            }
            $technical = $inspection->toArray();
        }
        if ($data['kind'] === 'artwork' && ($size = @getimagesize($file->getRealPath()))) {
            $technical = ['width' => $size[0], 'height' => $size[1]];
        }
        $disk = (string) config('catalog.disk');
        $path = $file->store('releases/'.$id, ['disk' => $disk, 'visibility' => 'private']);
        if (! $path) {
            throw new \RuntimeException('Catalog file could not be stored.');
        }

        try {
            return DB::transaction(function () use ($id, $ownerId, $file, $data, $disk, $path, $technical) {
                $release = $this->catalog->find($id, $ownerId, true);
                $this->editable($release);
                $kind = $data['kind'];
                if (($kind === 'audio' && $release->type !== 'music') || ($kind === 'video' && $release->type !== 'music_video')) {
                    throw ValidationException::withMessages(['kind' => 'This asset type does not belong to this release.']);
                }
                if ($kind === 'audio' && ! in_array($data['track_id'], array_column($release->metadata['tracks'] ?? [], 'id'), true)) {
                    throw ValidationException::withMessages(['track_id' => 'Add the track to this release before uploading its audio.']);
                }
                $asset = $this->catalog->addAsset($release, [
                    'technical' => $technical,
                    'kind' => $kind, 'track_id' => $data['track_id'] ?? null,
                    'disk' => $disk, 'path' => $path,
                    'original_name' => mb_substr(preg_replace('/[\x00-\x1F\x7F]/', '', basename(str_replace('\\', '/', $file->getClientOriginalName()))), 0, 255),
                    'mime_type' => $file->getMimeType(), 'size' => $file->getSize(),
                    'sha256' => hash_file('sha256', $file->getRealPath()),
                ]);
                $this->catalog->update($release, ['updated_at' => now()]);
                $this->catalog->activity($release, $ownerId, 'asset_uploaded', ['context' => ['asset_id' => $asset->id]]);

                return $this->catalog->details($release);
            });
        } catch (\Throwable $e) {
            Storage::disk($disk)->delete($path);
            throw $e;
        }
    }

    public function removeAsset(string $id, int $ownerId, string $assetId): void
    {
        DB::transaction(function () use ($id, $ownerId, $assetId) {
            $release = $this->catalog->find($id, $ownerId, true);
            $this->editable($release);
            $asset = $this->catalog->asset($release, $assetId);
            $this->catalog->retireAsset($asset);
            $this->catalog->activity($release, $ownerId, 'asset_removed', ['context' => ['asset_id' => $assetId]]);
        });
    }

    public function asset(string $id, ?int $ownerId, string $assetId): CatalogAsset
    {
        return $this->catalog->asset($this->catalog->find($id, $ownerId), $assetId);
    }

    public function submit(string $id, int $ownerId): CatalogRelease
    {
        return DB::transaction(function () use ($id, $ownerId) {
            $release = $this->catalog->find($id, $ownerId, true);
            $this->editable($release);
            $metadata = $this->metadata($release->metadata, $release->type, true);
            $assets = $this->catalog->assets($release);
            $errors = [];
            if ($release->type === 'music') {
                if (! $assets->contains('kind', 'artwork')) {
                    $errors['assets.artwork'] = 'Upload cover artwork before submitting.';
                }
                foreach ($metadata['tracks'] as $index => $track) {
                    if (! $assets->contains(fn ($asset) => $asset->kind === 'audio' && $asset->track_id === $track['id'])) {
                        $errors['metadata.tracks.'.$index.'.audio'] = 'Upload audio for this track.';
                    }
                }
            } elseif (! $assets->contains('kind', 'video')) {
                $errors['assets.video'] = 'Upload the music video before submitting.';
            }
            foreach ($assets as $asset) {
                if (! Storage::disk($asset->disk)->exists($asset->path)) {
                    $errors['assets.'.$asset->id] = 'The stored file is missing. Upload it again.';
                }
            }
            $minimum = (int) config('catalog.min_artwork_px');
            foreach ($assets->where('kind', 'artwork') as $asset) {
                if (! isset($errors['assets.'.$asset->id]) && ($side = $this->artworkShortSide($asset)) !== null && $side < $minimum) {
                    $errors['assets.artwork'] = "The cover must be at least {$minimum} × {$minimum} pixels. Upload a larger image.";
                }
            }
            if ($errors) {
                throw ValidationException::withMessages($errors);
            }
            if ($release->type === 'music') {
                app(ReleaseTypeValidator::class)->validate($metadata, $assets);
            }
            $from = $release->status->value;
            $this->catalog->update($release, [
                'version' => $release->version + 1, 'status' => CatalogStatus::WaitingForReview,
                'submitted_at' => now(), 'distribution' => null,
                'has_change_request' => false,
                'metadata' => $metadata,
            ]);
            $this->catalog->submit($release, [
                'id' => $release->id, 'type' => $release->type, 'title' => $release->title,
                'readiness_version' => 2,
                'metadata' => $metadata, 'assets' => $assets->map(fn ($asset) => $asset->only(['id', 'kind', 'track_id', 'original_name', 'mime_type', 'size', 'sha256', 'technical']))->all(),
                'master_data' => $this->masters->snapshot($metadata),
            ]);
            foreach ($metadata['stores'] as $store) {
                $this->catalog->delivery($release, $store, ['status' => 'pending']);
            }
            $this->catalog->activity($release, $ownerId, 'submitted', ['from_status' => $from, 'to_status' => $release->status->value]);

            return $this->catalog->details($release);
        });
    }

    public function requestChange(string $id, int $ownerId, string $message): CatalogRelease
    {
        return DB::transaction(function () use ($id, $ownerId, $message) {
            $release = $this->catalog->find($id, $ownerId, true);
            if ($release->status->editable() || in_array($release->status, [CatalogStatus::Rejected, CatalogStatus::Archived], true)) {
                throw new ConflictHttpException('A change request requires an active submitted release.');
            }
            if ($release->has_change_request) {
                throw new ConflictHttpException('A change request is already waiting for review.');
            }
            $this->catalog->update($release, ['has_change_request' => true]);
            $this->catalog->activity($release, $ownerId, 'change_requested', ['message' => $message]);

            return $this->catalog->details($release);
        });
    }

    public function transition(string $id, int $adminId, array $data): CatalogRelease
    {
        return DB::transaction(function () use ($id, $adminId, $data) {
            $release = $this->catalog->find($id, null, true);
            $this->version($release, $data['version']);
            $next = CatalogStatus::from($data['status']);
            if (! in_array($next, $release->status->next(), true)) {
                throw new ConflictHttpException('This status transition is not allowed.');
            }
            if ($next === CatalogStatus::ProcessingDistribution && empty($release->distribution['reference'])) {
                throw ValidationException::withMessages(['distribution.reference' => 'Record the distributor submission reference first.']);
            }
            if ($next === CatalogStatus::Live) {
                $deliveries = $this->catalog->deliveries($release);
                // A removed store is no longer part of the distribution, so it does not hold the release back.
                $remaining = $deliveries->where('status', '!=', 'removed');
                if ($remaining->isEmpty() || $remaining->contains(fn ($delivery) => $delivery->status !== 'live')) {
                    throw ValidationException::withMessages(['stores' => 'Confirm every selected store is live first. Individual store availability is tracked separately.']);
                }
            }
            $from = $release->status->value;
            if ($release->has_change_request && ! in_array($next, [CatalogStatus::ChangesRequested, CatalogStatus::Rejected], true)) {
                throw new ConflictHttpException('Resolve the customer change request before advancing distribution.');
            }
            $this->catalog->update($release, ['status' => $next, 'has_change_request' => false]);
            $this->catalog->activity($release, $adminId, 'status_changed', [
                'from_status' => $from, 'to_status' => $next->value,
                'message' => $data['message'] ?? null, 'fields' => $data['fields'] ?? null,
            ]);
            // An internal note (e.g. the QC checklist) is stored in the same transaction as the move.
            if (filled($data['note'] ?? null)) {
                $this->catalog->activity($release, $adminId, 'internal_note', ['internal' => true, 'message' => $data['note']]);
            }

            return $this->catalog->details($release);
        });
    }

    /** Take a submission from the queue: assign the admin and start review in one step. */
    public function claim(string $id, int $adminId, int $version): CatalogRelease
    {
        return DB::transaction(function () use ($id, $adminId, $version) {
            $release = $this->catalog->find($id, null, true);
            $this->version($release, $version);
            if ($release->status !== CatalogStatus::WaitingForReview) {
                throw new ConflictHttpException('Only a submission waiting for review can be claimed.');
            }
            if ($release->assigned_admin_id !== null && $release->assigned_admin_id !== $adminId) {
                throw new ConflictHttpException('Another admin already holds this submission.');
            }
            $this->catalog->update($release, ['assigned_admin_id' => $adminId, 'status' => CatalogStatus::UnderReview]);
            $this->catalog->activity($release, $adminId, 'assigned', ['internal' => true, 'context' => ['assigned_admin_id' => $adminId, 'claimed' => true]]);
            $this->catalog->activity($release, $adminId, 'status_changed', ['from_status' => CatalogStatus::WaitingForReview->value, 'to_status' => CatalogStatus::UnderReview->value]);

            return $this->catalog->details($release);
        });
    }

    public function assign(string $id, int $adminId, ?int $assignee): CatalogRelease
    {
        return DB::transaction(function () use ($id, $adminId, $assignee) {
            $release = $this->catalog->find($id, null, true);
            if ($assignee !== null && ! $this->catalog->isActiveAdmin($assignee)) {
                throw ValidationException::withMessages(['assigned_admin_id' => 'Choose an active super admin.']);
            }
            $this->catalog->update($release, ['assigned_admin_id' => $assignee]);
            $this->catalog->activity($release, $adminId, 'assigned', ['internal' => true, 'context' => ['assigned_admin_id' => $assignee]]);

            return $this->catalog->details($release);
        });
    }

    public function note(string $id, int $adminId, string $message): CatalogRelease
    {
        return DB::transaction(function () use ($id, $adminId, $message) {
            $release = $this->catalog->find($id, null, true);
            $this->catalog->activity($release, $adminId, 'internal_note', ['internal' => true, 'message' => $message]);

            return $this->catalog->details($release);
        });
    }

    public function distribution(string $id, int $adminId, array $data): CatalogRelease
    {
        return DB::transaction(function () use ($id, $adminId, $data) {
            $release = $this->catalog->find($id, null, true);
            $this->version($release, $data['version']);
            if (! in_array($release->status, [CatalogStatus::Approved, CatalogStatus::ProcessingDistribution, CatalogStatus::Scheduled, CatalogStatus::Live], true)) {
                throw new ConflictHttpException('Approve the current submission before recording distribution.');
            }
            if ($release->has_change_request) {
                throw new ConflictHttpException('Resolve the customer change request before recording a distribution submission.');
            }
            foreach ($data['isrcs'] ?? [] as $identifier) {
                if (! in_array($identifier['track_id'], array_column($release->metadata['tracks'] ?? [], 'id'), true)) {
                    throw ValidationException::withMessages(['isrcs' => 'Every ISRC must reference a track in this release.']);
                }
            }
            if (! empty($data['video_isrc']) && $release->type !== 'music_video') {
                throw ValidationException::withMessages(['video_isrc' => 'A video ISRC belongs to a music video release.']);
            }
            $this->catalog->update($release, ['distribution' => $data]);
            $this->catalog->activity($release, $adminId, 'distribution_recorded', ['internal' => true, 'context' => $data]);

            return $this->catalog->details($release);
        });
    }

    public function delivery(string $id, int $adminId, string $store, array $data): CatalogRelease
    {
        return DB::transaction(function () use ($id, $adminId, $store, $data) {
            $release = $this->catalog->find($id, null, true);
            $this->version($release, $data['version']);
            if (! in_array($release->status, [CatalogStatus::ProcessingDistribution, CatalogStatus::Scheduled, CatalogStatus::Live], true)) {
                throw new ConflictHttpException('Store updates require a release submitted for distribution.');
            }
            if (! in_array($store, $release->metadata['stores'], true)) {
                throw ValidationException::withMessages(['store' => 'This store is not selected for this submission.']);
            }
            $this->catalog->delivery($release, $store, [
                'status' => $data['status'], 'url' => $data['url'] ?? null,
                'live_at' => $data['status'] === 'live' ? now() : null,
            ]);
            // A release stays live only while nothing is pending or failed and at least one store carries it.
            $carried = $this->catalog->deliveries($release)->where('status', 'live')->isNotEmpty();
            if ($release->status === CatalogStatus::Live && (! in_array($data['status'], ['live', 'removed'], true) || ! $carried)) {
                $this->catalog->update($release, ['status' => CatalogStatus::ProcessingDistribution]);
                $this->catalog->activity($release, $adminId, 'status_changed', ['from_status' => 'live', 'to_status' => 'processing_distribution']);
            }
            $this->catalog->activity($release, $adminId, 'store_updated', ['message' => $store.': '.$data['status']]);

            return $this->catalog->details($release);
        });
    }

    /** Marks every selected store live at once, leaving the ones staff recorded as removed or failed. */
    public function deliverAll(string $id, int $adminId, int $version): CatalogRelease
    {
        return DB::transaction(function () use ($id, $adminId, $version) {
            $release = $this->catalog->find($id, null, true);
            $this->version($release, $version);
            if (! in_array($release->status, [CatalogStatus::ProcessingDistribution, CatalogStatus::Scheduled, CatalogStatus::Live], true)) {
                throw new ConflictHttpException('Store updates require a release submitted for distribution.');
            }
            $current = $this->catalog->deliveries($release)->keyBy('store');
            $updated = 0;
            foreach ($release->metadata['stores'] as $store) {
                $delivery = $current->get($store);
                if (in_array($delivery?->status, ['live', 'removed', 'failed'], true)) {
                    continue;
                }
                $this->catalog->delivery($release, $store, ['status' => 'live', 'url' => $delivery?->url, 'live_at' => now()]);
                $updated++;
            }
            if ($updated > 0) {
                $this->catalog->activity($release, $adminId, 'store_updated', ['message' => $updated.' stores: live']);
            }

            return $this->catalog->details($release);
        });
    }

    public function submission(string $id, ?int $ownerId, int $version): CatalogSubmission
    {
        return $this->catalog->submission($this->catalog->find($id, $ownerId), $version);
    }

    private function editable(CatalogRelease $release): void
    {
        if (! $release->status->editable()) {
            throw new ConflictHttpException('This submission is locked. Request changes before editing.');
        }
    }

    private function version(CatalogRelease $release, int $version): void
    {
        if ($version !== $release->version || $version < 1) {
            throw new ConflictHttpException('The submission version has changed. Refresh before continuing.');
        }
    }

    /**
     * Validate release metadata. `$stored` is the draft's saved metadata when it is being edited:
     * a value that is identical to the saved one is kept even if it no longer satisfies the current
     * rules, so older drafts stay editable. New or changed values must be valid, and submission
     * (`$complete`) is always strict.
     */
    private function metadata(array $metadata, string $type, bool $complete = false, ?array $stored = null): array
    {
        $metadata = CatalogLegacyValues::normalize($metadata);
        $stored = $stored === null || $complete ? null : CatalogLegacyValues::normalize($stored);
        $validated = $this->validatedMetadata($metadata, CatalogMetadataRules::rules($complete, $type), $stored);
        $validated = $this->masters->normalize($validated, $stored);
        $errors = [];
        if ($complete) {
            $artists = ['metadata.artists' => $validated['artists']];
            $contributors = $type === 'music_video' ? ['metadata.contributors' => $validated['contributors']] : [];
            foreach ($validated['tracks'] ?? [] as $index => $track) {
                $contributors['metadata.tracks.'.$index.'.contributors'] = $track['contributors'];
            }
            // Optional music release credits must obey the same person-level requirements.
            if ($type === 'music' && isset($validated['contributors'])) {
                $this->validatePeople($validated['contributors'], 'metadata.contributors', $errors, $type);
            }
            $items = $type === 'music_video' ? ['metadata' => $validated] : [];
            foreach ($validated['tracks'] ?? [] as $index => $track) {
                $items['metadata.tracks.'.$index] = $track;
            }
            foreach ($items as $field => $item) {
                if (($item['origin'] ?? null) === 'cover') {
                    foreach (['original_artist', 'original_title'] as $key) {
                        if (blank($item[$key] ?? null)) {
                            $errors[$field.'.'.$key] = 'This field is required for a cover.';
                        }
                    }
                    if (! in_array($item['cover_license_confirmed'] ?? null, [true, 1, '1'], true)) {
                        $errors[$field.'.cover_license_confirmed'] = 'Confirm the cover licence before submitting.';
                    }
                }
                if (($item['publishing'] ?? null) === 'publisher' && blank($item['publisher_name'] ?? null)) {
                    $errors[$field.'.publisher_name'] = 'Publisher name is required.';
                }
                if (($item['contains_samples'] ?? false) && ! in_array($item['samples_cleared'] ?? null, [true, 1, '1'], true)) {
                    $errors[$field.'.samples_cleared'] = 'Sample clearance must be confirmed.';
                }
                $remixers = array_merge(array_column($item['contributors'] ?? [], 'role'), array_column($item['artists'] ?? [], 'role'));
                if (($item['is_remix'] ?? false) && ! in_array('remixer', $remixers, true)) {
                    $errors[$field.'.contributors'] = 'A remix requires at least one remixer.';
                }
            }
            foreach ($artists as $field => $people) {
                if (! in_array('primary', array_column($people, 'role'), true)) {
                    $errors[$field] = 'At least one primary artist is required.';
                }
            }
            foreach ($contributors as $field => $people) {
                $this->validatePeople($people, $field, $errors, $type);
                if (! in_array('songwriter', array_column($people, 'role'), true)) {
                    $errors[$field] = 'At least one songwriter is required.';
                }
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return $validated;
    }

    private function validatePeople(array $people, string $field, array &$errors, string $type): void
    {
        foreach ($people as $index => $person) {
            if ($type === 'music_video' && in_array($person['role'], ['songwriter', 'composer', 'lyricist'], true) && blank($person['legal_name'] ?? null)) {
                $errors[$field.'.'.$index.'.legal_name'] = 'Writer credits require a full legal name.';
            }
            if ($person['role'] === 'musician' && blank($person['instrument'] ?? null)) {
                $errors[$field.'.'.$index.'.instrument'] = 'Musician credits require an instrument.';
            }
        }
    }

    /** @return array<string, mixed> */
    private function validatedMetadata(array $metadata, array $rules, ?array $stored): array
    {
        $validator = Validator::make(['metadata' => $metadata], $rules);
        if (! $validator->fails()) {
            return $validator->validated()['metadata'] ?? [];
        }
        $data = $validator->getData();
        $current = ['metadata' => $stored];
        $errors = array_filter($validator->errors()->toArray(), fn (array $messages, string $attribute) => $stored === null
            || ! Arr::has($data, $attribute) || ! Arr::has($current, $attribute)
            || $this->canonical(Arr::get($current, $attribute)) !== $this->canonical(Arr::get($data, $attribute)), ARRAY_FILTER_USE_BOTH);
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        // Every remaining failure is an unchanged legacy value: keep only the fields that have rules.
        return $this->ruledFields($data, array_keys($validator->getRules()))['metadata'] ?? [];
    }

    /** Compare saved and submitted values regardless of key order (JSON columns do not keep it). */
    private function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        $value = array_map(fn (mixed $item) => $this->canonical($item), $value);
        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, string>  $ruleKeys
     * @return array<string, mixed>
     */
    private function ruledFields(array $data, array $ruleKeys, string $prefix = ''): array
    {
        $result = [];
        foreach ($data as $key => $value) {
            $path = $prefix === '' ? (string) $key : $prefix.'.'.$key;
            if (is_array($value) && array_filter($ruleKeys, fn (string $rule) => str_starts_with($rule, $path.'.'))) {
                $result[$key] = $this->ruledFields($value, $ruleKeys, $path);
            } elseif (in_array($path, $ruleKeys, true)) {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    /** Shorter side of a stored cover: the saved size, or measured from the file for covers uploaded before sizes were stored. */
    private function artworkShortSide(CatalogAsset $asset): ?int
    {
        $technical = $asset->technical;
        if (isset($technical['width'], $technical['height'])) {
            return min((int) $technical['width'], (int) $technical['height']);
        }
        $size = @getimagesizefromstring((string) Storage::disk($asset->disk)->get($asset->path));

        return $size ? min($size[0], $size[1]) : null;
    }
}
