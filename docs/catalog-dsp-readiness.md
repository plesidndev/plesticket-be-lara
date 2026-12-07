# Catalog: DSP readiness — implementation task

Close the gaps between what the PlesConnect catalog collects and what a
distributor (ONErpm) and the DSPs behind it (Spotify, Apple Music, YouTube)
need before a release can be delivered. Fourteen items, grouped into four parts.

> **Confirm against the distributor before shipping.** The requirements below
> are the common industry baseline, not a copy of ONErpm's form. Where a field
> name, option list or threshold differs from what ONErpm actually asks, follow
> ONErpm and note the deviation in `docs/catalog-api.md`. Thresholds live in
> `config/catalog.php` for exactly this reason.

---

## 0. Read first

| What | Where |
|---|---|
| Project conventions | `CLAUDE.md` (Model → Repository → Service → Controller, `ApiResponse`, FormRequests) |
| Catalog API contract | `docs/catalog-api.md` |
| Metadata validation | `app/Services/Catalog/CatalogMetadataRules.php` |
| Submit / completeness checks | `app/Services/Catalog/CatalogService.php` → `submit()`, `metadata()` |
| Upload validation | `app/Http/Requests/Catalog/CatalogUploadRequest.php`, `CatalogService::upload()` |
| `/api/catalog/options` | `app/Http/Controllers/Api/CatalogController.php` → `options()` |
| Admin export (ZIP + CSV/JSON) | `app/Services/Catalog/CatalogExportService.php` |
| Limits | `config/catalog.php` |
| Schema | `database/migrations/2026_09_07_000001_create_music_catalog_tables.php` |
| Tests | `tests/Feature/CatalogApiTest.php` |

How the metadata works today, which every change below must respect:

- `catalog_releases.metadata` is one JSON object. `PATCH` **replaces it
  whole**; `CatalogMetadataRules` validates it with an `array:` key whitelist,
  so **every new key must be added to the relevant whitelist** or it is
  rejected.
- `rules($complete = false)` is used on save (everything `sometimes`);
  `rules($complete = true)` on submit (required fields enforced). Keep that
  split: drafts must stay saveable half-filled.
- Cross-field rules that the validator cannot express go in
  `CatalogService::metadata()` under `if ($complete)`, next to the existing
  "primary artist" and "songwriter or composer" checks.
- `type` is `music` (release + `tracks[]`) or `music_video` (fields directly on
  `metadata`). The existing `foreach (['metadata', 'metadata.tracks.*'] ...)`
  loop is how track-level fields are mirrored onto video metadata — reuse it.
- Submitted snapshots (`catalog_submissions.snapshot`) are immutable. Never
  re-validate or migrate them.

---

## Part A — Rights and publishing (high priority)

Conditional required/accepted rules below apply only on submit; saves validate
provided field types while allowing incomplete cover/publishing/sample details.

### A1. Cover vs. original

Per track (music) and on `metadata` (music video):

| Key | Type | Save | Submit |
|---|---|---|---|
| `origin` | `original` \| `cover` \| `public_domain` | sometimes | required |
| `original_artist` | string ≤255 | sometimes, nullable | `required_if:origin,cover` |
| `original_title` | string ≤255 | sometimes, nullable | `required_if:origin,cover` |
| `cover_license_confirmed` | boolean | sometimes | `accepted_if:origin,cover` |

For a cover, the track's songwriter/composer credits must name the **original**
writers. Add that sentence to the docs; it is not machine-checkable.

### A2. Publisher

Per track (music) and on `metadata` (music video):

| Key | Type | Save | Submit |
|---|---|---|---|
| `publishing` | `none` \| `self` \| `publisher` | sometimes | required |
| `publisher_name` | string ≤255 | sometimes, nullable | `required_if:publishing,publisher` |

`none` = the writers have no publisher and do not administer publishing
themselves; `self` = self-published. Keep the labels explicit in `/options`
because creators confuse the two.

### A3. Samples and remixes

Per track (music) and on `metadata` (music video):

| Key | Type | Save | Submit |
|---|---|---|---|
| `contains_samples` | boolean | sometimes | required |
| `samples_cleared` | boolean | sometimes | `accepted_if:contains_samples,true` |
| `samples_note` | string ≤2000 | sometimes, nullable | optional — what was sampled |
| `is_remix` | boolean | sometimes | required |

When `is_remix` is true, submit requires at least one contributor with role
`remixer` (new role, see B3) — enforce in `CatalogService::metadata()`.

### A4. Legal names for writers

Add `legal_name` (string ≤255, nullable) to the person shape in
`CatalogMetadataRules::people()` — whitelist and rule. It applies to every
people list, but is only **required on submit** for contributors whose role is
`songwriter`, `composer` or `lyricist` (Spotify and Apple credit writers by full
legal name, not stage name). Enforce in `CatalogService::metadata()` with an
error per offending entry, e.g.
`metadata.tracks.0.contributors.1.legal_name`.

`name` stays the display/credit name. Do not rename or repurpose it.

---

## Part B — Credits detail (medium priority)

### B1. Performer instrument

Add `instrument` (string ≤100, nullable) to the person shape. Required on
submit when `role` is `performer` (enforce in `metadata()`). Free text, but
expose a suggestion list in `/options` as `performer_instruments`
(e.g. `vocals`, `backing_vocals`, `guitar`, `bass`, `drums`, `keyboards`,
`piano`, `synthesizer`, `strings`, `brass`, `percussion`, `programming`).

### B2. Label fallback

`label` stays optional for the creator, but a delivered release always needs a
label line. On **submit**, if `label` is empty, set it to the `name` of the
first `primary` release artist before saving the snapshot, and record
`'label_defaulted' => true` in the submit activity's `context` so the reviewer
can see it was not typed by the creator. Document this in `catalog-api.md`.

### B3. More contributor roles

Add to the contributor role lists (both release-level and track-level):
`remixer`, `arranger`, `mixing_engineer`, `mastering_engineer`.
Video contributors keep `director` in addition. Expose the role lists in
`/options` as `artist_roles`, `contributor_roles` and
`video_contributor_roles` so the dashboard stops hardcoding them.

---

## Part C — Automatic technical checks

### C1. Audio specification (WAV / FLAC)

On audio upload, read the file header in PHP — **do not add ffmpeg/ffprobe**;
the Docker image does not ship it and a dependency needs approval. Both
formats are cheap to parse:

- **WAV:** RIFF → `fmt ` chunk: format tag, channels, sample rate, bits per
  sample. Handle `WAVE_FORMAT_EXTENSIBLE` (0xFFFE; real format in the
  sub-format GUID). Duration = `data` chunk size ÷ (sample rate × channels ×
  bytes per sample). Walk chunks by size; do not assume `fmt ` sits at offset 12.
- **FLAC:** `fLaC` marker → `STREAMINFO` block: sample rate (20 bits),
  channels − 1 (3 bits), bits per sample − 1 (5 bits), total samples (36 bits).
  Duration = total samples ÷ sample rate.

Put the parser in `app/Services/Catalog/AudioInspector.php` returning a small
typed data object (`sample_rate`, `bit_depth`, `channels`, `duration_seconds`,
`codec`). Store it on the asset in a new nullable JSON column
`catalog_assets.technical` (new migration; do not edit the old one).

Reject the upload with 422 when (thresholds in `config/catalog.php` under
`audio`):

| Check | Default |
|---|---|
| header unreadable / not PCM WAV or FLAC | reject |
| `sample_rate` < `audio.min_sample_rate` | 44100 |
| `bit_depth` < `audio.min_bit_depth` | 16 |
| `channels` not in `audio.allowed_channels` | `[2]` |
| `duration_seconds` < `audio.min_duration_seconds` | 1 |

Return `technical` on the asset in the release details resource and include it
in the submit snapshot's asset manifest (the `->only([...])` list in
`submit()`), so the export carries it.

Video stays a manual check; note that in the docs.

### C2. Release-type rules

On submit, for `music` releases, check track count and durations from C1
against config (`catalog.release_types`). Common DSP baseline — **verify with
ONErpm** before finalising:

| Type | Rule |
|---|---|
| `single` | 1–3 tracks, each < 10 min, total < 30 min |
| `ep` | 4–6 tracks with total < 30 min, **or** 1–3 tracks where at least one is ≥ 10 min and total < 30 min |
| `album` | 7+ tracks, **or** total ≥ 30 min |

Error key: `metadata.release_type`, with a message that states the rule and the
release's actual count/duration.

If any track's audio has no `technical` data (uploaded before this change),
skip the rule and do not block — C4 fills those in.

### C3. Artwork colour space

Extend artwork upload validation:

- **JPEG:** `getimagesize()` → `channels` must be 3 (RGB). Reject 4 (CMYK) and
  1 (greyscale).
- **PNG:** IHDR colour type (byte 25) must be 2 (RGB) or 6 (RGBA). Reject
  greyscale and palette.

Message must say *why* ("Artwork must be RGB; this file is CMYK.").
Implement as a custom validation rule in `app/Rules/` used by
`CatalogUploadRequest`.

### C4. Backfill existing audio

Artisan command `catalog:inspect-audio` that runs C1's inspector over current
audio assets with `technical IS NULL` and stores the result. It must **not**
reject or delete anything already uploaded: if a file fails the thresholds,
store readable technical data, log the violations and print them. Unreadable files
stay null and are logged. Idempotent; safe to re-run.

---

## Part D — Surfacing it

### D1. `/api/catalog/options`

Add: `origins`, `publishing`, `artist_roles`, `contributor_roles`,
`video_contributor_roles`, `performer_instruments`, the `audio` thresholds
under `uploads.audio`, and `release_type_rules` (from config). Keep every
existing key unchanged.

### D2. Admin export

`CatalogExportService` flattens the snapshot generically, so new keys reach
`metadata.csv` on their own — verify that with a test rather than assuming.
For new submissions (`readiness_version: 1`), update `README.txt` in the ZIP;
keep the previous README for old snapshots: technical audio specs are now checked
at upload; video specs, rights and cover licensing still need human review.

### D3. Docs

Update `docs/catalog-api.md`:

- Music example JSON with the new keys.
- "Submission requires…" paragraph.
- New fields and role lists in "Additional metadata".
- Upload section: audio thresholds, RGB artwork.
- Label fallback (B2).
- Fix the stale line under "Access and response format": admin endpoints are
  gated by the `catalog.view` permission (`routes/api.php`), not "an active
  `SUPER_ADMIN` account".

---

## Compatibility rules

- Saving an existing draft that lacks the new keys must keep working.
- Releases already in `waiting_for_review` or later are **not** re-validated.
  New rules bite on the next (re)submit only.
- Old submission snapshots and their exports stay as they were.
- No change to the response shape of existing keys.

---

## Tests (`tests/Feature/CatalogApiTest.php`, plus a unit test for the inspector)

At minimum:

- Draft save without any new keys still returns 200.
- Submit fails with a field-keyed 422 for each of: missing `origin`; cover
  without `original_artist`/`original_title`/licence; missing `publishing`;
  `publisher` without `publisher_name`; samples not cleared; remix without a
  `remixer`; writer without `legal_name`; performer without `instrument`.
- Submit with empty `label` stores the first primary artist and logs
  `label_defaulted`.
- Audio: valid 16-bit/44.1 kHz stereo WAV accepted and `technical` stored;
  22.05 kHz, 8-bit, mono, and a non-audio file renamed `.wav` rejected; FLAC
  STREAMINFO parsed correctly; `WAVE_FORMAT_EXTENSIBLE` parsed correctly.
  Build real header bytes in a test helper — `UploadedFile::fake()->create()`
  produces empty content and will not exercise the parser.
- Release-type rules: a 4-track "single" rejected; a valid single, EP and album
  accepted; a release with legacy audio (no `technical`) not blocked.
- Artwork: CMYK JPEG and greyscale PNG rejected; RGB JPEG and RGBA PNG accepted.
- `/options` contains the new keys.
- Export CSV contains the new fields.
- `catalog:inspect-audio` fills `technical` and does not delete a failing file.

Run `php artisan test` and keep the whole suite green.

---

## Dashboard follow-up (separate repo: `plesconnect-dashboard-lara`)

Do this after the API ships, as a separate change in that repo, following its
own `CLAUDE.md` (domain modules, Actions, typed `Data/` objects; it consumes
this API and owns no catalog models):

- Creator release wizard (`resources/js/catalog.js` and its views): inputs for
  A1–A3 per track, `legal_name` on writers, `instrument` on performers, the new
  roles. Read option lists from `/api/catalog/options`, not hardcoded arrays.
  Show upload errors from C1/C3 as returned.
- Show each track's duration and audio spec after upload.
- Admin review screen: show the new fields, the `label_defaulted` flag, and the
  per-track `technical` data.
- Add the new strings to both `lang/id` and `lang/en`.

## Out of scope

- Calling a distributor API — delivery stays manual.
- Assigning UPC/ISRC — stays optional; the distributor assigns them.
- Automated video spec checks (needs ffprobe — ask first).
- Royalty splits / payee data.
