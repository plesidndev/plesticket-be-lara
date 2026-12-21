<?php

namespace Tests\Feature;

use App\Models\CatalogAsset;
use App\Models\CatalogDsp;
use App\Models\CatalogGenre;
use App\Models\CatalogRelease;
use App\Models\CatalogSubmission;
use App\Models\User;
use App\Services\Catalog\CatalogExportService;
use App\Services\Catalog\CatalogMetadataSheet;
use App\Services\Catalog\CatalogTimezoneChoices;
use Database\Seeders\CatalogDspSeeder;
use Database\Seeders\CatalogMasterDataSeeder;
use Database\Seeders\CatalogTerritorySeeder;
use Database\Seeders\CatalogTimezoneSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use OpenSpout\Reader\XLSX\Reader;
use Tests\Support\CatalogAudio;
use Tests\TestCase;
use ZipArchive;

class CatalogApiTest extends TestCase
{
    use RefreshDatabase;

    private User $artist;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CatalogMasterDataSeeder::class);
        // Fixtures use tiny images; the real 3000 px minimum has its own focused tests below.
        config()->set('catalog.min_artwork_px', 10);
        Storage::fake('catalog');
        config()->set('catalog.disk', 'catalog');
        $this->artist = User::factory()->create(['is_plesconnect_user' => true, 'is_organizer' => false, 'is_active' => true, 'role' => 'REGISTERED_USER']);
        $this->admin = User::factory()->create(['role' => 'SUPER_ADMIN', 'is_active' => true]);
    }

    public function test_catalog_requires_active_plesconnect_identity_but_not_organizer_status(): void
    {
        $this->getJson('/api/catalog/releases')->assertUnauthorized();
        $buyer = User::factory()->create(['is_plesconnect_user' => false]);
        $this->actingAs($buyer, 'api')->getJson('/api/catalog/releases')->assertForbidden();
        $this->actingAs($this->artist, 'api')->getJson('/api/catalog/options')->assertOk();
        $this->assertFalse($this->artist->is_organizer);
        $this->artist->update(['is_active' => false]);
        $this->getJson('/api/catalog/releases')->assertForbidden();
    }

    public function test_minimal_drafts_allow_incomplete_metadata_but_submission_does_not(): void
    {
        $id = $this->draft()['id'];
        $this->postJson("/api/catalog/releases/$id/submit")->assertUnprocessable()->assertJsonValidationErrors(['metadata.artists'])->assertJsonMissingValidationErrors(['metadata.stores']);
        $this->assertDatabaseCount('catalog_submissions', 0);
        $this->getJson("/api/catalog/releases/$id")->assertJsonPath('data.status', 'draft');
    }

    public function test_an_empty_draft_retains_all_metadata_after_save_and_reopening(): void
    {
        $id = $this->draft()['id'];
        $metadata = $this->metadata();
        $metadata['primary_genre'] = 'pop';
        $metadata['language'] = 'id';
        $metadata['tracks'][0]['language'] = 'id';
        $metadata['label'] = 'Ples Music';
        $metadata['upc'] = '0123456789012';

        $this->patchJson("/api/catalog/releases/$id", ['title' => 'Filled draft', 'metadata' => $metadata])
            ->assertOk()->assertJsonPath('data.title', 'Filled draft')->assertJsonPath('data.metadata', $metadata);
        $this->assertJsonStringEqualsJsonString(json_encode($metadata), json_encode(CatalogRelease::findOrFail($id)->metadata));
        $this->assertJsonStringEqualsJsonString(json_encode($metadata), json_encode($this->getJson("/api/catalog/releases/$id")->assertOk()->json('data.metadata')));
    }

    public function test_drafts_reject_unknown_metadata_and_protected_attributes(): void
    {
        $this->actingAs($this->artist, 'api')->postJson('/api/catalog/releases', [
            'type' => 'music', 'title' => 'Release', 'status' => 'live',
        ])->assertUnprocessable();
        $this->postJson('/api/catalog/releases', [
            'type' => 'music', 'title' => 'Release', 'metadata' => ['provider_secret' => 'hidden'],
        ])->assertUnprocessable();
        $id = $this->draft()['id'];
        $this->patchJson("/api/catalog/releases/$id", ['type' => 'music_video'])->assertUnprocessable();
    }

    public function test_ownership_is_enforced_for_list_read_update_submit_history_and_assets(): void
    {
        $release = $this->completeDraft();
        $id = $release['id'];
        $asset = $release['assets'][0]['id'];
        $this->postJson("/api/catalog/releases/$id/submit")->assertOk();
        $other = User::factory()->create(['is_plesconnect_user' => true, 'is_active' => true]);
        $this->actingAs($other, 'api')->getJson('/api/catalog/releases')->assertJsonPath('meta.total', 0);
        $this->getJson("/api/catalog/releases/$id")->assertNotFound();
        $this->patchJson("/api/catalog/releases/$id", ['title' => 'Stolen'])->assertNotFound();
        $this->postJson("/api/catalog/releases/$id/submit")->assertNotFound();
        $this->getJson("/api/catalog/releases/$id/submissions/1")->assertNotFound();
        $this->getJson("/api/catalog/releases/$id/assets/$asset")->assertNotFound();
        $this->deleteJson("/api/catalog/releases/$id/assets/$asset")->assertNotFound();
        $this->postJson("/api/catalog/releases/$id/assets", ['kind' => 'artwork', 'file' => UploadedFile::fake()->image('cover.png', 10, 10)])->assertNotFound();
        $this->deleteJson("/api/catalog/releases/$id")->assertNotFound();
    }

    public function test_music_submission_requires_files_and_locks_all_draft_mutations(): void
    {
        $metadata = $this->metadata();
        $id = $this->draft($metadata)['id'];
        $this->postJson("/api/catalog/releases/$id/submit")->assertUnprocessable()->assertJsonValidationErrors(['assets.artwork', 'metadata.tracks.0.audio']);
        $this->uploadMusic($id, $metadata['tracks'][0]['id']);
        $response = $this->postJson("/api/catalog/releases/$id/submit")->assertOk()
            ->assertJsonPath('data.version', 1)->assertJsonPath('data.status', 'waiting_for_review')->assertJsonPath('data.editable', false);
        $asset = $response->json('data.assets.0.id');
        $this->postJson("/api/catalog/releases/$id/submit")->assertConflict();
        $this->patchJson("/api/catalog/releases/$id", ['title' => 'Changed'])->assertConflict();
        $this->deleteJson("/api/catalog/releases/$id/assets/$asset")->assertConflict();
        $this->postJson("/api/catalog/releases/$id/assets", ['kind' => 'artwork', 'file' => UploadedFile::fake()->image('new.png', 10, 10)])->assertConflict();
        $this->deleteJson("/api/catalog/releases/$id")->assertConflict();
        $this->assertDatabaseCount('catalog_submissions', 1);
    }

    public function test_corrections_preserve_original_submission_and_assets(): void
    {
        $release = $this->completeDraft();
        $id = $release['id'];
        $oldArtwork = collect($release['assets'])->firstWhere('kind', 'artwork')['id'];
        $this->postJson("/api/catalog/releases/$id/submit")->assertOk();
        $this->actingAs($this->admin, 'api')->postJson("/api/admin/catalog/releases/$id/status", [
            'status' => 'changes_requested', 'version' => 1, 'message' => 'Please correct the title.',
            'fields' => [['field' => 'title', 'message' => 'Match the artwork.']],
        ])->assertOk();
        $this->actingAs($this->artist, 'api')->patchJson("/api/catalog/releases/$id", ['title' => 'Corrected'])->assertOk();
        $this->postJson("/api/catalog/releases/$id/assets", ['kind' => 'artwork', 'file' => UploadedFile::fake()->image('replacement.png', 12, 12)])->assertCreated();
        $this->postJson("/api/catalog/releases/$id/submit")->assertOk()->assertJsonPath('data.version', 2);
        $this->getJson("/api/catalog/releases/$id/submissions/1")->assertOk()->assertJsonPath('data.snapshot.title', 'My release')
            ->assertJsonFragment(['id' => $oldArtwork]);
        $this->getJson("/api/catalog/releases/$id/submissions/2")->assertJsonPath('data.snapshot.title', 'Corrected');
        $this->get("/api/catalog/releases/$id/assets/$oldArtwork")->assertOk();
        $this->actingAs($this->admin, 'api')->postJson("/api/admin/catalog/releases/$id/status", ['status' => 'under_review', 'version' => 1])->assertConflict();
    }

    public function test_only_admins_can_review_and_internal_fields_never_leak_to_customers(): void
    {
        $id = $this->completeDraft()['id'];
        $this->postJson("/api/catalog/releases/$id/submit")->assertOk();
        $this->getJson('/api/admin/catalog/releases')->assertForbidden();
        $this->postJson("/api/admin/catalog/releases/$id/status", ['status' => 'approved', 'version' => 1])->assertForbidden();
        $this->approve($id);
        $this->putJson("/api/admin/catalog/releases/$id/distribution", $this->distributionData())->assertOk();
        $this->postJson("/api/admin/catalog/releases/$id/notes", ['message' => 'PRIVATE-ONERPM-NOTE'])->assertOk();
        $this->patchJson("/api/admin/catalog/releases/$id/assignment", ['assigned_admin_id' => $this->admin->id])->assertOk();
        $this->getJson("/api/admin/catalog/releases/$id")->assertJsonPath('data.distribution.provider', 'onerpm');
        $this->getJson("/api/admin/catalog/releases/$id")->assertJsonPath('data.assignee.name', $this->admin->name);
        $this->getJson("/api/admin/catalog/releases/$id")->assertJsonPath('data.owner.id', $this->artist->id)->assertJsonPath('data.owner.email', $this->artist->email);
        foreach (["/api/catalog/releases/$id", '/api/catalog/releases', "/api/catalog/releases/$id/submissions/1"] as $url) {
            $response = $this->actingAs($this->artist, 'api')->getJson($url)->assertOk();
            $this->assertStringNotContainsString('onerpm', $response->getContent());
            $this->assertStringNotContainsString('PRIVATE-ONERPM-NOTE', $response->getContent());
            $this->assertStringNotContainsString('assigned_admin_id', $response->getContent());
            $this->assertStringNotContainsString('"disk"', $response->getContent());
            $this->assertStringNotContainsString('"path"', $response->getContent());
        }
        $this->getJson('/api/catalog/releases?assigned_admin_id='.$this->admin->id)->assertUnprocessable();
    }

    public function test_distribution_flow_tracks_partial_availability_and_rejects_invalid_transitions(): void
    {
        $metadata = $this->metadata();
        $metadata['stores'] = ['spotify', 'apple_music'];
        $id = $this->completeDraft($metadata)['id'];
        $this->postJson("/api/catalog/releases/$id/submit")->assertOk();
        $this->actingAs($this->admin, 'api')->postJson("/api/admin/catalog/releases/$id/status", ['status' => 'live', 'version' => 1])->assertConflict();
        $this->approve($id);
        $this->postJson("/api/admin/catalog/releases/$id/status", ['status' => 'processing_distribution', 'version' => 1])->assertUnprocessable();
        $this->putJson("/api/admin/catalog/releases/$id/distribution", $this->distributionData())->assertOk();
        $this->postJson("/api/admin/catalog/releases/$id/status", ['status' => 'processing_distribution', 'version' => 1])->assertOk();
        $this->putJson("/api/admin/catalog/releases/$id/stores/spotify", ['version' => 1, 'status' => 'live', 'url' => 'https://open.spotify.com/album/example'])->assertOk();
        $this->postJson("/api/admin/catalog/releases/$id/status", ['status' => 'live', 'version' => 1])->assertUnprocessable();
        $this->putJson("/api/admin/catalog/releases/$id/stores/apple_music", ['version' => 1, 'status' => 'live', 'url' => 'https://music.apple.com/album/example'])->assertOk();
        $this->postJson("/api/admin/catalog/releases/$id/status", ['status' => 'scheduled', 'version' => 1])->assertOk();
        $this->postJson("/api/admin/catalog/releases/$id/status", ['status' => 'live', 'version' => 1])->assertOk();
        // Dropping one store keeps the release live on the rest; a failure or losing the last store does not.
        $this->putJson("/api/admin/catalog/releases/$id/stores/spotify", ['version' => 1, 'status' => 'removed'])->assertOk()->assertJsonPath('data.status', 'live');
        $this->putJson("/api/admin/catalog/releases/$id/stores/apple_music", ['version' => 1, 'status' => 'removed'])->assertOk()->assertJsonPath('data.status', 'processing_distribution');
        $this->postJson("/api/admin/catalog/releases/$id/status", ['status' => 'live', 'version' => 1])->assertUnprocessable();

        $this->putJson("/api/admin/catalog/releases/$id/stores/apple_music", ['version' => 1, 'status' => 'failed'])->assertOk();
        $this->postJson("/api/admin/catalog/releases/$id/stores/live", ['version' => 1])->assertOk();
        $this->assertDatabaseHas('catalog_store_deliveries', ['release_id' => $id, 'store' => 'spotify', 'status' => 'removed']);
        $this->assertDatabaseHas('catalog_store_deliveries', ['release_id' => $id, 'store' => 'apple_music', 'status' => 'failed']);
        $this->putJson("/api/admin/catalog/releases/$id/stores/apple_music", ['version' => 1, 'status' => 'pending'])->assertOk();
        $this->postJson("/api/admin/catalog/releases/$id/stores/live", ['version' => 1])->assertOk();
        $this->assertDatabaseHas('catalog_store_deliveries', ['release_id' => $id, 'store' => 'apple_music', 'status' => 'live']);
        $this->postJson("/api/admin/catalog/releases/$id/status", ['status' => 'live', 'version' => 1])->assertOk();
        $this->postJson("/api/admin/catalog/releases/$id/stores/live", ['version' => 2])->assertConflict();
    }

    public function test_music_video_has_its_own_metadata_assets_and_destinations(): void
    {
        $metadata = $this->metadata();
        unset($metadata['tracks'], $metadata['release_type']);
        $metadata += ['origin' => 'original', 'publishing' => 'none', 'contains_samples' => false, 'is_remix' => false, 'explicit' => 'no', 'instrumental' => false, 'ai_usage' => 'human_no_ai', 'contributors' => [['name' => 'Writer', 'role' => 'songwriter', 'legal_name' => 'Writer Legal Name']]];
        $metadata['stores'] = ['apple_music_video'];
        $id = $this->draft($metadata, 'music_video')['id'];
        $this->postJson("/api/catalog/releases/$id/submit")->assertUnprocessable()->assertJsonValidationErrors(['assets.video']);
        $this->postJson("/api/catalog/releases/$id/assets", [
            'kind' => 'video', 'file' => UploadedFile::fake()->create('music.mp4', 100, 'video/mp4'),
        ])->assertCreated();
        $this->postJson("/api/catalog/releases/$id/submit")->assertOk();
        $metadata['stores'] = ['spotify'];
        $this->actingAs($this->artist, 'api')->postJson('/api/catalog/releases', ['type' => 'music_video', 'title' => 'Wrong store', 'metadata' => $metadata])->assertUnprocessable();
    }

    public function test_uploads_reject_wrong_content_size_dimensions_and_track_ownership(): void
    {
        $metadata = $this->metadata();
        $id = $this->draft($metadata)['id'];
        $disguised = UploadedFile::fake()->createWithContent('fake.wav', '<?php echo "bad";');
        $this->postJson("/api/catalog/releases/$id/assets", [
            'kind' => 'audio', 'track_id' => $metadata['tracks'][0]['id'],
            'file' => new UploadedFile($disguised->getPathname(), 'fake.wav', 'audio/wav', null, true),
        ])->assertUnprocessable();
        $this->postJson("/api/catalog/releases/$id/assets", ['kind' => 'artwork', 'file' => UploadedFile::fake()->image('rectangle.png', 10, 5)])->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->postJson("/api/catalog/releases/$id/assets", ['kind' => 'audio', 'track_id' => (string) Str::uuid(), 'file' => $this->audio()])->assertUnprocessable();
        config()->set('catalog.max_audio_kb', 1);
        $this->postJson("/api/catalog/releases/$id/assets", ['kind' => 'audio', 'track_id' => $metadata['tracks'][0]['id'], 'file' => UploadedFile::fake()->create('large.wav', 2, 'audio/wav')])->assertUnprocessable();
        $this->assertCount(0, Storage::disk('catalog')->allFiles());
    }

    public function test_artwork_below_the_configured_minimum_is_rejected_and_the_minimum_is_exposed(): void
    {
        $this->assertSame(3000, (require config_path('catalog.php'))['min_artwork_px']);
        config()->set('catalog.min_artwork_px', 50);
        $id = $this->draft()['id'];
        $this->postJson("/api/catalog/releases/$id/assets", ['kind' => 'artwork', 'file' => UploadedFile::fake()->image('small.png', 49, 49)])
            ->assertUnprocessable()->assertJsonValidationErrors('file')->assertJsonPath('errors.file.0', 'The cover must be square and at least 50 × 50 pixels.');
        $this->postJson("/api/catalog/releases/$id/assets", ['kind' => 'artwork', 'file' => UploadedFile::fake()->image('wide.png', 60, 50)])->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->assertCount(0, Storage::disk('catalog')->allFiles());
        $this->postJson("/api/catalog/releases/$id/assets", ['kind' => 'artwork', 'file' => UploadedFile::fake()->image('ok.png', 50, 50)])->assertCreated()
            ->assertJsonPath('data.assets.0.technical', ['width' => 50, 'height' => 50]);
        $this->getJson('/api/catalog/options')->assertJsonPath('data.uploads.artwork.square', true)->assertJsonPath('data.uploads.artwork.min_pixels', 50);
    }

    public function test_submit_rejects_a_current_cover_below_the_minimum_even_when_its_size_was_never_stored(): void
    {
        $id = $this->completeDraft()['id'];
        config()->set('catalog.min_artwork_px', 50);
        $errors = $this->postJson("/api/catalog/releases/$id/submit")->assertUnprocessable()->json('errors');
        $this->assertSame('The cover must be at least 50 × 50 pixels. Upload a larger image.', $errors['assets.artwork'][0]);
        CatalogAsset::where('release_id', $id)->where('kind', 'artwork')->update(['technical' => null]);
        $this->postJson("/api/catalog/releases/$id/submit")->assertUnprocessable()->assertJsonValidationErrors(['assets.artwork']);
        $this->assertDatabaseCount('catalog_submissions', 0);
        config()->set('catalog.min_artwork_px', 10);
        $this->postJson("/api/catalog/releases/$id/submit")->assertOk();
    }

    public function test_admin_exports_the_requested_snapshot_with_original_files(): void
    {
        $release = $this->completeDraft();
        $id = $release['id'];
        $this->postJson("/api/catalog/releases/$id/submit")->assertOk();
        $this->getJson("/api/admin/catalog/releases/$id/submissions/1/export")->assertForbidden();
        $response = $this->actingAs($this->admin, 'api')->get("/api/admin/catalog/releases/$id/submissions/1/export")->assertOk();
        $path = $response->baseResponse->getFile()->getPathname();
        try {
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($path));
            $snapshot = json_decode($zip->getFromName('metadata.json'), true);
            $this->assertSame(1, $snapshot['version']);
            $this->assertSame('My release', $snapshot['title']);
            $csv = $zip->getFromName('metadata.csv');
            foreach (['metadata.tracks.0.origin', 'metadata.tracks.0.publishing', 'metadata.tracks.0.contributors.0.legal_name', 'technical.sample_rate'] as $field) {
                $this->assertStringContainsString($field, $csv);
            }
            $this->assertNotFalse($zip->getFromName('metadata.xlsx'));
            $this->assertStringContainsString('Audio technical headers', $zip->getFromName('README.txt'));
            foreach ($snapshot['assets'] as $asset) {
                $contents = $zip->getFromName('assets/'.$asset['id'].'-'.$asset['original_name']);
                $this->assertSame($asset['sha256'], hash('sha256', $contents));
            }
            $zip->close();
        } finally {
            @unlink($path);
        }
        $this->assertDatabaseHas('catalog_activities', ['release_id' => $id, 'action' => 'exported', 'internal' => true]);
    }

    public function test_change_requests_do_not_unlock_submitted_releases_without_admin_review(): void
    {
        $id = $this->completeDraft()['id'];
        $this->postJson("/api/catalog/releases/$id/submit")->assertOk();
        $this->postJson("/api/catalog/releases/$id/change-requests", ['message' => 'Please let me fix the spelling.'])->assertOk()->assertJsonPath('data.editable', false)->assertJsonPath('data.has_change_request', true);
        $this->patchJson("/api/catalog/releases/$id", ['title' => 'Changed'])->assertConflict();
        $this->assertDatabaseHas('catalog_activities', ['release_id' => $id, 'action' => 'change_requested']);
        $this->postJson("/api/catalog/releases/$id/change-requests", ['message' => 'Duplicate'])->assertConflict();
        $this->actingAs($this->admin, 'api')->getJson('/api/admin/catalog/releases?has_change_request=1')->assertOk()->assertJsonPath('meta.total', 1);
        $this->postJson("/api/admin/catalog/releases/$id/status", ['version' => 1, 'status' => 'under_review'])->assertConflict();
        $this->postJson("/api/admin/catalog/releases/$id/status", ['version' => 1, 'status' => 'changes_requested', 'message' => 'Please make your correction.'])->assertOk()->assertJsonPath('data.has_change_request', false);
    }

    public function test_review_reasons_assignment_and_version_are_validated(): void
    {
        $id = $this->completeDraft()['id'];
        $this->postJson("/api/catalog/releases/$id/submit")->assertOk();
        $this->actingAs($this->admin, 'api')->postJson("/api/admin/catalog/releases/$id/status", ['status' => 'rejected', 'version' => 1])->assertUnprocessable();
        $this->postJson("/api/admin/catalog/releases/$id/status", ['status' => 'changes_requested', 'version' => 1])->assertUnprocessable();
        $this->patchJson("/api/admin/catalog/releases/$id/assignment", ['assigned_admin_id' => $this->artist->id])->assertUnprocessable();
        $this->postJson("/api/admin/catalog/releases/$id/status", ['status' => 'under_review'])->assertUnprocessable();
        $this->admin->update(['is_active' => false]);
        $this->getJson('/api/admin/catalog/releases')->assertForbidden();
    }

    public function test_a_pending_change_request_blocks_a_new_distribution_record(): void
    {
        $id = $this->completeDraft()['id'];
        $this->postJson("/api/catalog/releases/$id/submit")->assertOk();
        $this->approve($id);
        $this->actingAs($this->artist, 'api')->postJson("/api/catalog/releases/$id/change-requests", ['message' => 'The master needs replacing.'])->assertOk();
        $this->actingAs($this->admin, 'api')->putJson("/api/admin/catalog/releases/$id/distribution", $this->distributionData())->assertConflict();
        $this->getJson("/api/admin/catalog/releases/$id")->assertJsonPath('data.distribution', null);
    }

    public function test_draft_deletion_cleans_up_private_assets(): void
    {
        $id = $this->completeDraft()['id'];
        $this->assertCount(2, Storage::disk('catalog')->allFiles());
        $this->deleteJson("/api/catalog/releases/$id")->assertOk();
        $this->assertDatabaseMissing('catalog_releases', ['id' => $id]);
        $this->assertCount(0, Storage::disk('catalog')->allFiles());
    }

    private function draft(array $metadata = [], string $type = 'music'): array
    {
        return $this->actingAs($this->artist, 'api')->postJson('/api/catalog/releases', [
            'type' => $type, 'title' => 'My release', 'metadata' => $metadata,
        ])->assertCreated()->json('data');
    }

    public function test_master_data_lookups_return_active_entries_with_stable_codes(): void
    {
        $this->actingAs($this->artist, 'api')->getJson('/api/catalog/genres')->assertOk()->assertJsonFragment(['code' => 'pop', 'name' => 'Pop', 'is_active' => true, 'sort_order' => 0]);
        $this->getJson('/api/catalog/languages')->assertOk()->assertJsonFragment(['code' => 'id', 'name' => 'Indonesian', 'is_active' => true, 'sort_order' => 0]);
        $this->getJson('/api/catalog/options')->assertOk()->assertJsonStructure(['data' => ['genres', 'languages']]);
        $this->getJson('/api/catalog/releases')->assertOk();
        $this->actingAs($this->admin, 'api')->patchJson('/api/admin/catalog/genres/pop', ['is_active' => false])->assertOk();
        $this->getJson('/api/admin/catalog/genres')->assertOk()->assertJsonFragment(['code' => 'pop', 'name' => 'Pop', 'is_active' => false, 'sort_order' => 0]);
        $this->actingAs($this->artist, 'api')->getJson('/api/catalog/genres')->assertOk()->assertJsonMissing(['code' => 'pop']);
    }

    public function test_catalog_genres_and_languages_are_validated_and_legacy_names_normalized(): void
    {
        $metadata = $this->metadata();
        $draft = $this->draft($metadata);
        $this->assertSame('pop', $draft['metadata']['primary_genre']);
        $this->assertSame('id', $draft['metadata']['language']);
        $this->assertSame('id', $draft['metadata']['tracks'][0]['language']);
        $metadata['secondary_genre'] = 'unrecognized';
        $metadata['tracks'][0]['language'] = 'unknown';
        $this->patchJson('/api/catalog/releases/'.$draft['id'], ['metadata' => $metadata])->assertUnprocessable()
            ->assertJsonValidationErrors(['metadata.secondary_genre', 'metadata.tracks.0.language']);
        $this->actingAs($this->admin, 'api')->patchJson('/api/admin/catalog/genres/pop', ['is_active' => false])->assertOk();
        $this->actingAs($this->artist, 'api')->postJson('/api/catalog/releases', ['type' => 'music', 'title' => 'Inactive', 'metadata' => ['primary_genre' => 'pop']])->assertUnprocessable()->assertJsonValidationErrors(['metadata.primary_genre']);
    }

    public function test_deactivation_is_rechecked_when_a_saved_draft_is_submitted(): void
    {
        $id = $this->completeDraft()['id'];
        $this->actingAs($this->admin, 'api')->patchJson('/api/admin/catalog/languages/id', ['is_active' => false])->assertOk();
        $this->actingAs($this->artist, 'api')->postJson("/api/catalog/releases/$id/submit")->assertUnprocessable()
            ->assertJsonValidationErrors(['metadata.language', 'metadata.tracks.0.language']);
        $this->assertDatabaseCount('catalog_submissions', 0);
    }

    public function test_master_data_changes_do_not_rewrite_submitted_labels(): void
    {
        $id = $this->completeDraft()['id'];
        $this->postJson("/api/catalog/releases/$id/submit")->assertOk();
        $this->actingAs($this->admin, 'api')->patchJson('/api/admin/catalog/genres/pop', ['name' => 'Popular Music'])->assertOk();
        $this->actingAs($this->artist, 'api')->getJson("/api/catalog/releases/$id/submissions/1")->assertOk()
            ->assertJsonFragment(['field' => 'metadata.primary_genre', 'code' => 'pop', 'name' => 'Pop']);
    }

    public function test_catalog_master_codes_are_generated_from_names_and_remain_permanent(): void
    {
        foreach (['genres', 'languages', 'labels', 'dsps'] as $type) {
            $extra = $type === 'dsps' ? ['supported_types' => ['music']] : [];
            $this->actingAs($this->admin, 'api')->postJson('/api/admin/catalog/'.$type, ['name' => 'Café Indie'] + $extra)
                ->assertCreated()->assertJsonPath('data.code', 'cafe_indie');
            $this->assertDatabaseHas('catalog_'.$type, ['code' => 'cafe_indie', 'name' => 'Café Indie']);
            $this->patchJson('/api/admin/catalog/'.$type.'/cafe_indie', ['name' => 'Indie Updated'])
                ->assertOk()->assertJsonPath('data.code', 'cafe_indie');
        }
    }

    public function test_generated_codes_handle_collisions_numbers_and_long_names(): void
    {
        foreach ([['R&B', 'rb'], ['RB', 'rb_2'], ['123 Music', 'entry_123_music'], [str_repeat('a', 100), str_repeat('a', 40)], [str_repeat('a', 99).'b', str_repeat('a', 38).'_2'], ['音楽', 'entry']] as [$name, $code]) {
            $this->actingAs($this->admin, 'api')->postJson('/api/admin/catalog/genres', ['name' => $name])
                ->assertCreated()->assertJsonPath('data.code', $code);
            $this->assertDatabaseHas('catalog_genres', ['code' => $code, 'name' => $name]);
        }
        $this->postJson('/api/admin/catalog/genres', ['name' => 'RB'])->assertUnprocessable()->assertJsonValidationErrors('name');
    }

    public function test_admin_master_choices_keep_canonical_territory_and_timezone_codes(): void
    {
        $this->actingAs($this->admin, 'api')->getJson('/api/admin/catalog/territories')->assertOk()
            ->assertJsonFragment(['code' => 'ANZ', 'name' => 'Australia/New Zealand'])->assertJsonCount(11, 'code_options');
        $zones = $this->getJson('/api/admin/catalog/timezones')->assertOk()->json('code_options');
        $this->assertContains(['code' => 'Asia/Jakarta', 'name' => 'Asia/Jakarta'], $zones);
        $this->postJson('/api/admin/catalog/territories', ['name' => 'Oceania'])->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->postJson('/api/admin/catalog/timezones', ['name' => 'Asia/Jakarta'])->assertUnprocessable()->assertJsonValidationErrors('code');
    }

    public function test_master_data_management_requires_admin_and_preserves_codes_and_seed_overrides(): void
    {
        $this->actingAs($this->artist, 'api')->getJson('/api/admin/catalog/languages')->assertForbidden();
        $this->postJson('/api/admin/catalog/genres', ['code' => 'test', 'name' => 'Test'])->assertForbidden();
        $this->actingAs($this->admin, 'api')->postJson('/api/admin/catalog/genres', ['code' => 'shoegaze', 'name' => 'Shoegaze', 'sort_order' => 1])->assertCreated();
        $this->postJson('/api/admin/catalog/genres', ['code' => 'shoegaze', 'name' => 'Another name'])->assertUnprocessable();
        $this->postJson('/api/admin/catalog/genres', ['code' => 'duplicate', 'name' => 'SHOEGAZE'])->assertUnprocessable();
        $this->patchJson('/api/admin/catalog/genres/shoegaze', ['code' => 'other'])->assertUnprocessable();
        $this->patchJson('/api/admin/catalog/languages/missing', ['name' => 'Missing'])->assertNotFound();
        $this->patchJson('/api/admin/catalog/genres/pop', ['is_active' => false, 'name' => 'Popular Music'])->assertOk();
        $genres = CatalogGenre::count();
        $this->seed(CatalogMasterDataSeeder::class);
        $this->assertDatabaseHas('catalog_genres', ['code' => 'pop', 'name' => 'Popular Music', 'is_active' => false]);
        $this->assertDatabaseCount('catalog_genres', $genres);
    }

    public function test_admin_can_add_dsps_and_options_immediately_use_database_destinations(): void
    {
        $payload = ['code' => 'new_dsp', 'name' => 'New DSP', 'supported_types' => ['music', 'music_video']];
        $this->actingAs($this->artist, 'api')->postJson('/api/admin/catalog/dsps', $payload)->assertForbidden();
        $this->getJson('/api/admin/catalog/dsps')->assertForbidden();
        $this->actingAs($this->admin, 'api')->postJson('/api/admin/catalog/dsps', $payload)->assertCreated()->assertJsonPath('data.supported_types', ['music', 'music_video']);
        $this->postJson('/api/admin/catalog/dsps', $payload)->assertUnprocessable();
        $this->patchJson('/api/admin/catalog/dsps/new_dsp', ['code' => 'changed'])->assertUnprocessable();
        foreach ([[], ['podcast'], ['music', 'music']] as $types) {
            $this->patchJson('/api/admin/catalog/dsps/new_dsp', ['supported_types' => $types])->assertUnprocessable();
        }
        $this->actingAs($this->artist, 'api')->getJson('/api/catalog/dsps')->assertOk()->assertJsonCount(44, 'data')->assertJsonFragment(['code' => 'new_dsp']);
        $options = $this->getJson('/api/catalog/options')->assertOk()->json('data');
        $this->assertContains('new_dsp', $options['music_stores']);
        $this->assertContains('new_dsp', $options['video_stores']);
        $this->draft(['stores' => ['new_dsp']]);
        $this->draft(['stores' => ['new_dsp']], 'music_video');
        foreach (['unknown', 'Spotify', 'apple_music_video'] as $code) {
            $this->postJson('/api/catalog/releases', ['type' => 'music', 'title' => 'Invalid DSP', 'metadata' => ['stores' => [$code]]])->assertUnprocessable()->assertJsonValidationErrors(['metadata.stores.0']);
        }
    }

    public function test_inactive_dsps_are_hidden_and_rejected_and_reseed_preserves_admin_changes(): void
    {
        $id = $this->completeDraft()['id'];
        $this->actingAs($this->admin, 'api')->patchJson('/api/admin/catalog/dsps/spotify', ['name' => 'Spotify custom', 'is_active' => false])->assertOk();
        $this->seed(CatalogDspSeeder::class);
        $this->assertDatabaseCount('catalog_dsps', 43);
        $this->assertDatabaseHas('catalog_dsps', ['code' => 'spotify', 'name' => 'Spotify custom', 'is_active' => false]);
        $this->getJson('/api/admin/catalog/dsps')->assertOk()->assertJsonFragment(['code' => 'spotify']);
        $this->actingAs($this->artist, 'api')->getJson('/api/catalog/dsps')->assertOk()->assertJsonMissing(['code' => 'spotify']);
        $this->assertNotContains('spotify', $this->getJson('/api/catalog/options')->json('data.music_stores'));
        // Draft saves tolerate a value that is already saved; choosing it anew, or submitting, does not.
        $this->patchJson("/api/catalog/releases/$id", ['metadata' => ['stores' => ['spotify']]])->assertOk();
        $this->actingAs($this->admin, 'api')->patchJson('/api/admin/catalog/dsps/deezer', ['is_active' => false])->assertOk();
        $this->actingAs($this->artist, 'api')->patchJson("/api/catalog/releases/$id", ['metadata' => ['stores' => ['deezer']]])->assertUnprocessable()->assertJsonValidationErrors(['metadata.stores.0']);
        $this->postJson("/api/catalog/releases/$id/submit")->assertUnprocessable()->assertJsonValidationErrors(['metadata.stores.0']);
    }

    public function test_dsp_supported_type_changes_are_rechecked_at_submission(): void
    {
        $id = $this->completeDraft()['id'];
        $this->actingAs($this->admin, 'api')->patchJson('/api/admin/catalog/dsps/spotify', ['supported_types' => ['music_video']])->assertOk();
        $this->actingAs($this->artist, 'api')->postJson("/api/catalog/releases/$id/submit")->assertUnprocessable()->assertJsonValidationErrors(['metadata.stores.0']);
        $this->assertDatabaseCount('catalog_submissions', 0);
    }

    public function test_submitted_dsp_labels_survive_admin_renames(): void
    {
        $id = $this->completeDraft()['id'];
        $this->postJson("/api/catalog/releases/$id/submit")->assertOk();
        $this->actingAs($this->admin, 'api')->patchJson('/api/admin/catalog/dsps/spotify', ['name' => 'Spotify renamed', 'is_active' => false])->assertOk();
        $this->actingAs($this->artist, 'api')->getJson("/api/catalog/releases/$id/submissions/1")->assertOk()
            ->assertJsonFragment(['field' => 'metadata.stores.0', 'code' => 'spotify', 'name' => 'Spotify']);
    }

    public function test_dsp_logos_can_be_uploaded_and_replaced_only_by_admins(): void
    {
        Storage::fake('public');
        $this->actingAs($this->artist, 'api')->postJson('/api/admin/catalog/dsps/spotify/logo', ['logo' => UploadedFile::fake()->image('logo.png')])->assertForbidden();
        $this->actingAs($this->admin, 'api')->postJson('/api/admin/catalog/dsps/spotify/logo', ['logo' => UploadedFile::fake()->create('logo.txt', 1, 'text/plain')])->assertUnprocessable();
        $this->postJson('/api/admin/catalog/dsps/spotify/logo', ['logo' => UploadedFile::fake()->image('logo.png')->size(2049)])->assertUnprocessable();
        $this->postJson('/api/admin/catalog/dsps/missing/logo', ['logo' => UploadedFile::fake()->image('logo.png')])->assertNotFound();
        $result = $this->postJson('/api/admin/catalog/dsps/spotify/logo', ['logo' => UploadedFile::fake()->image('logo.png')])->assertOk();
        $old = CatalogDsp::findOrFail('spotify')->logo_path;
        Storage::disk('public')->assertExists($old);
        $this->assertSame(Storage::disk('public')->url($old), $result->json('data.logo_url'));
        $this->postJson('/api/admin/catalog/dsps/spotify/logo', ['logo' => UploadedFile::fake()->image('replacement.png')])->assertOk();
        Storage::disk('public')->assertMissing($old);
        $new = CatalogDsp::findOrFail('spotify')->logo_path;
        Storage::disk('public')->assertExists($new);
        $this->actingAs($this->artist, 'api')->getJson('/api/catalog/dsps')->assertOk()->assertJsonFragment(['logo_url' => Storage::disk('public')->url($new)]);
    }

    public function test_labels_suggest_admin_curated_names_without_constraining_a_release(): void
    {
        $this->actingAs($this->admin, 'api')->postJson('/api/admin/catalog/labels', ['code' => 'ples_music', 'name' => 'Ples Music'])->assertCreated();
        $this->postJson('/api/admin/catalog/labels', ['code' => 'retired_imprint', 'name' => 'Retired Imprint', 'is_active' => false])->assertCreated();

        $this->actingAs($this->artist, 'api')->getJson('/api/catalog/options')->assertOk()
            ->assertJsonFragment(['code' => 'ples_music', 'name' => 'Ples Music', 'is_active' => true, 'sort_order' => 0])
            ->assertJsonMissing(['code' => 'retired_imprint']);
        $this->getJson('/api/catalog/labels')->assertOk()->assertJsonFragment(['code' => 'ples_music'])->assertJsonMissing(['code' => 'retired_imprint']);

        // The point of the list is suggestion, not restriction: an artist on their own imprint must
        // still be able to type a label nobody has registered, unlike a genre or a language.
        $id = $this->draft(['label' => 'My Own Imprint'])['id'];
        $this->getJson("/api/catalog/releases/$id")->assertOk()->assertJsonPath('data.metadata.label', 'My Own Imprint');
    }

    public function test_only_an_admin_curates_the_label_list(): void
    {
        $this->actingAs($this->artist, 'api')->postJson('/api/admin/catalog/labels', ['code' => 'sneaky', 'name' => 'Sneaky'])->assertForbidden();
        $this->assertDatabaseCount('catalog_labels', 0);
    }

    public function test_hidden_rights_fields_are_optional_on_save_and_on_submit(): void
    {
        $metadata = $this->metadata();
        foreach (['origin', 'publishing', 'contains_samples', 'is_remix'] as $key) {
            unset($metadata['tracks'][0][$key]);
        }
        $metadata['contributors'] = [['name' => 'Legacy Director', 'role' => 'director']];
        $id = $this->completeDraft($metadata)['id'];
        $this->patchJson("/api/catalog/releases/$id", ['metadata' => $metadata])->assertOk();
        $this->postJson("/api/catalog/releases/$id/submit")->assertOk()->assertJsonPath('data.metadata.contributors.0.role', 'director');
    }

    public function test_conditional_rights_and_credit_rules_only_block_submission(): void
    {
        $metadata = $this->metadata();
        $metadata['tracks'][0] = array_replace($metadata['tracks'][0], [
            'origin' => 'cover', 'publishing' => 'publisher', 'contains_samples' => true, 'is_remix' => true,
            'contributors' => [['name' => 'Stage Name', 'role' => 'composer'], ['name' => 'Player', 'role' => 'performer']],
        ]);
        $metadata['contributors'] = [['name' => 'Release Writer', 'role' => 'lyricist'], ['name' => 'Release Player', 'role' => 'performer']];
        $id = $this->completeDraft($metadata)['id'];
        $this->postJson("/api/catalog/releases/$id/submit")->assertUnprocessable()->assertJsonValidationErrors([
            'metadata.tracks.0.original_artist', 'metadata.tracks.0.original_title', 'metadata.tracks.0.cover_license_confirmed',
            'metadata.tracks.0.publisher_name', 'metadata.tracks.0.samples_cleared', 'metadata.tracks.0.contributors',
            'metadata.tracks.0.contributors.1.instrument', 'metadata.contributors.1.instrument',
        ])->assertJsonMissingValidationErrors(['metadata.tracks.0.contributors.0.legal_name', 'metadata.contributors.0.legal_name']);
        $metadata['tracks'][0] += ['original_artist' => 'Original Artist', 'original_title' => 'Original Song', 'cover_license_confirmed' => true, 'publisher_name' => 'Publisher', 'samples_cleared' => true];
        $metadata['tracks'][0]['contributors'][1]['instrument'] = 'guitar';
        $metadata['tracks'][0]['contributors'][] = ['name' => 'Remixer', 'role' => 'remixer'];
        $metadata['contributors'][1]['instrument'] = 'piano';
        $this->patchJson("/api/catalog/releases/$id", ['metadata' => $metadata])->assertOk();
        $this->postJson("/api/catalog/releases/$id/submit")->assertOk();
    }

    public function test_label_is_required_and_audio_specs_are_frozen_in_submission(): void
    {
        $metadata = $this->metadata();
        unset($metadata['label']);
        $id = $this->completeDraft($metadata)['id'];
        $this->postJson("/api/catalog/releases/$id/submit")->assertUnprocessable()->assertJsonValidationErrors(['metadata.label']);
        $this->assertDatabaseCount('catalog_submissions', 0);
        $this->patchJson("/api/catalog/releases/$id", ['metadata' => ['label' => 'Ples Music'] + $metadata])->assertOk();
        $this->postJson("/api/catalog/releases/$id/submit")->assertOk()->assertJsonPath('data.metadata.label', 'Ples Music');
        $snapshot = $this->getJson("/api/catalog/releases/$id/submissions/1")->json('data.snapshot');
        $audio = collect($snapshot['assets'])->firstWhere('kind', 'audio');
        $this->assertSame(44100, $audio['technical']['sample_rate']);
        $this->assertSame(16, $audio['technical']['bit_depth']);
        $this->assertSame('Ples Music', $snapshot['metadata']['label']);
        $this->assertSame(2, $snapshot['readiness_version']);
        $this->actingAs($this->admin, 'api')->getJson("/api/admin/catalog/releases/$id")->assertOk()->assertJsonMissing(['label_defaulted' => true]);
    }

    public function test_audio_threshold_failures_do_not_replace_current_audio(): void
    {
        $release = $this->completeDraft();
        $id = $release['id'];
        $original = collect($release['assets'])->firstWhere('kind', 'audio')['id'];
        foreach ([['rate' => 22050], ['bits' => 8], ['channels' => 1], ['seconds' => 0.5]] as $arguments) {
            $file = UploadedFile::fake()->createWithContent('bad.wav', CatalogAudio::wav(...$arguments));
            $this->postJson("/api/catalog/releases/$id/assets", ['kind' => 'audio', 'track_id' => $release['metadata']['tracks'][0]['id'], 'file' => $file])->assertUnprocessable()->assertJsonValidationErrors('file');
        }
        $this->assertDatabaseHas('catalog_assets', ['id' => $original, 'is_current' => true]);
        $this->assertDatabaseCount('catalog_assets', 2);
    }

    public function test_release_type_rules_and_legacy_audio_exception(): void
    {
        foreach ([['single', 1, 60, true], ['single', 4, 60, false], ['single', 1, 600, false], ['ep', 4, 60, true], ['ep', 1, 600, true], ['ep', 3, 60, false], ['ep', 4, 450, false], ['album', 7, 60, true], ['album', 1, 1800, true], ['single', 4, null, true]] as [$type, $count, $duration, $valid]) {
            $metadata = $this->metadata();
            $track = $metadata['tracks'][0];
            $metadata['release_type'] = $type;
            $metadata['tracks'] = [];
            for ($i = 0; $i < $count; $i++) {
                $metadata['tracks'][] = array_replace($track, ['id' => (string) Str::uuid()]);
            }
            $release = $this->completeDraft($metadata);
            $model = CatalogRelease::findOrFail($release['id']);
            $audio = $model->assets()->where('kind', 'audio')->first();
            $audio->update(['technical' => $duration === null ? null : array_replace($audio->technical, ['duration_seconds' => $duration])]);
            foreach (array_slice($metadata['tracks'], 1) as $extra) {
                $model->assets()->create(array_replace($audio->only(['kind', 'disk', 'path', 'original_name', 'mime_type', 'size', 'sha256', 'technical']), ['track_id' => $extra['id']]));
            }
            $response = $this->postJson('/api/catalog/releases/'.$release['id'].'/submit');
            if ($valid) {
                $response->assertOk();
            } else {
                $response->assertUnprocessable()->assertJsonValidationErrors('metadata.release_type');
                $this->assertStringContainsString("actual: {$count} tracks", $response->json('errors')['metadata.release_type'][0]);
            }
        }
    }

    public function test_artwork_colour_spaces_are_checked(): void
    {
        $id = $this->draft()['id'];
        foreach ([1, 3, 4] as $channels) {
            // Minimal JPEG SOF header with explicit component count.
            $components = '';
            for ($i = 1; $i <= $channels; $i++) {
                $components .= pack('CCC', $i, 0x11, 0);
            }
            $bytes = "\xff\xd8\xff\xc0".pack('nCnnC', 8 + 3 * $channels, 8, 10, 10, $channels).$components."\xff\xd9";
            $response = $this->postJson("/api/catalog/releases/$id/assets", ['kind' => 'artwork', 'file' => UploadedFile::fake()->createWithContent('cover.jpg', $bytes)]);
            if ($channels === 3) {
                $response->assertCreated();
            } else {
                $response->assertUnprocessable()->assertJsonValidationErrors('file');
                $this->assertStringContainsString($channels === 4 ? 'CMYK' : 'greyscale', $response->json('errors')['file'][0]);
            }
        }
        foreach ([0, 2, 3, 4, 6] as $colour) {
            $chunk = static fn ($type, $data) => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
            $channels = [0 => 1, 2 => 3, 3 => 1, 4 => 2, 6 => 4][$colour];
            $bytes = "\x89PNG\r\n\x1a\n".$chunk('IHDR', pack('NNCCCCC', 10, 10, 8, $colour, 0, 0, 0));
            if ($colour === 3) {
                $bytes .= $chunk('PLTE', "\0\0\0");
            }
            $bytes .= $chunk('IDAT', gzcompress(str_repeat("\0".str_repeat("\0", 10 * $channels), 10))).$chunk('IEND', '');
            $response = $this->postJson("/api/catalog/releases/$id/assets", ['kind' => 'artwork', 'file' => UploadedFile::fake()->createWithContent('cover.png', $bytes)]);
            in_array($colour, [2, 6]) ? $response->assertCreated() : $response->assertUnprocessable()->assertJsonValidationErrors('file');
        }
    }

    public function test_audio_backfill_keeps_failing_files_and_old_snapshots(): void
    {
        $release = $this->completeDraft();
        $id = $release['id'];
        $this->postJson("/api/catalog/releases/$id/submit")->assertOk();
        $submission = CatalogSubmission::where('release_id', $id)->firstOrFail();
        $old = $submission->snapshot;
        $audio = CatalogAsset::where('release_id', $id)->where('kind', 'audio')->firstOrFail();
        $audio->update(['technical' => null]);
        Storage::disk($audio->disk)->put($audio->path, CatalogAudio::wav(rate: 22050));
        $this->artisan('catalog:inspect-audio')->assertSuccessful();
        $this->assertSame(22050, $audio->fresh()->technical['sample_rate']);
        Storage::disk($audio->disk)->assertExists($audio->path);
        $this->assertSame($old, $submission->fresh()->snapshot);
        $this->artisan('catalog:inspect-audio')->assertSuccessful();
        $audio->refresh()->update(['technical' => null]);
        Storage::disk($audio->disk)->put($audio->path, 'unreadable');
        $this->artisan('catalog:inspect-audio')->assertSuccessful();
        $this->assertNull($audio->fresh()->technical);
        Storage::disk($audio->disk)->assertExists($audio->path);
    }

    public function test_readiness_options_are_exposed(): void
    {
        $options = $this->actingAs($this->artist, 'api')->getJson('/api/catalog/options')->assertOk()->json('data');
        foreach (['origins', 'publishing', 'artist_roles', 'contributor_roles', 'video_contributor_roles', 'instruments', 'contributor_role_groups', 'pricing_tiers', 'store_groups', 'release_type_rules'] as $key) {
            $this->assertArrayHasKey($key, $options);
        }
        $this->assertSame(config('catalog.audio.min_sample_rate'), $options['uploads']['audio']['min_sample_rate']);
        $this->assertSame(['human_no_ai', 'human_ai_assisted', 'human_partially_ai', 'fully_ai'], $options['ai_usage']);
        $this->assertSame(['no', 'yes'], $options['explicit']);
        $this->assertSame(['primary', 'performer', 'featuring', 'remixer'], $options['artist_roles']);
        $this->assertSame(['LOW', 'MID', 'HIGH', 'CUSTOM'], $options['pricing_tiers']);
        $this->assertCount(16, $options['contributor_roles']);
        $this->assertContains('musician', $options['contributor_roles']);
        $this->assertNotContains('remixer', $options['contributor_roles']);
        $this->assertContains('director', $options['video_contributor_roles']);
        $this->assertArrayNotHasKey('performer_instruments', $options);
        $this->assertSame(['code', 'name', 'is_active', 'sort_order'], array_keys($options['instruments'][0]));
    }

    public function test_flac_and_extensible_wav_uploads_store_technical_data(): void
    {
        $release = $this->draft($this->metadata());
        foreach ([['flac', CatalogAudio::flac(), 'flac'], ['wav', CatalogAudio::wav(extensible: true, oddChunk: true), 'pcm']] as [$extension, $bytes, $codec]) {
            $response = $this->postJson('/api/catalog/releases/'.$release['id'].'/assets', [
                'kind' => 'audio', 'track_id' => $release['metadata']['tracks'][0]['id'],
                'file' => UploadedFile::fake()->createWithContent('track.'.$extension, $bytes),
            ])->assertCreated();
            $audio = collect($response->json('data.assets'))->firstWhere('kind', 'audio');
            $this->assertSame($codec, $audio['technical']['codec']);
        }
    }

    public function test_old_exports_keep_their_snapshot_and_readme_after_backfill(): void
    {
        $release = $this->completeDraft();
        $id = $release['id'];
        $this->postJson("/api/catalog/releases/$id/submit")->assertOk();
        // Represent a snapshot saved before readiness was introduced.
        $submission = CatalogSubmission::where('release_id', $id)->firstOrFail();
        $snapshot = $submission->snapshot;
        unset($snapshot['readiness_version']);
        foreach ($snapshot['assets'] as &$asset) {
            unset($asset['technical']);
        }
        unset($asset);
        $submission->update(['snapshot' => $snapshot]);
        CatalogAsset::where('release_id', $id)->where('kind', 'audio')->update(['technical' => null]);
        $exporter = app(CatalogExportService::class);
        $entries = [];
        foreach ([false, true] as $backfill) {
            if ($backfill) {
                $this->artisan('catalog:inspect-audio')->assertSuccessful();
            }
            $path = $exporter->build($id, 1, $this->admin->id);
            try {
                $zip = new ZipArchive;
                $zip->open($path);
                $entries[] = [$zip->getFromName('metadata.json'), $zip->getFromName('metadata.csv'), $zip->getFromName('README.txt')];
                $zip->close();
            } finally {
                unlink($path);
            }
        }
        $this->assertSame($entries[0], $entries[1]);
        $this->assertStringContainsString('Confirm audio/video technical specifications', $entries[1][2]);
        $this->assertSame($snapshot, $submission->fresh()->snapshot);
    }

    public function test_video_rights_and_credits_are_validated_on_metadata_itself(): void
    {
        $metadata = $this->metadata();
        unset($metadata['release_type'], $metadata['tracks']);
        $metadata += ['explicit' => 'no', 'ai_usage' => 'human_no_ai', 'instrumental' => false, 'origin' => 'cover', 'publishing' => 'publisher', 'contains_samples' => true, 'is_remix' => true, 'contributors' => [['name' => 'Writer', 'role' => 'songwriter'], ['name' => 'Player', 'role' => 'performer']]];
        $metadata['stores'] = ['apple_music_video'];
        $id = $this->draft($metadata, 'music_video')['id'];
        $this->postJson("/api/catalog/releases/$id/submit")->assertUnprocessable()->assertJsonValidationErrors([
            'metadata.original_artist', 'metadata.original_title', 'metadata.cover_license_confirmed', 'metadata.publisher_name',
            'metadata.samples_cleared', 'metadata.contributors', 'metadata.contributors.0.legal_name', 'metadata.contributors.1.instrument',
        ]);
    }

    private function metadata(): array
    {
        return [
            'release_type' => 'single', 'artists' => [['name' => 'My Artist', 'role' => 'primary']],
            'primary_genre' => 'Pop', 'language' => 'Indonesian', 'label' => 'My Artist',
            'copyright_year' => 2026, 'copyright_owner' => 'My Artist', 'recording_year' => 2026, 'recording_owner' => 'My Artist',
            'release_date' => now()->addMonth()->format('Y-m-d'), 'territories' => ['WORLD'], 'stores' => ['spotify'], 'rights_confirmed' => true,
            'tracks' => [[
                'id' => (string) Str::uuid(), 'title' => 'My track', 'artists' => [['name' => 'My Artist', 'role' => 'primary']],
                'contributors' => [['name' => 'Writer Name', 'role' => 'songwriter', 'legal_name' => 'Writer Legal Name']],
                'origin' => 'original', 'publishing' => 'none', 'contains_samples' => false, 'is_remix' => false,
                'language' => 'Indonesian', 'explicit' => 'no', 'instrumental' => false, 'ai_usage' => 'human_no_ai',
            ]],
        ];
    }

    public function test_timezone_lookup_returns_the_onerpm_entries_and_validates_release_time(): void
    {
        $count = 37;
        $this->actingAs($this->artist, 'api')->getJson('/api/catalog/timezones')->assertOk()->assertJsonCount($count, 'data')
            ->assertJsonPath('data.0.code', 'Pacific/Kwajalein')->assertJsonFragment(['code' => 'Asia/Jakarta', 'name' => '(GMT +7:00) Bangkok, Hanoi, Jakarta']);
        $this->getJson('/api/catalog/options')->assertOk()->assertJsonCount($count, 'data.timezones');
        $draft = $this->draft(['release_time' => '09:00', 'timezone' => 'Asia/Jakarta']);
        $this->assertSame('Asia/Jakarta', $draft['metadata']['timezone']);
        foreach (['+07:00', 'Not/A_Zone', 'asia/jakarta', 'Asia / Jakarta'] as $timezone) {
            $this->postJson('/api/catalog/releases', ['type' => 'music', 'title' => 'Invalid zone', 'metadata' => ['release_time' => '09:00', 'timezone' => $timezone]])->assertUnprocessable()->assertJsonValidationErrors(['metadata.timezone']);
        }
        $this->postJson('/api/catalog/releases', ['type' => 'music', 'title' => 'Missing zone', 'metadata' => ['release_time' => '09:00']])->assertUnprocessable()->assertJsonValidationErrors(['metadata.timezone']);
        $this->postJson('/api/catalog/releases', ['type' => 'music', 'title' => 'Null zone', 'metadata' => ['release_time' => '09:00', 'timezone' => null]])->assertUnprocessable();
        $this->draft(['timezone' => null]);
    }

    public function test_admin_can_manage_timezone_codes_with_raw_or_encoded_slashes(): void
    {
        $this->actingAs($this->artist, 'api')->getJson('/api/admin/catalog/timezones')->assertForbidden();
        $this->patchJson('/api/admin/catalog/timezones/Asia/Jakarta', ['is_active' => false])->assertForbidden();
        $this->actingAs($this->admin, 'api')->patchJson('/api/admin/catalog/timezones/Asia/Jakarta', ['name' => 'Jakarta', 'sort_order' => 1])->assertOk()->assertJsonPath('data.code', 'Asia/Jakarta');
        $this->patchJson('/api/admin/catalog/timezones/Asia%2FJakarta', ['is_active' => false])->assertOk();
        $this->patchJson('/api/admin/catalog/timezones/America/Sao_Paulo', ['sort_order' => 2])->assertOk();
        $this->patchJson('/api/admin/catalog/timezones/Asia/Jakarta', ['code' => 'Asia/Singapore'])->assertUnprocessable();
        $this->patchJson('/api/admin/catalog/timezones/Not/A_Zone', ['name' => 'Missing'])->assertNotFound();
        $this->postJson('/api/admin/catalog/timezones', ['code' => 'Not/A_Zone', 'name' => 'Invalid'])->assertUnprocessable();
        $this->postJson('/api/admin/catalog/timezones', ['code' => 'Asia/Tokyo', 'name' => 'Duplicate'])->assertUnprocessable();
        $this->getJson('/api/admin/catalog/timezones')->assertOk()->assertJsonFragment(['code' => 'Asia/Jakarta', 'name' => 'Jakarta', 'is_active' => false, 'sort_order' => 1]);
    }

    public function test_inactive_timezones_are_rejected_on_save_and_submission_and_preserved_on_reseed(): void
    {
        $metadata = $this->metadata();
        $metadata['release_time'] = '09:00';
        $metadata['timezone'] = 'Asia/Jakarta';
        $id = $this->completeDraft($metadata)['id'];
        $this->actingAs($this->admin, 'api')->patchJson('/api/admin/catalog/timezones/Asia/Jakarta', ['is_active' => false, 'name' => 'Jakarta custom'])->assertOk();
        $this->seed(CatalogTimezoneSeeder::class);
        $this->assertDatabaseCount('catalog_timezones', 37);
        $this->assertDatabaseHas('catalog_timezones', ['code' => 'Asia/Jakarta', 'is_active' => false, 'name' => 'Jakarta custom']);
        $this->actingAs($this->artist, 'api')->getJson('/api/catalog/timezones')->assertOk()->assertJsonMissing(['code' => 'Asia/Jakarta']);
        $this->patchJson("/api/catalog/releases/$id", ['metadata' => $metadata])->assertOk();
        $this->actingAs($this->admin, 'api')->patchJson('/api/admin/catalog/timezones/Asia/Tokyo', ['is_active' => false])->assertOk();
        $this->actingAs($this->artist, 'api')->patchJson("/api/catalog/releases/$id", ['metadata' => ['timezone' => 'Asia/Tokyo'] + $metadata])->assertUnprocessable()->assertJsonValidationErrors(['metadata.timezone']);
        $this->postJson("/api/catalog/releases/$id/submit")->assertUnprocessable()->assertJsonValidationErrors(['metadata.timezone']);
        $this->assertDatabaseCount('catalog_submissions', 0);
    }

    public function test_timezone_labels_are_frozen_in_submitted_snapshots(): void
    {
        $metadata = $this->metadata();
        $metadata['release_time'] = '09:00';
        $metadata['timezone'] = 'Asia/Jakarta';
        $id = $this->completeDraft($metadata)['id'];
        $this->postJson("/api/catalog/releases/$id/submit")->assertOk();
        $this->actingAs($this->admin, 'api')->patchJson('/api/admin/catalog/timezones/Asia/Jakarta', ['name' => 'Jakarta renamed'])->assertOk();
        $this->actingAs($this->artist, 'api')->getJson("/api/catalog/releases/$id/submissions/1")->assertOk()->assertJsonFragment([
            'field' => 'metadata.timezone', 'code' => 'Asia/Jakarta', 'name' => '(GMT +7:00) Bangkok, Hanoi, Jakarta',
        ]);
    }

    public function test_territory_master_lists_the_onerpm_regions_and_rejects_invalid_selections(): void
    {
        $this->actingAs($this->artist, 'api')->getJson('/api/catalog/territories')->assertOk()->assertJsonCount(11, 'data')
            ->assertJsonPath('data.0.code', 'WORLD')->assertJsonFragment(['code' => 'ANZ', 'name' => 'Australia/New Zealand']);
        $this->getJson('/api/catalog/options')->assertOk()->assertJsonCount(11, 'data.territories');
        $draft = $this->draft(['territories' => ['ANZ']]);
        $this->assertSame(['ANZ'], $draft['metadata']['territories']);
        foreach ([['ZZ'], ['anz'], ['Australia'], ['WORLD', 'US'], ['ANZ', 'ANZ'], ['ID'], []] as $territories) {
            $this->postJson('/api/catalog/releases', ['type' => 'music', 'title' => 'Invalid', 'metadata' => ['territories' => $territories]])->assertUnprocessable();
        }
        $this->actingAs($this->admin, 'api')->patchJson('/api/admin/catalog/territories/EUROPE', ['name' => 'ZZ'])->assertOk();
        $this->actingAs($this->artist, 'api')->postJson('/api/catalog/releases', ['type' => 'music', 'title' => 'Invalid', 'metadata' => ['territories' => ['ZZ']]])->assertUnprocessable();
    }

    public function test_territory_deactivation_is_enforced_for_new_values_and_survives_reseeding(): void
    {
        $metadata = $this->metadata();
        $metadata['territories'] = ['ANZ'];
        $id = $this->completeDraft($metadata)['id'];
        $this->actingAs($this->admin, 'api')->patchJson('/api/admin/catalog/territories/ANZ', ['is_active' => false, 'name' => 'Oceania custom', 'sort_order' => 10])->assertOk();
        $this->seed(CatalogTerritorySeeder::class);
        $this->assertDatabaseCount('catalog_territories', 11);
        $this->assertDatabaseHas('catalog_territories', ['code' => 'ANZ', 'name' => 'Oceania custom', 'is_active' => false, 'sort_order' => 10]);
        $this->getJson('/api/admin/catalog/territories')->assertOk()->assertJsonCount(11, 'data');
        $this->actingAs($this->artist, 'api')->getJson('/api/catalog/territories')->assertOk()->assertJsonMissing(['code' => 'ANZ']);
        // Submission is strict; an unchanged saved value is tolerated on a draft save, a new one is not.
        $this->postJson("/api/catalog/releases/$id/submit")->assertUnprocessable()->assertJsonValidationErrors(['metadata.territories.0']);
        $this->patchJson("/api/catalog/releases/$id", ['metadata' => $metadata])->assertOk();
        $this->actingAs($this->admin, 'api')->patchJson('/api/admin/catalog/territories/JP', ['is_active' => false])->assertOk();
        $this->actingAs($this->artist, 'api')->patchJson("/api/catalog/releases/$id", ['metadata' => ['territories' => ['JP']] + $metadata])->assertUnprocessable();
        $this->assertDatabaseCount('catalog_submissions', 0);
    }

    public function test_territory_names_are_preserved_in_submitted_snapshots(): void
    {
        $metadata = $this->metadata();
        $metadata['territories'] = ['ANZ'];
        $id = $this->completeDraft($metadata)['id'];
        $this->postJson("/api/catalog/releases/$id/submit")->assertOk();
        $this->actingAs($this->admin, 'api')->patchJson('/api/admin/catalog/territories/ANZ', ['name' => 'Oceania renamed'])->assertOk();
        $this->actingAs($this->artist, 'api')->getJson("/api/catalog/releases/$id/submissions/1")->assertOk()->assertJsonFragment([
            'field' => 'metadata.territories.0', 'code' => 'ANZ', 'name' => 'Australia/New Zealand',
        ]);
    }

    public function test_territory_admin_endpoints_require_admin_and_known_immutable_codes(): void
    {
        $this->actingAs($this->artist, 'api')->getJson('/api/admin/catalog/territories')->assertForbidden();
        $this->patchJson('/api/admin/catalog/territories/US', ['is_active' => false])->assertForbidden();
        $this->postJson('/api/admin/catalog/territories', ['code' => 'ZZ', 'name' => 'Invalid'])->assertForbidden();
        $this->actingAs($this->admin, 'api')->postJson('/api/admin/catalog/territories', ['code' => 'ZZ', 'name' => 'Invalid'])->assertUnprocessable();
        $this->postJson('/api/admin/catalog/territories', ['code' => 'ID', 'name' => 'Indonesia'])->assertUnprocessable();
        $this->postJson('/api/admin/catalog/territories', ['code' => 'US', 'name' => 'Duplicate'])->assertUnprocessable();
        $this->patchJson('/api/admin/catalog/territories/US', ['code' => 'CA'])->assertUnprocessable();
        $this->patchJson('/api/admin/catalog/territories/US', ['name' => 'Canada'])->assertUnprocessable();
        $this->patchJson('/api/admin/catalog/territories/WORLD', ['is_active' => false])->assertOk();
        $this->actingAs($this->artist, 'api')->postJson('/api/catalog/releases', ['type' => 'music', 'title' => 'Worldwide unavailable', 'metadata' => ['territories' => ['WORLD']]])->assertUnprocessable();
    }

    public function test_legacy_drafts_reload_mapped_and_save_unchanged_legacy_values_but_not_new_ones(): void
    {
        $id = $this->draft($this->metadata())['id'];
        $release = CatalogRelease::findOrFail($id);
        $legacy = $release->metadata;
        $legacy['artists'][] = ['name' => 'Guest', 'role' => 'featured'];
        $legacy['territories'] = ['ID'];
        $legacy['pricing_tier'] = 'standard';
        $legacy['tracks'][0]['title'] = str_repeat('T', 250);
        $legacy['tracks'][0]['ai_usage'] = 'none';
        $legacy['tracks'][0]['explicit'] = 'clean';
        $legacy['tracks'][0]['contributors'] = [['name' => 'Writer', 'role' => 'composer'], ['name' => 'Player', 'role' => 'performer', 'instrument' => 'Not a real instrument']];
        $release->metadata = $legacy;
        $release->save();

        $loaded = $this->getJson("/api/catalog/releases/$id")->assertOk()
            ->assertJsonPath('data.metadata.artists.1.role', 'featuring')
            ->assertJsonPath('data.metadata.tracks.0.ai_usage', 'human_no_ai')
            ->assertJsonPath('data.metadata.tracks.0.explicit', 'clean')
            ->assertJsonPath('data.metadata.tracks.0.contributors.0.role', 'songwriter')
            ->assertJsonPath('data.metadata.tracks.0.contributors.1.role', 'musician')->json('data.metadata');
        $this->patchJson("/api/catalog/releases/$id", ['title' => 'Still editable', 'metadata' => $loaded])->assertOk();
        $saved = CatalogRelease::findOrFail($id)->metadata;
        $this->assertSame(['ID'], $saved['territories']);
        $this->assertSame('standard', $saved['pricing_tier']);
        $this->assertSame(250, strlen($saved['tracks'][0]['title']));
        $this->assertSame('clean', $saved['tracks'][0]['explicit']);
        $this->assertSame('Not a real instrument', $saved['tracks'][0]['contributors'][1]['instrument']);
        $this->assertSame('human_no_ai', $saved['tracks'][0]['ai_usage']);

        foreach ([
            'metadata.tracks.0.title' => fn (array $m) => data_set($m, 'tracks.0.title', str_repeat('T', 251)),
            'metadata.tracks.0.explicit' => fn (array $m) => data_set($m, 'tracks.0.explicit', 'maybe'),
            'metadata.territories.0' => fn (array $m) => data_set($m, 'territories', ['SG']),
            'metadata.pricing_tier' => fn (array $m) => data_set($m, 'pricing_tier', 'premium'),
            'metadata.tracks.0.contributors.1.instrument' => fn (array $m) => data_set($m, 'tracks.0.contributors.1.instrument', 'Not an instrument'),
        ] as $field => $change) {
            $this->patchJson("/api/catalog/releases/$id", ['metadata' => $change($loaded)])->assertUnprocessable()->assertJsonValidationErrors([$field]);
        }
        $this->postJson("/api/catalog/releases/$id/submit")->assertUnprocessable()->assertJsonValidationErrors([
            'metadata.tracks.0.title', 'metadata.tracks.0.explicit', 'metadata.pricing_tier',
        ]);
        $loaded['tracks'][0]['title'] = 'Short title';
        $loaded['tracks'][0]['explicit'] = 'yes';
        $loaded['pricing_tier'] = 'LOW';
        $this->patchJson("/api/catalog/releases/$id", ['metadata' => $loaded])->assertOk();
        $this->postJson("/api/catalog/releases/$id/submit")->assertUnprocessable()->assertJsonValidationErrors([
            'metadata.territories.0', 'metadata.tracks.0.contributors.1.instrument',
        ]);
        $this->assertDatabaseCount('catalog_submissions', 0);
    }

    public function test_old_submission_snapshots_are_never_rewritten(): void
    {
        $id = $this->completeDraft()['id'];
        $this->postJson("/api/catalog/releases/$id/submit")->assertOk();
        $submission = CatalogSubmission::where('release_id', $id)->firstOrFail();
        $snapshot = $submission->snapshot;
        unset($snapshot['readiness_version']);
        $snapshot['metadata']['artists'][] = ['name' => 'Guest', 'role' => 'featured'];
        $snapshot['metadata']['tracks'][0]['ai_usage'] = 'none';
        $snapshot['metadata']['tracks'][0]['explicit'] = 'clean';
        $snapshot['metadata']['territories'] = ['ID'];
        $submission->update(['snapshot' => $snapshot]);
        $this->actingAs($this->admin, 'api')->postJson("/api/admin/catalog/releases/$id/status", ['status' => 'changes_requested', 'version' => 1, 'message' => 'Fix it.'])->assertOk();
        $this->actingAs($this->artist, 'api')->patchJson("/api/catalog/releases/$id", ['metadata' => ['label' => 'Another label'] + $this->getJson("/api/catalog/releases/$id")->json('data.metadata')])->assertOk();
        $this->getJson("/api/catalog/releases/$id/submissions/1")->assertOk()
            ->assertJsonPath('data.snapshot.metadata.tracks.0.ai_usage', 'none')
            ->assertJsonPath('data.snapshot.metadata.tracks.0.explicit', 'clean')
            ->assertJsonPath('data.snapshot.metadata.artists.1.role', 'featured');
        $this->assertSame($snapshot, $submission->fresh()->snapshot);
        $path = app(CatalogExportService::class)->build($id, 1, $this->admin->id);
        unlink($path);
    }

    public function test_reseeding_adds_onerpm_entries_without_touching_existing_or_edited_ones(): void
    {
        $this->actingAs($this->admin, 'api')->patchJson('/api/admin/catalog/genres/afrobeat', ['name' => 'Afrobeat custom', 'is_active' => false])->assertOk();
        $this->patchJson('/api/admin/catalog/languages/afrikaans', ['name' => 'Afrikaans custom'])->assertOk();
        $this->patchJson('/api/admin/catalog/dsps/boomplay', ['group' => 'ringtone', 'sort_order' => 7])->assertOk()->assertJsonPath('data.group', 'ringtone');
        $counts = fn () => [CatalogGenre::count(), DB::table('catalog_languages')->count(), DB::table('catalog_instruments')->count(), CatalogDsp::count()];
        $before = $counts();
        $this->seed(CatalogMasterDataSeeder::class);
        $this->seed(CatalogMasterDataSeeder::class);
        $this->assertSame($before, $counts());
        $this->assertDatabaseHas('catalog_genres', ['code' => 'afrobeat', 'name' => 'Afrobeat custom', 'is_active' => false]);
        $this->assertDatabaseHas('catalog_languages', ['code' => 'afrikaans', 'name' => 'Afrikaans custom']);
        $this->assertDatabaseHas('catalog_dsps', ['code' => 'boomplay', 'sort_order' => 7, 'group' => 'ringtone']);
        // ONErpm names that already exist under another code are not duplicated; legacy codes stay.
        $this->assertSame(1, DB::table('catalog_languages')->where('name', 'Indonesian')->count());
        $this->assertDatabaseHas('catalog_genres', ['code' => 'hip-hop-rap', 'name' => 'Hip-Hop/Rap']);
        $this->assertDatabaseMissing('catalog_genres', ['code' => 'hip_hop_rap']);
        $this->assertDatabaseHas('catalog_genres', ['code' => 'pop', 'name' => 'Pop', 'is_active' => true]);
        $this->assertDatabaseHas('catalog_genres', ['code' => 'dangdut', 'is_active' => true]);
        $this->assertDatabaseMissing('catalog_dsps', ['code' => 'itunes']);
        $this->assertDatabaseHas('catalog_dsps', ['code' => 'youtube', 'group' => 'essentials']);
        $this->assertSame(['music'], CatalogDsp::findOrFail('youtube')->supported_types);
        // Existing destinations gain ONErpm's group once; unrelated ones stay ungrouped.
        $this->assertDatabaseHas('catalog_dsps', ['code' => 'apple_music', 'group' => 'essentials']);
        $this->assertDatabaseHas('catalog_dsps', ['code' => 'spotify', 'group' => 'essentials']);
        $this->assertDatabaseHas('catalog_dsps', ['code' => 'tidal', 'group' => null]);
        $this->assertSame(['essentials' => 31, 'neighbouring_rights' => 2, 'ringtone' => 4], CatalogDsp::whereNotNull('group')->get()->countBy('group')->sortKeys()->all());
        $this->assertDatabaseHas('catalog_dsps', ['code' => 'lissen', 'group' => null]);
        $this->assertContains('guitar', DB::table('catalog_instruments')->pluck('code')->all());
    }

    public function test_store_group_is_admin_editable_and_validated(): void
    {
        $this->actingAs($this->admin, 'api')->patchJson('/api/admin/catalog/dsps/spotify', ['group' => 'essentials'])->assertOk()->assertJsonPath('data.group', 'essentials');
        $this->patchJson('/api/admin/catalog/dsps/spotify', ['group' => null])->assertOk()->assertJsonPath('data.group', null);
        $this->patchJson('/api/admin/catalog/dsps/spotify', ['group' => 'premium'])->assertUnprocessable()->assertJsonValidationErrors('group');
        $this->patchJson('/api/admin/catalog/genres/pop', ['group' => 'essentials'])->assertUnprocessable()->assertJsonValidationErrors('group');
        $dsp = $this->actingAs($this->artist, 'api')->getJson('/api/catalog/options')->assertOk()->json('data.dsps.0');
        $this->assertEqualsCanonicalizing(['code', 'name', 'is_active', 'sort_order', 'logo_url', 'supported_types', 'group'], array_keys($dsp));
    }

    public function test_region_migration_deactivates_countries_once_and_keeps_admin_ordering(): void
    {
        foreach ([['ID', 'Indonesia', 100], ['US', 'United States', 100]] as [$code, $name, $order]) {
            DB::table('catalog_territories')->updateOrInsert(['code' => $code], ['name' => $name, 'is_active' => true, 'sort_order' => $order, 'created_at' => now(), 'updated_at' => now()]);
        }
        DB::table('catalog_territories')->where('code', 'CA')->update(['sort_order' => 55]);
        $migration = require database_path('migrations/2026_12_12_024023_activate_onerpm_regions_in_catalog_territories.php');
        $migration->up();
        $this->assertDatabaseHas('catalog_territories', ['code' => 'ID', 'is_active' => false]);
        $this->assertDatabaseHas('catalog_territories', ['code' => 'US', 'is_active' => true, 'sort_order' => 1]);
        $this->assertDatabaseHas('catalog_territories', ['code' => 'CA', 'is_active' => true, 'sort_order' => 55]);
        $this->assertSame(11, DB::table('catalog_territories')->where('is_active', true)->count());
    }

    public function test_onerpm_vocabulary_is_validated_when_saving_drafts(): void
    {
        $base = $this->metadata();
        $save = fn (array $changes) => $this->actingAs($this->artist, 'api')->postJson('/api/catalog/releases', ['type' => 'music', 'title' => 'Vocab', 'metadata' => array_replace_recursive($base, $changes)]);
        $save(['tracks' => [['ai_usage' => 'none']]])->assertCreated()->assertJsonPath('data.metadata.tracks.0.ai_usage', 'human_no_ai');
        foreach (['human_ai_assisted', 'human_partially_ai', 'fully_ai'] as $value) {
            $save(['tracks' => [['ai_usage' => $value]]])->assertCreated();
        }
        $save(['tracks' => [['ai_usage' => 'robot']]])->assertUnprocessable()->assertJsonValidationErrors('metadata.tracks.0.ai_usage');
        $save(['tracks' => [['explicit' => 'clean']]])->assertUnprocessable()->assertJsonValidationErrors('metadata.tracks.0.explicit');
        $save(['tracks' => [['title' => str_repeat('a', 200)]]])->assertCreated();
        $save(['tracks' => [['title' => str_repeat('a', 201)]]])->assertUnprocessable()->assertJsonValidationErrors('metadata.tracks.0.title');
        $save(['pricing_tier' => 'mid', 'short_clips' => true])->assertCreated()->assertJsonPath('data.metadata.pricing_tier', 'MID')->assertJsonPath('data.metadata.short_clips', true);
        $save(['pricing_tier' => 'bogus'])->assertUnprocessable()->assertJsonValidationErrors('metadata.pricing_tier');
        $save(['short_clips' => 'sometimes'])->assertUnprocessable()->assertJsonValidationErrors('metadata.short_clips');
        $save(['territories' => ['WORLD', 'US']])->assertUnprocessable()->assertJsonValidationErrors('metadata.territories');
        $save(['artists' => [1 => ['name' => 'Old guest', 'role' => 'featured']]])->assertCreated()->assertJsonPath('data.metadata.artists.1.role', 'featuring');
        foreach (['performer', 'featuring', 'remixer'] as $role) {
            $save(['artists' => [1 => ['name' => 'Guest', 'role' => $role]]])->assertCreated();
        }
        $save(['artists' => [1 => ['name' => 'Guest', 'role' => 'conductor']]])->assertUnprocessable()->assertJsonValidationErrors('metadata.artists.1.role');
        $credits = fn (array $people) => ['tracks' => [['contributors' => $people]]];
        $save($credits([['name' => 'Mixer', 'role' => 'mixing_engineer'], ['name' => 'Remixer', 'role' => 'remixer'], ['name' => 'Pro', 'role' => 'co_producer']]))->assertCreated();
        $save($credits([['name' => 'Cleaner', 'role' => 'janitor']]))->assertUnprocessable()->assertJsonValidationErrors('metadata.tracks.0.contributors.0.role');
        $saved = $save($credits([['name' => 'Gtr', 'role' => 'musician', 'instrument' => 'GUITAR']]))->assertCreated()->json('data.metadata.tracks.0.contributors.0');
        $this->assertSame('guitar', $saved['instrument']);
        $save($credits([['name' => 'Gtr', 'role' => 'musician', 'instrument' => 'Not an instrument']]))->assertUnprocessable()->assertJsonValidationErrors('metadata.tracks.0.contributors.0.instrument');
    }

    public function test_submission_rules_follow_the_onerpm_form(): void
    {
        $metadata = $this->metadata();
        // Hidden fields, owners and track-level artists are all optional.
        foreach (['copyright_owner', 'recording_owner'] as $field) {
            unset($metadata[$field]);
        }
        unset($metadata['tracks'][0]['artists'], $metadata['tracks'][0]['origin'], $metadata['tracks'][0]['publishing'], $metadata['tracks'][0]['contains_samples'], $metadata['tracks'][0]['is_remix']);
        $metadata['tracks'][0]['contributors'] = [['name' => 'Writer', 'role' => 'songwriter'], ['name' => 'Player', 'role' => 'musician']];
        $id = $this->completeDraft($metadata)['id'];
        $this->postJson("/api/catalog/releases/$id/submit")->assertUnprocessable()->assertJsonValidationErrors(['metadata.tracks.0.contributors.1.instrument'])
            ->assertJsonMissingValidationErrors(['metadata.tracks.0.origin', 'metadata.tracks.0.artists', 'metadata.copyright_owner', 'metadata.tracks.0.contributors.0.legal_name']);
        $metadata['tracks'][0]['contributors'][1]['instrument'] = 'drums';
        $this->patchJson("/api/catalog/releases/$id", ['metadata' => $metadata])->assertOk();

        $metadata['tracks'][0]['contributors'] = [['name' => 'Mixer', 'role' => 'mixing_engineer']];
        $this->patchJson("/api/catalog/releases/$id", ['metadata' => $metadata])->assertOk();
        $this->postJson("/api/catalog/releases/$id/submit")->assertUnprocessable()->assertJsonValidationErrors(['metadata.tracks.0.contributors']);

        $metadata['tracks'][0]['contributors'] = [['name' => 'Writer', 'role' => 'songwriter']];
        unset($metadata['tracks'][0]['language']);
        $this->patchJson("/api/catalog/releases/$id", ['metadata' => $metadata])->assertOk();
        $this->postJson("/api/catalog/releases/$id/submit")->assertUnprocessable()->assertJsonValidationErrors(['metadata.tracks.0.language']);
        $metadata['tracks'][0]['instrumental'] = true;
        $this->patchJson("/api/catalog/releases/$id", ['metadata' => $metadata])->assertOk();
        $this->postJson("/api/catalog/releases/$id/submit")->assertOk();
    }

    public function test_metadata_xlsx_follows_the_form_order_and_neutralises_formulas(): void
    {
        $metadata = $this->metadata();
        unset($metadata['copyright_owner'], $metadata['recording_owner']);
        $metadata['upc'] = '0123456789012';
        $metadata['tracks'][0]['title'] = '+Track';
        $metadata['tracks'][0]['isrc'] = 'IDABC2600001';
        $metadata['tracks'][0]['contributors'][] = ['name' => 'Eng', 'role' => 'mixing_engineer'];
        $metadata['tracks'][0]['contributors'][] = ['name' => 'Gitaris', 'role' => 'musician', 'instrument' => 'guitar'];
        $id = $this->completeDraft($metadata)['id'];
        $this->patchJson("/api/catalog/releases/$id", ['title' => '=HYPERLINK("http://x")'])->assertOk();
        $this->postJson("/api/catalog/releases/$id/submit")->assertOk();

        $path = app(CatalogExportService::class)->build($id, 1, $this->admin->id);
        $workbook = tempnam(sys_get_temp_dir(), 'xlsx-test-');
        try {
            $zip = new ZipArchive;
            $zip->open($path);
            file_put_contents($workbook, $zip->getFromName('metadata.xlsx'));
            $zip->close();
            $inner = new ZipArchive;
            $inner->open($workbook);
            $sheetXml = $inner->getFromName('xl/worksheets/sheet1.xml');
            $inner->close();
            $reader = new Reader;
            $reader->open($workbook);
            $rows = [];
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    $rows[] = $row->toArray();
                }
            }
            $reader->close();
        } finally {
            unlink($path);
            unlink($workbook);
        }
        $this->assertCount(2, $rows);
        $this->assertSame(CatalogMetadataSheet::COLUMNS, $rows[0]);
        $row = array_combine(CatalogMetadataSheet::COLUMNS, $rows[1]);
        // Cells are strings, so a leading = or + stays literal and is not read as a formula.
        $this->assertSame('=HYPERLINK("http://x")', $row['Album Title']);
        $this->assertSame('+Track', $row['Track Title']);
        $this->assertStringContainsString('t="inlineStr"><is><t>=HYPERLINK(&quot;http://x&quot;)</t>', $sheetXml);
        $this->assertStringNotContainsString('<f>', $sheetXml);
        $this->assertStringContainsString('<t>+Track</t>', $sheetXml);
        $this->assertSame('0123456789012', $row['UPC']);
        $this->assertSame('IDABC2600001', $row['ISRC']);
        $this->assertSame('My Artist', $row['Primary Artist']);
        $this->assertSame('Pop', $row['Main Genre']);
        $this->assertSame('Indonesian', $row['Language']);
        $this->assertSame('My Artist', $row['© Owner']);
        $this->assertSame('My Artist', $row['℗ Owner']);
        $this->assertSame('Writer Name', $row['Songwriters']);
        $this->assertSame('Eng (mixing engineer)', $row['Producers & Engineers']);
        $this->assertSame('Gitaris (Guitar)', $row['Musicians']);
        $this->assertSame('Human Created, No AI', $row['AI Classification']);
        $this->assertSame('No', $row['Explicit']);
        $this->assertSame('Worldwide', $row['Territory']);
        $this->assertSame('Spotify', $row['Stores']);
        $this->assertSame('1', $row['Track #']);
        $this->assertSame('track.wav', $row['Audio File']);

        // One row per track, release-level values repeated.
        $snapshot = $this->getJson("/api/catalog/releases/$id/submissions/1")->json('data.snapshot');
        $snapshot['metadata']['tracks'][] = ['id' => (string) Str::uuid(), 'title' => 'Second'] + $snapshot['metadata']['tracks'][0];
        $table = (new CatalogMetadataSheet)->rows($snapshot);
        $this->assertCount(2, $table);
        $this->assertSame($table[0][0], $table[1][0]);
        $this->assertSame('2', $table[1][array_search('Track #', CatalogMetadataSheet::COLUMNS, true)]);
    }

    public function test_metadata_xlsx_is_only_built_for_admin_exports(): void
    {
        $id = $this->completeDraft()['id'];
        $this->postJson("/api/catalog/releases/$id/submit")->assertOk();
        $this->actingAs($this->artist, 'api')->get("/api/admin/catalog/releases/$id/submissions/1/export")->assertForbidden();
    }

    public function test_empty_additional_track_artists_are_accepted_but_release_artists_still_need_one(): void
    {
        $metadata = $this->metadata();
        $metadata['tracks'][0]['artists'] = [];
        $id = $this->completeDraft($metadata)['id'];
        $this->patchJson("/api/catalog/releases/$id", ['metadata' => $metadata])->assertOk()->assertJsonPath('data.metadata.tracks.0.artists', []);
        $this->postJson("/api/catalog/releases/$id/submit")->assertOk();
        $metadata['artists'] = [];
        $this->actingAs($this->artist, 'api')->postJson('/api/catalog/releases', ['type' => 'music', 'title' => 'No artists', 'metadata' => $metadata])->assertUnprocessable()->assertJsonValidationErrors(['metadata.artists']);
    }

    public function test_new_music_drafts_default_to_every_active_music_store_but_videos_do_not(): void
    {
        $this->actingAs($this->admin, 'api')->patchJson('/api/admin/catalog/dsps/deezer', ['is_active' => false])->assertOk();
        $this->actingAs($this->artist, 'api')->getJson('/api/catalog/options')->assertOk();
        $expected = $this->getJson('/api/catalog/options')->json('data.music_stores');
        $this->assertNotContains('deezer', $expected);
        $this->assertContains('lissen', $expected);
        $draft = $this->draft();
        $this->assertSame($expected, $draft['metadata']['stores']);
        $this->assertSame(['spotify'], $this->draft(['stores' => ['spotify']])['metadata']['stores']);
        $this->assertArrayNotHasKey('stores', $this->draft([], 'music_video')['metadata']);
    }

    public function test_secondary_genres_are_their_own_master_and_the_onerpm_lists_are_seeded(): void
    {
        $this->assertSame(413, DB::table('catalog_secondary_genres')->count());
        $this->assertDatabaseHas('catalog_genres', ['name' => 'Indo Pop']);
        $this->assertDatabaseHas('catalog_genres', ['name' => 'Indie Dance']);
        $this->assertDatabaseHas('catalog_instruments', ['name' => 'Ukulele']);
        $this->assertGreaterThanOrEqual(357, DB::table('catalog_instruments')->count());
        $this->assertDatabaseHas('catalog_languages', ['name' => 'Zulu']);
        $this->assertGreaterThanOrEqual(47, DB::table('catalog_languages')->count());
        $options = $this->actingAs($this->artist, 'api')->getJson('/api/catalog/options')->assertOk()->json('data');
        $this->assertCount(413, $options['secondary_genres']);
        $this->getJson('/api/catalog/secondary_genres')->assertOk()->assertJsonCount(413, 'data');
        $acid = DB::table('catalog_secondary_genres')->where('name', 'Acid house')->value('code');
        $this->draft(['secondary_genre' => $acid]);
        $this->draft(['secondary_genre' => 'acid house']);
        $this->postJson('/api/catalog/releases', ['type' => 'music', 'title' => 'Bad', 'metadata' => ['secondary_genre' => 'Not a genre']])->assertUnprocessable()->assertJsonValidationErrors('metadata.secondary_genre');
        $this->actingAs($this->admin, 'api')->patchJson("/api/admin/catalog/secondary_genres/$acid", ['is_active' => false])->assertOk();
        $this->actingAs($this->artist, 'api')->getJson('/api/catalog/secondary_genres')->assertJsonMissing(['code' => $acid]);
    }

    public function test_timezone_migration_keeps_onerpm_entries_active_and_deactivates_the_rest_once(): void
    {
        DB::table('catalog_timezones')->insert(['code' => 'Asia/Makassar', 'name' => 'Asia / Makassar', 'is_active' => true, 'sort_order' => 100, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('catalog_timezones')->where('code', 'Asia/Jakarta')->update(['name' => 'Jakarta', 'sort_order' => 100]);
        $migration = require database_path('migrations/2026_12_12_025532_one_time_onerpm_timezones_for_catalog.php');
        $migration->up();
        $this->assertDatabaseHas('catalog_timezones', ['code' => 'Asia/Makassar', 'is_active' => false]);
        $this->assertDatabaseHas('catalog_timezones', ['code' => 'Asia/Jakarta', 'name' => '(GMT +7:00) Bangkok, Hanoi, Jakarta', 'is_active' => true]);
        $this->assertSame(37, DB::table('catalog_timezones')->where('is_active', true)->count());
        $this->assertSame('Asia/Jakarta', CatalogTimezoneChoices::DEFAULT_CODE);
        foreach (CatalogTimezoneChoices::MAP as $code) {
            $this->assertContains($code, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL));
        }
    }

    public function test_timezone_representatives_match_their_labels_and_avoid_dst_wherever_possible(): void
    {
        $map = CatalogTimezoneChoices::MAP;
        $this->assertCount(37, $map);
        $this->assertCount(37, array_unique($map));
        $from = strtotime('2026-12-12');
        $to = strtotime('2028-12-12');
        foreach ($map as $label => $code) {
            $zone = new \DateTimeZone($code);
            $transitions = count($zone->getTransitions($from, $to)) - 1;
            if (in_array($code, CatalogTimezoneChoices::EXCEPTIONS, true)) {
                continue;
            }
            $this->assertSame(0, $transitions, "$code has DST or offset transitions");
            preg_match('/^\(GMT(?: ([+-])(\d+):(\d+))?\)/', $label, $match);
            $expected = isset($match[1]) ? (int) ($match[1].'1') * ((int) $match[2] * 3600 + (int) $match[3] * 60) : 0;
            $this->assertSame($expected, $zone->getOffset(new \DateTime('2027-01-15', $zone)), "$code offset does not match '$label'");
        }
        $this->assertSame(['America/Anchorage', 'America/Los_Angeles', 'America/St_Johns'], array_values(array_filter(CatalogTimezoneChoices::EXCEPTIONS, fn ($code) => count((new \DateTimeZone($code))->getTransitions($from, $to)) > 1)));
    }

    public function test_drafts_holding_a_retired_zone_save_unchanged_after_the_migration_and_fail_submit_until_repicked(): void
    {
        foreach (['Asia/Makassar', 'Asia/Jayapura'] as $zone) {
            DB::table('catalog_timezones')->insert(['code' => $zone, 'name' => $zone, 'is_active' => true, 'sort_order' => 100, 'created_at' => now(), 'updated_at' => now()]);
            $metadata = $this->metadata();
            $metadata['timezone'] = $zone;
            $id = $this->completeDraft($metadata)['id'];
            $migration = require database_path('migrations/2026_12_12_025532_one_time_onerpm_timezones_for_catalog.php');
            $migration->up();
            $this->assertDatabaseHas('catalog_timezones', ['code' => $zone, 'is_active' => false]);
            $this->patchJson("/api/catalog/releases/$id", ['title' => 'Still saves', 'metadata' => $metadata])->assertOk()->assertJsonPath('data.metadata.timezone', $zone);
            $this->postJson("/api/catalog/releases/$id/submit")->assertUnprocessable()->assertJsonValidationErrors(['metadata.timezone']);
            $this->patchJson("/api/catalog/releases/$id", ['metadata' => ['timezone' => 'Asia/Tokyo'] + $metadata])->assertOk();
            $this->postJson("/api/catalog/releases/$id/submit")->assertOk();
        }
    }

    public function test_new_music_drafts_default_to_the_jakarta_timezone_unless_one_is_supplied(): void
    {
        $this->assertSame('Asia/Jakarta', $this->draft()['metadata']['timezone']);
        $this->assertSame('Asia/Tokyo', $this->draft(['timezone' => 'Asia/Tokyo'])['metadata']['timezone']);
        $this->assertArrayNotHasKey('timezone', $this->draft([], 'music_video')['metadata']);
        $this->actingAs($this->admin, 'api')->patchJson('/api/admin/catalog/timezones/Asia/Jakarta', ['is_active' => false])->assertOk();
        $this->assertArrayNotHasKey('timezone', $this->actingAs($this->artist, 'api')->postJson('/api/catalog/releases', ['type' => 'music', 'title' => 'No default', 'metadata' => []])->assertCreated()->json('data.metadata'));
    }

    private function liveRelease(?array $metadata = null): string
    {
        $id = $this->completeDraft($metadata)['id'];
        $this->postJson("/api/catalog/releases/$id/submit")->assertOk();
        $this->approve($id);
        $this->putJson("/api/admin/catalog/releases/$id/distribution", $this->distributionData())->assertOk();
        $this->postJson("/api/admin/catalog/releases/$id/status", ['status' => 'processing_distribution', 'version' => 1])->assertOk();
        $this->putJson("/api/admin/catalog/releases/$id/stores/spotify", ['version' => 1, 'status' => 'live', 'url' => 'https://open.spotify.com/album/example'])->assertOk();
        $this->postJson("/api/admin/catalog/releases/$id/status", ['status' => 'live', 'version' => 1])->assertOk();

        return $id;
    }

    public function test_a_live_release_can_be_archived_and_restored_by_an_admin_without_touching_its_stores(): void
    {
        $id = $this->liveRelease();
        $this->assertContains('archived', $this->actingAs($this->artist, 'api')->getJson('/api/catalog/options')->json('data.statuses'));
        $this->actingAs($this->admin, 'api')->getJson("/api/admin/catalog/releases/$id")->assertJsonPath('data.allowed_transitions', ['changes_requested', 'archived']);
        $this->postJson("/api/admin/catalog/releases/$id/status", ['status' => 'archived', 'version' => 1])->assertOk()
            ->assertJsonPath('data.status', 'archived')->assertJsonPath('data.editable', false)->assertJsonPath('data.allowed_transitions', ['live'])
            ->assertJsonPath('data.stores.0.status', 'live');
        $this->actingAs($this->artist, 'api')->patchJson("/api/catalog/releases/$id", ['title' => 'Edited'])->assertConflict();
        $this->postJson("/api/catalog/releases/$id/change-requests", ['message' => 'Please change'])->assertConflict();
        $this->actingAs($this->admin, 'api')->postJson("/api/admin/catalog/releases/$id/status", ['status' => 'approved', 'version' => 1])->assertConflict();
        $this->postJson("/api/admin/catalog/releases/$id/status", ['status' => 'live', 'version' => 1])->assertOk()->assertJsonPath('data.status', 'live');
        $this->assertDatabaseHas('catalog_activities', ['release_id' => $id, 'action' => 'status_changed', 'from_status' => 'live', 'to_status' => 'archived']);
        $this->assertDatabaseHas('catalog_activities', ['release_id' => $id, 'action' => 'status_changed', 'from_status' => 'archived', 'to_status' => 'live']);
    }

    public function test_only_live_releases_can_be_archived_and_creators_cannot_archive(): void
    {
        $id = $this->completeDraft()['id'];
        $this->postJson("/api/catalog/releases/$id/submit")->assertOk();
        $this->actingAs($this->admin, 'api')->postJson("/api/admin/catalog/releases/$id/status", ['status' => 'archived', 'version' => 1])->assertConflict();
        $this->actingAs($this->artist, 'api')->postJson("/api/admin/catalog/releases/$id/status", ['status' => 'archived', 'version' => 1])->assertForbidden();
    }

    public function test_a_release_rejected_by_onerpm_returns_to_changes_requested_with_a_public_message_and_fields(): void
    {
        foreach (['processing_distribution', 'scheduled'] as $from) {
            $id = $this->completeDraft()['id'];
            $this->actingAs($this->artist, 'api')->postJson("/api/catalog/releases/$id/submit")->assertOk();
            $this->approve($id);
            $this->putJson("/api/admin/catalog/releases/$id/distribution", $this->distributionData())->assertOk();
            $this->postJson("/api/admin/catalog/releases/$id/status", ['status' => 'processing_distribution', 'version' => 1])->assertOk();
            if ($from === 'scheduled') {
                $this->postJson("/api/admin/catalog/releases/$id/status", ['status' => 'scheduled', 'version' => 1])->assertOk();
            }
            $this->postJson("/api/admin/catalog/releases/$id/status", ['status' => 'changes_requested', 'version' => 1])->assertUnprocessable()->assertJsonValidationErrors('message');
            $this->postJson("/api/admin/catalog/releases/$id/status", [
                'status' => 'changes_requested', 'version' => 1, 'message' => 'ONErpm rejected the cover.',
                'fields' => [['field' => 'assets.artwork', 'message' => 'Upload a cover without a logo.']],
            ])->assertOk()->assertJsonPath('data.status', 'changes_requested')->assertJsonPath('data.editable', true);
            $history = $this->actingAs($this->artist, 'api')->getJson("/api/catalog/releases/$id")->json('data.history');
            $last = collect($history)->last();
            $this->assertSame([$from, 'changes_requested', 'ONErpm rejected the cover.'], [$last['from_status'], $last['to_status'], $last['message']]);
            $this->assertSame('assets.artwork', $last['fields'][0]['field']);
            $this->actingAs($this->admin, 'api');
        }
        // `rejected` stays an admin-only terminal state.
        $id = $this->completeDraft()['id'];
        $this->actingAs($this->artist, 'api')->postJson("/api/catalog/releases/$id/submit")->assertOk();
        $this->actingAs($this->admin, 'api')->postJson("/api/admin/catalog/releases/$id/status", ['status' => 'rejected', 'version' => 1, 'message' => 'Policy violation.'])->assertOk()
            ->assertJsonPath('data.allowed_transitions', []);
    }

    public function test_claiming_a_waiting_submission_assigns_the_admin_and_starts_review_atomically(): void
    {
        $id = $this->completeDraft()['id'];
        $this->postJson("/api/catalog/releases/$id/submit")->assertOk();
        $this->actingAs($this->artist, 'api')->postJson("/api/admin/catalog/releases/$id/claim", ['version' => 1])->assertForbidden();
        $this->actingAs($this->admin, 'api')->postJson("/api/admin/catalog/releases/$id/claim", [])->assertUnprocessable();
        $this->postJson("/api/admin/catalog/releases/$id/claim", ['version' => 2])->assertConflict();
        $this->assertDatabaseHas('catalog_releases', ['id' => $id, 'status' => 'waiting_for_review', 'assigned_admin_id' => null]);
        $this->postJson("/api/admin/catalog/releases/$id/claim", ['version' => 1])->assertOk()
            ->assertJsonPath('data.status', 'under_review')->assertJsonPath('data.assigned_admin_id', $this->admin->id);
        $audit = collect($this->getJson("/api/admin/catalog/releases/$id")->json('data.audit'));
        $this->assertTrue($audit->contains(fn ($entry) => $entry['action'] === 'assigned' && $entry['internal'] === true && $entry['actor_id'] === $this->admin->id));
        $this->assertTrue($audit->contains(fn ($entry) => $entry['action'] === 'status_changed' && $entry['from_status'] === 'waiting_for_review' && $entry['to_status'] === 'under_review'));
        // A second claim is refused because the submission is no longer waiting.
        $this->postJson("/api/admin/catalog/releases/$id/claim", ['version' => 1])->assertConflict();
    }

    public function test_a_submission_held_by_another_admin_cannot_be_claimed(): void
    {
        $id = $this->completeDraft()['id'];
        $this->postJson("/api/catalog/releases/$id/submit")->assertOk();
        $other = User::factory()->create(['role' => 'SUPER_ADMIN', 'is_active' => true]);
        $this->actingAs($this->admin, 'api')->patchJson("/api/admin/catalog/releases/$id/assignment", ['assigned_admin_id' => $other->id])->assertOk();
        $this->postJson("/api/admin/catalog/releases/$id/claim", ['version' => 1])->assertConflict();
        $this->assertDatabaseHas('catalog_releases', ['id' => $id, 'status' => 'waiting_for_review', 'assigned_admin_id' => $other->id]);
        $this->actingAs($other, 'api')->postJson("/api/admin/catalog/releases/$id/claim", ['version' => 1])->assertOk()->assertJsonPath('data.status', 'under_review');
    }

    public function test_the_admin_queue_can_sort_by_nearest_release_date_with_undated_releases_last(): void
    {
        foreach (['2027-03-01', '2027-01-15', null, '2027-02-10'] as $index => $date) {
            $metadata = ['artists' => [['name' => 'Nara', 'role' => 'primary']]] + ($date === null ? [] : ['release_date' => $date]);
            $id = $this->actingAs($this->artist, 'api')->postJson('/api/catalog/releases', ['type' => 'music', 'title' => "Release $index", 'metadata' => $metadata])->assertCreated()->json('data.id');
            CatalogRelease::whereKey($id)->update(['updated_at' => now()->subDays(10 - $index)]);
        }
        $titles = fn (string $query) => array_column($this->actingAs($this->admin, 'api')->getJson("/api/admin/catalog/releases?$query")->assertOk()->json('data'), 'title');
        $this->assertSame(['Release 1', 'Release 3', 'Release 0', 'Release 2'], $titles('sort=release_date'));
        $this->assertSame(['Release 3', 'Release 2', 'Release 1', 'Release 0'], $titles(''));
        // Customers ignore the admin-queue sort; unknown values are still rejected.
        $this->actingAs($this->artist, 'api')->getJson('/api/catalog/releases?sort=release_date')->assertOk();
        $this->getJson('/api/catalog/releases?sort=title')->assertUnprocessable();
        $this->actingAs($this->admin, 'api')->getJson('/api/admin/catalog/releases?sort=title')->assertUnprocessable();
    }

    public function test_lists_filter_by_artist_name_case_insensitively_and_customers_do_not_see_the_archive_by_default(): void
    {
        $ids = [];
        foreach (['Nara Pratama' => 'First', 'Budi 100%' => 'Second', 'nara & Co' => 'Third'] as $artist => $title) {
            $metadata = $this->metadata();
            $metadata['artists'] = [['name' => 'Someone', 'role' => 'primary'], ['name' => $artist, 'role' => 'performer']];
            $ids[$title] = $this->actingAs($this->artist, 'api')->postJson('/api/catalog/releases', ['type' => 'music', 'title' => $title, 'metadata' => $metadata])->assertCreated()->json('data.id');
        }
        $titles = fn (string $url) => collect($this->getJson($url)->assertOk()->json('data'))->pluck('title')->sort()->values()->all();
        $this->assertSame(['First', 'Third'], $titles('/api/catalog/releases?artist=NARA'));
        $this->assertSame(['Second'], $titles('/api/catalog/releases?artist='.urlencode('100%')));
        // Wildcards are literals: '%' only matches a name that really contains it, and '_' matches nothing.
        $this->assertSame(['Second'], $titles('/api/catalog/releases?artist='.urlencode('%')));
        $this->assertSame([], $titles('/api/catalog/releases?artist=_'));
        $this->assertSame(['First', 'Second', 'Third'], $titles('/api/catalog/releases?artist=someone'));
        $this->assertSame(['First', 'Third'], collect($this->actingAs($this->admin, 'api')->getJson('/api/admin/catalog/releases?artist=nara')->assertOk()->json('data'))->pluck('title')->sort()->values()->all());

        $this->actingAs($this->artist, 'api');
        CatalogRelease::whereKey($ids['Second'])->update(['status' => 'archived']);
        $this->assertSame(['First', 'Third'], $titles('/api/catalog/releases'));
        $this->assertSame(['Second'], $titles('/api/catalog/releases?status=archived'));
        $this->assertSame(['First', 'Third'], $titles('/api/catalog/releases?status=draft'));
        $this->assertCount(3, $this->actingAs($this->admin, 'api')->getJson('/api/admin/catalog/releases')->json('data'));
    }

    public function test_claiming_keeps_an_open_change_request_which_must_still_be_resolved_before_approving(): void
    {
        $id = $this->completeDraft()['id'];
        $this->postJson("/api/catalog/releases/$id/submit")->assertOk();
        $this->postJson("/api/catalog/releases/$id/change-requests", ['message' => 'Please fix the title.'])->assertOk();
        $this->actingAs($this->admin, 'api')->postJson("/api/admin/catalog/releases/$id/claim", ['version' => 1])->assertOk()
            ->assertJsonPath('data.status', 'under_review')->assertJsonPath('data.has_change_request', true);
        $this->postJson("/api/admin/catalog/releases/$id/status", ['status' => 'approved', 'version' => 1])->assertConflict();
        $this->postJson("/api/admin/catalog/releases/$id/status", ['status' => 'changes_requested', 'version' => 1, 'message' => 'Fix it.'])->assertOk()->assertJsonPath('data.has_change_request', false);
    }

    public function test_archiving_is_refused_while_a_change_request_is_open(): void
    {
        $id = $this->liveRelease();
        $this->actingAs($this->artist, 'api')->postJson("/api/catalog/releases/$id/change-requests", ['message' => 'Wrong cover.'])->assertOk();
        $this->actingAs($this->admin, 'api')->postJson("/api/admin/catalog/releases/$id/status", ['status' => 'archived', 'version' => 1])->assertConflict();
        $this->assertDatabaseHas('catalog_releases', ['id' => $id, 'status' => 'live']);
    }

    public function test_an_internal_note_is_saved_with_the_transition_or_not_at_all(): void
    {
        $id = $this->completeDraft()['id'];
        $this->postJson("/api/catalog/releases/$id/submit")->assertOk();
        $this->actingAs($this->admin, 'api')->postJson("/api/admin/catalog/releases/$id/status", ['status' => 'under_review', 'version' => 1])->assertOk();
        // A refused move leaves no orphan note.
        $this->postJson("/api/admin/catalog/releases/$id/status", ['status' => 'live', 'version' => 1, 'note' => 'QC: all ok'])->assertConflict();
        $this->postJson("/api/admin/catalog/releases/$id/status", ['status' => 'approved', 'version' => 9, 'note' => 'QC: all ok'])->assertConflict();
        $this->assertDatabaseMissing('catalog_activities', ['release_id' => $id, 'action' => 'internal_note']);
        $this->postJson("/api/admin/catalog/releases/$id/status", ['status' => 'approved', 'version' => 1, 'note' => str_repeat('a', 5001)])->assertUnprocessable()->assertJsonValidationErrors('note');
        $this->postJson("/api/admin/catalog/releases/$id/status", ['status' => 'approved', 'version' => 1, 'note' => "QC checklist\n- cover ok"])->assertOk()->assertJsonPath('data.status', 'approved');
        $this->assertDatabaseHas('catalog_activities', ['release_id' => $id, 'action' => 'internal_note', 'internal' => true, 'message' => "QC checklist\n- cover ok"]);
        $customerHistory = $this->actingAs($this->artist, 'api')->getJson("/api/catalog/releases/$id")->json('data.history');
        $this->assertNotContains('internal_note', array_column($customerHistory, 'action'));
    }

    public function test_status_filters_accept_one_value_or_a_comma_separated_group(): void
    {
        $draft = $this->draft()['id'];
        $waiting = $this->completeDraft()['id'];
        $this->postJson("/api/catalog/releases/$waiting/submit")->assertOk();
        $review = $this->completeDraft()['id'];
        $this->postJson("/api/catalog/releases/$review/submit")->assertOk();
        $this->actingAs($this->admin, 'api')->postJson("/api/admin/catalog/releases/$review/claim", ['version' => 1])->assertOk();
        $approved = $this->completeDraft()['id'];
        $this->actingAs($this->artist, 'api')->postJson("/api/catalog/releases/$approved/submit")->assertOk();
        $this->approve($approved);
        $ids = fn (string $query) => collect($this->actingAs($this->artist, 'api')->getJson("/api/catalog/releases?$query")->assertOk()->json('data'))->pluck('id')->sort()->values()->all();
        $this->assertSame(collect([$review, $approved])->sort()->values()->all(), $ids('status=under_review,approved'));
        $this->assertSame([$waiting], $ids('status=waiting_for_review'));
        $this->assertSame(collect([$draft, $waiting, $review, $approved])->sort()->values()->all(), $ids(''));
        $this->getJson('/api/catalog/releases?status=under_review,bogus')->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->getJson('/api/catalog/releases?status=')->assertOk();
        CatalogRelease::whereKey($approved)->update(['status' => 'archived']);
        $this->assertSame([$approved], $ids('status=archived'));
        $this->assertSame([$approved], $ids('status=archived,'.'live'));
        $this->assertSame(collect([$draft, $waiting, $review])->sort()->values()->all(), $ids(''));
        $this->assertCount(2, $this->actingAs($this->admin, 'api')->getJson('/api/admin/catalog/releases?status=under_review,waiting_for_review')->json('data'));
    }

    public function test_equal_release_dates_are_ordered_by_id_and_summaries_do_not_count_archived_releases(): void
    {
        foreach (['A', 'B', 'C'] as $title) {
            $this->actingAs($this->artist, 'api')->postJson('/api/catalog/releases', ['type' => 'music', 'title' => $title, 'metadata' => ['release_date' => '2027-05-01']])->assertCreated();
        }
        $ids = array_column($this->actingAs($this->admin, 'api')->getJson('/api/admin/catalog/releases?sort=release_date')->json('data'), 'id');
        $sorted = $ids;
        sort($sorted);
        $this->assertSame($sorted, $ids);

        $live = $this->liveRelease();
        $this->actingAs($this->artist, 'api')->getJson('/api/me/summary')->assertJsonPath('data.releases_live', 1);
        $this->actingAs($this->admin, 'api')->postJson("/api/admin/catalog/releases/$live/status", ['status' => 'archived', 'version' => 1])->assertOk();
        $summary = $this->actingAs($this->artist, 'api')->getJson('/api/me/summary')->json('data');
        $this->assertSame(0, $summary['releases_live']);
        $this->assertSame(0, $summary['releases_in_review']);
    }

    public function test_artist_filter_is_scoped_to_the_owner_and_to_release_level_artist_names_only(): void
    {
        $other = User::factory()->create(['is_plesconnect_user' => true, 'is_active' => true, 'role' => 'REGISTERED_USER']);
        $make = fn (User $owner, string $title, array $extra = []) => $this->actingAs($owner, 'api')->postJson('/api/catalog/releases', [
            'type' => 'music', 'title' => $title, 'metadata' => ['artists' => [['name' => 'Nara', 'role' => 'primary']]] + $extra,
        ])->assertCreated()->json('data.id');
        $mine = $make($this->artist, 'Mine');
        $theirs = $make($other, 'Theirs');
        $titles = fn (User $viewer, string $query) => collect($this->actingAs($viewer, 'api')->getJson("/api/catalog/releases?$query")->assertOk()->json('data'))->pluck('title')->all();
        $this->assertSame(['Mine'], $titles($this->artist, 'artist=nara'));
        $this->assertSame(['Theirs'], $titles($other, 'artist=nara'));
        $this->assertEqualsCanonicalizing(['Mine', 'Theirs'], array_column($this->actingAs($this->admin, 'api')->getJson('/api/admin/catalog/releases?artist=nara')->json('data'), 'title'));

        // Words that only appear in the label, a track title or a track artist are not artist matches.
        $this->actingAs($this->artist, 'api')->patchJson("/api/catalog/releases/$mine", ['metadata' => [
            'artists' => [['name' => 'Nara', 'role' => 'primary']], 'label' => 'Moonlight Records',
            'tracks' => [['id' => (string) Str::uuid(), 'title' => 'Sunrise Song', 'artists' => [['name' => 'Hidden Guest', 'role' => 'performer']], 'contributors' => [['name' => 'Secret Writer', 'role' => 'songwriter']]]],
        ]])->assertOk();
        foreach (['moonlight', 'sunrise', 'hidden guest', 'secret writer', 'primary'] as $term) {
            $this->assertSame([], $titles($this->artist, 'artist='.urlencode($term)), $term);
        }
        $this->assertSame(['Mine'], $titles($this->artist, 'artist=Nar'));
    }

    public function test_customer_sort_is_ignored_and_a_malformed_artists_value_does_not_break_the_filtered_list(): void
    {
        foreach (['2027-03-01' => 'Late', '2027-01-01' => 'Early'] as $date => $title) {
            $id = $this->actingAs($this->artist, 'api')->postJson('/api/catalog/releases', ['type' => 'music', 'title' => $title, 'metadata' => ['release_date' => $date, 'artists' => [['name' => 'Nara', 'role' => 'primary']]]])->assertCreated()->json('data.id');
            CatalogRelease::whereKey($id)->update(['updated_at' => now()->subDays($title === 'Late' ? 1 : 2)]);
        }
        $order = fn (string $query) => array_column($this->actingAs($this->artist, 'api')->getJson("/api/catalog/releases$query")->assertOk()->json('data'), 'title');
        $this->assertSame(['Late', 'Early'], $order(''));
        $this->assertSame($order(''), $order('?sort=release_date'));

        foreach (['Scalar' => 'Nara', 'Object' => ['name' => 'Nara'], 'Null' => null, 'Numbers' => [1, 2], 'Mixed' => ['Nara', ['name' => 'Nara']]] as $title => $artists) {
            $release = CatalogRelease::create(['user_id' => $this->artist->id, 'type' => 'music', 'title' => $title, 'status' => 'draft', 'metadata' => ['artists' => $artists]]);
            $this->assertNotNull($release->id);
        }
        $this->assertEqualsCanonicalizing(['Early', 'Late', 'Mixed'], $order('?artist=nara'));
        $this->assertCount(7, $order(''));
        $this->assertSame([], $this->actingAs($this->admin, 'api')->getJson('/api/admin/catalog/releases?artist=zzz')->json('data'));
    }

    private function completeDraft(?array $metadata = null): array
    {
        $metadata ??= $this->metadata();
        $id = $this->draft($metadata)['id'];
        $this->uploadMusic($id, $metadata['tracks'][0]['id']);

        return $this->getJson("/api/catalog/releases/$id")->assertOk()->json('data');
    }

    private function uploadMusic(string $id, string $track): void
    {
        $this->postJson("/api/catalog/releases/$id/assets", [
            'kind' => 'artwork', 'file' => UploadedFile::fake()->image('cover.png', 10, 10),
        ])->assertCreated();
        $this->postJson("/api/catalog/releases/$id/assets", ['kind' => 'audio', 'track_id' => $track, 'file' => $this->audio()])->assertCreated();
    }

    private function audio(): UploadedFile
    {
        $samples = str_repeat("\0", 176400);
        $wav = 'RIFF'.pack('V', 36 + strlen($samples)).'WAVEfmt '.pack('VvvVVvv', 16, 1, 2, 44100, 176400, 4, 16).'data'.pack('V', strlen($samples)).$samples;

        return UploadedFile::fake()->createWithContent('track.wav', $wav);
    }

    private function approve(string $id): void
    {
        $this->actingAs($this->admin, 'api')->postJson("/api/admin/catalog/releases/$id/status", ['status' => 'under_review', 'version' => 1])->assertOk();
        $this->postJson("/api/admin/catalog/releases/$id/status", ['status' => 'approved', 'version' => 1])->assertOk();
    }

    private function distributionData(): array
    {
        return ['version' => 1, 'provider' => 'onerpm', 'reference' => 'EXTERNAL-123', 'submitted_at' => now()->subMinute()->toIso8601String()];
    }
}
