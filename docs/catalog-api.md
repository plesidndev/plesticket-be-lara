# PlesConnect catalog API

The catalog supports music releases (single, EP, album) and music videos.
PlesConnect accepts and reviews submissions; admins manually deliver them to a
distribution partner and record progress. No distributor API is called.

## Access and response format

All endpoints require `Authorization: Bearer <platform JWT>`.
Customer endpoints require an active `users.is_plesconnect_user` account, regardless
of `is_organizer`. Admin endpoints require an active staff account with `catalog.view` permission
(`SUPER_ADMIN` bypasses permission checks).
Customer queries are owner-scoped, including files and historical submissions.
Another customer's release/file returns 404. Inactive accounts receive 403.

Normal responses use `{status, message, data}`. Lists also include
`meta: {total, page, limit, pages}`. Validation failures return 422 with an
`errors` object keyed by field path. Locked edits, stale submission versions,
and invalid status transitions return 409. Rate limiting returns 429.

## Customer endpoints

Paths below are relative to `/api/catalog`.

| Method | Path | Purpose |
|---|---|---|
| GET | `/options` | Types, statuses, genres, languages, destinations, upload constraints |
| GET | `/releases` | Own catalog; filter by `type`, `status` (one value or a comma-separated list such as `under_review,approved`), `search`, `artist`, `has_change_request` (0/1), `page`, `limit` (1–100). Archived releases are left out unless `status=archived` is requested |
| POST | `/releases` | Create a draft; requires `type` and `title` |
| GET | `/releases/{id}` | Draft metadata, current assets, submission versions, visible history, store statuses |
| PATCH | `/releases/{id}` | Save title and/or metadata while editable |
| DELETE | `/releases/{id}` | Delete an unsubmitted draft and its files |
| POST | `/releases/{id}/assets` | Multipart upload: `kind`, `file`, and `track_id` for audio |
| GET | `/releases/{id}/assets/{assetId}` | Authenticated original file download |
| DELETE | `/releases/{id}/assets/{assetId}` | Remove a current draft asset; retain historical originals |
| POST | `/releases/{id}/submit` | Validate completeness and save an immutable submission version |
| POST | `/releases/{id}/change-requests` | `{ "message": "Please let me correct the title." }` |
| GET | `/releases/{id}/submissions/{version}` | Exact metadata and asset manifest for that version |

Create returns 201. Asset uploads return 201 and the updated release including
the new asset ID. Other successful mutations return 200.

## Music example

```json
{
  "type": "music",
  "title": "Langit Baru",
  "metadata": {
    "release_type": "single",
    "artists": [{"name": "Nama Artis", "role": "primary"}],
    "primary_genre": "pop",
    "language": "id",
    "label": "Ples Music",
    "copyright_year": 2026,
    "copyright_owner": "Nama Pemilik",
    "recording_year": 2026,
    "recording_owner": "Nama Pemilik",
    "release_date": "2026-10-15",
    "territories": ["WORLD"],
    "stores": ["spotify", "apple_music"],
    "rights_confirmed": true,
    "tracks": [{
      "id": "5698fdb4-783a-4d67-80f6-90b4076f5a32",
      "title": "Langit Baru",
      "artists": [{"name": "Nama Artis", "role": "primary"}],
      "contributors": [{"name": "Nama Penulis", "role": "songwriter", "legal_name": "Nama Lengkap Penulis"}],
      "language": "id",
      "explicit": "no",
      "ai_usage": "human_no_ai",
      "instrumental": false,
      "origin": "original",
      "publishing": "none",
      "contains_samples": false,
      "is_remix": false
    }]
  }
}
```

An incomplete draft may start with only `type` and `title`. When included,
`metadata` **replaces the entire metadata object**; it is not a recursive patch.
Send the full current metadata when saving a wizard step. `type` is immutable.
Array order is the track order. Generate and keep a UUID for each track; upload
its audio using the same `track_id`. Removing a track retires its current audio.

Submission requires all fields shown above except the optional ones listed under
"ONErpm form alignment" below. The release needs a primary artist and `label`; each
track needs a songwriter. Artwork and audio
for every track must be uploaded. Rights confirmation must be accepted.
All selected assets must still exist in storage. Conditional rights declarations and
musician credit details are required only at submit; incomplete drafts remain saveable.

`label` is required on submit. Snapshots created before this change were saved
with the primary artist's name as a defaulted label (`context.label_defaulted`);
those records are unchanged.

## ONErpm form alignment (Phase 1, branch `feat/onrpm-flow`)

The metadata JSON shape is unchanged (`artists`, `tracks[].contributors` with `name`/`role`/`instrument`);
vocabularies and rules changed so the wizard matches the ONErpm upload form.

**Vocabulary** (`/options` lists the current values)

| Field | Values |
|---|---|
| `ai_usage` | `human_no_ai`, `human_ai_assisted`, `human_partially_ai`, `fully_ai` |
| `explicit` | `no`, `yes` (`clean` is rejected on save and submit) |
| Artist role | `primary`, `performer`, `featuring`, `remixer` |
| Track credit role | `songwriter`, 14 producer/engineer roles (`arranger`, `assistant_producer`, `co_producer`, `cover_designer`, `designer`, `engineer`, `executive_producer`, `illustrator`, `mastering_engineer`, `mixing_engineer`, `photographer`, `producer`, `production_assistant`, `recording_engineer`), `musician`. `/options.contributor_role_groups` groups them as `songwriter`, `producer_engineer`, `musician`. A contributor `remixer` is still accepted but is not listed. |
| `pricing_tier` | `LOW`, `MID`, `HIGH`, `CUSTOM` (case-insensitive on input, stored upper-case) |
| `short_clips` | boolean (TikTok/ringtone short clips) |
| `territories` | exactly one region code: `WORLD`, `US`, `CA`, `MX`, `LATAM`, `BR`, `EUROPE`, `ANZ`, `JP`, `PAN_ASIA`, `AFRICA` |

**Credits.** A `musician` requires `instrument`, which must be an active `catalog_instruments` entry
(resolved by code or name, case-insensitively, and stored as the code). Each track needs at least one
`songwriter`. `legal_name` is optional for music (still required for `music_video` writer credits).
`/options.instruments` replaces the removed `performer_instruments` suggestion list.

**Submit requirements.** `label` is required (no longer defaulted to the primary artist, and no
`label_defaulted` audit flag). `copyright_owner` and `recording_owner` are optional; exports fall back to
`label`. `tracks[].artists` is optional (additional artists beyond the album-level `artists`); a primary
artist is required only in `metadata.artists`. For music, `origin`, `publishing`, `contains_samples`,
`is_remix`, `original_release_date`, `release_time`, `preorder*` and `legal_name` stay accepted but are
optional. Track `title` is at most 200 characters. When a track has `instrumental: true`, `language` and
`lyrics` are optional; otherwise `language` is required.

**Legacy values.** On save these are mapped, never rewriting submission snapshots: `ai_usage`
`none`/`assisted`/`generated` become `human_no_ai`/`human_ai_assisted`/`fully_ai`; artist role `featured`
becomes `featuring`; contributor roles `composer`/`lyricist` become `songwriter` and `performer` becomes
`musician` (instrument kept); a `pricing_tier` that differs from an allowed value only by case is upper-cased.
Editable releases are returned with the same mapping applied. Submission snapshots are returned as stored.

**Older drafts stay editable.** `PATCH` replaces the whole metadata, so on a draft save a value that is
identical to the one already stored is accepted even if it is no longer valid (an inactive territory, `clean`,
a title over 200 characters, free-text pricing, an unknown instrument). New or changed values must be valid.
Submission is always strict, so such drafts must be corrected before they can be submitted.

**Stores.** `catalog_dsps.group` (nullable: `essentials`, `neighbouring_rights`, `ringtone`) is returned on
every DSP entry and is editable with `PATCH /api/admin/catalog/dsps/{code}`. `/options.store_groups` lists the
values. ONErpm's 38 stores (32 Essentials, 2 Neighbouring Rights, 3 Ringtone Stores, plus Lissen, which has no group) are seeded music-only; existing destinations gain a group only if they have none.

**Export.** The admin ZIP now also contains `metadata.xlsx`: one row per track, columns in ONErpm form order
(album info, track, distribution preferences), release-level values repeated on each row. It is built from the
immutable submission snapshot. Every value is a string cell, so UPC/ISRC keep leading zeros and values starting
with `=`, `+`, `-` or `@` are shown as written and never evaluated. `metadata.json` and `metadata.csv` are
unchanged (the CSV still prefixes such values with `'`). Timezone and territory use the labels frozen in the snapshot.

**Seeding and deploy.** Run `php artisan migrate` (adds `catalog_instruments`, `catalog_secondary_genres`,
`catalog_dsps.group`, plus two one-time data migrations: the 11 region codes replace the country territories, and
the 37 ONErpm timezone entries replace the IANA list; superseded rows are deactivated, never deleted) and then
`php artisan db:seed --class=CatalogMasterDataSeeder`. Seeders read the ONErpm form options from
`database/data/onerpm-options.json`; replace that file to re-seed from a newer read. They are additive: they match
by code or by name (ignoring case and punctuation), never rename, reorder or reactivate existing rows, and keep
older starter entries (e.g. Dangdut) active. Seeded: 174 main genres, 413 secondary genres, 47 languages and
357 instruments (plus the earlier 12).

**Secondary genre.** `metadata.secondary_genre` now validates against its own master, `secondary_genres`
(`GET /api/catalog/secondary_genres`, admin routes as for genres; `/options.secondary_genres`). A secondary genre
already saved on a draft is tolerated unchanged.

**Timezone.** ONErpm offers 37 GMT-offset entries, e.g. `(GMT +7:00) Bangkok, Hanoi, Jakarta`. Each is stored as one
representative IANA code (that entry is `Asia/Jakarta`, the default) and named with ONErpm's label.

**New music drafts** start with `metadata.stores` set to every active music store when the request supplies none;
music videos are unchanged. Track `artists` may be `[]` (no additional artists); `metadata.artists` still needs a
primary artist.

## Music video differences

Use `type: "music_video"`. Omit `release_type` and `tracks`. Supply
`contributors`, `explicit`, `ai_usage`, `instrumental`, `origin`, `publishing`,
`contains_samples`, and `is_remix` directly in metadata. The same conditional
rights and contributor requirements apply.
At least one songwriter and a video file are required.
Select destinations from `video_stores` in `/options`; music destinations are
not accepted for video releases. Artwork is optional for video submissions.

## Additional metadata

Optional release fields: `various_artists` (boolean), `secondary_genre`,
`contributors`, `upc` (12 or 13 digits), `version` (version subtitle),
`original_release_date`, `release_time` (`HH:mm`), `timezone` (required when time
is provided), `preorder`, `preorder_date` (required for preorder and before release),
`no_preorder_preview`, `short_clips` (boolean), and `pricing_tier`.
Original release date cannot be after the requested release date.

Territories use exactly one ONErpm region code (see below).
Genres, languages, territories, and timezones use active master-data codes (see below).
Pricing is one of `LOW`, `MID`, `HIGH`, `CUSTOM`.

Optional track fields: `version`, `lyrics`, `isrc`, `preview_start_seconds`.
Video metadata also accepts `lyrics` and `isrc`.
ISRC format is 12 uppercase characters without hyphens, e.g. `IDABC2600001`.
Use strings for UPC/ISRC identifiers to preserve leading zeros.
Explicit values: `no`, `yes`. AI declaration: `human_no_ai`, `human_ai_assisted`,
`human_partially_ai`, `fully_ai`.
These are PlesConnect declarations for admin review, not a promise of identical
partner terminology.

Artist roles: `primary`, `performer`, `featuring`, `remixer`. Contributor roles:
`songwriter`, the 14 producer/engineer roles, and `musician`; video release
contributors also support `director`.
Music release-level credits retain their existing `director` support for compatibility.
People may include `spotify_url` and `apple_music_url` (HTTPS), `legal_name`
(nullable string, max 255), and `instrument` (nullable string, max 100).
On submit, every `musician` requires `instrument` (an active instrument master code),
including optional release contributors; for `music_video`, songwriter credits also
require a full `legal_name`. `name` remains the display/credit name.

Track fields (direct metadata fields for video):

| Field | Values / requirement at submit |
|---|---|
| `origin` | `original`, `cover`, `public_domain` (optional for music, required for video) |
| `original_artist`, `original_title` | Nullable strings, max 255; required for covers |
| `cover_license_confirmed` | Boolean; must be true for covers |
| `publishing` | `none` (no publisher and no writer administration), `self` (self-published), `publisher` (optional for music, required for video) |
| `publisher_name` | Nullable string, max 255; required for `publisher` |
| `contains_samples` | Boolean (optional for music, required for video) |
| `samples_cleared` | Boolean; must be true when samples are present |
| `samples_note` | Optional nullable string, max 2000 |
| `is_remix` | Boolean (optional for music, required for video); true requires a `remixer` among the artists or contributors |

For covers, songwriter credits must name the original writers. Reviewers
must verify this and the licensing evidence; a declaration does not establish rights.
`/options` provides `origins`, labeled `publishing` entries (`value`, `label`),
`artist_roles`, `contributor_roles`, and `video_contributor_roles`.
Up to 100 tracks and 50 people per credits list are supported.

## Uploads and storage

Upload **one original file per multipart request**:

```text
POST /api/catalog/releases/{id}/assets
kind=audio
track_id=5698fdb4-783a-4d67-80f6-90b4076f5a32
file=<binary WAV or FLAC>
```

Audio: WAV/FLAC, maximum 500 MiB by default. Video: MP4/MOV, maximum 2 GiB.
Artwork: JPG/PNG, square (1:1), at least `catalog.min_artwork_px` pixels per side (default 3000, `CATALOG_MIN_ARTWORK_PX`; ONErpm's requirement), maximum 35 MiB. The minimum is returned as `/options.uploads.artwork.min_pixels`. A cover that is not square or is too small returns 422 under `errors.file`. The pixel size is stored with the cover (`technical.width`/`height`), and submit also checks the current cover (measuring the stored file for covers uploaded before sizes were stored) and returns `errors['assets.artwork']` when it is below the minimum.
The API checks detected MIME, extension, size, and artwork dimensions. Artwork
must be RGB JPEG (3 channels) or RGB/RGBA PNG (colour type 2/6). CMYK, greyscale,
and palette images return a field-keyed 422 explaining the colour-space issue.

Audio headers must declare PCM WAV or FLAC, at least 44,100 Hz, at least 16 bits,
2 channels, and at least 1 second. WAV extensible PCM is supported. Limits live in
`config/catalog.php` under `audio` and are returned in `/options` under
`uploads.audio`, alongside the existing `extensions` and `max_kb` keys.
Invalid headers and threshold failures return 422 under `errors.file`.
Asset details and new submission manifests include nullable `technical`:
`sample_rate`, `bit_depth`, `channels`, `duration_seconds`, `codec` (`pcm` or `flac`).
These are header checks, not a full decode or certification of the media payload.
Video codec, bitrate, frame rate and duration, plus creative suitability, rights,
and cover licensing remain manual review checks.

Music submission checks release type against configurable `catalog.release_types`,
also exposed as `/options.release_type_rules`:

- Single: 1–3 tracks, each <600 seconds, total <1800 seconds.
- EP: 4–6 tracks, or 1–3 tracks with at least one ≥600 seconds; total <1800 seconds.
- Album: at least 7 tracks or total ≥1800 seconds.

Failures use `metadata.release_type` and report the rule and actual count/duration.
If any track has legacy audio without technical data, this check is skipped.
These thresholds and declarations are provisional PlesConnect defaults; confirm
ONErpm's current requirements before shipping and document any deviations here.

After migrating, `php artisan catalog:inspect-audio` backfills current audio with
null `technical` using streamed temporary files (including remote private disks).
Readable results are saved even below current thresholds, with violations logged
and printed. Unreadable/missing files are logged and left null. No files are deleted
or rejected; reruns skip already inspected assets. Existing submitted releases are
not revalidated, and snapshots are never rewritten. New submissions include
`readiness_version: 2` (version 1 on earlier submissions); older snapshots retain their previous export README.

Uploading another file of the same kind/track replaces the current draft asset
but retains the original for historical submissions. Asset paths and storage
credentials are never returned. Files use the private `catalog` disk by default;
do not expose `storage/app/catalog` through `storage:link` or a public bucket.
`CATALOG_DISK` can select another configured **private** disk.
Downloads require authentication and return attachment responses; fetch them as
blobs when displaying a player in a frontend that authenticates with bearer headers.

## Review and distribution

```text
draft -> waiting_for_review -> under_review -> approved
approved -> processing_distribution -> scheduled -> live
```

`waiting_for_review`/`under_review` can move to `changes_requested` or `rejected`.
Approved, processing, and scheduled releases can also be returned for corrections
or rejected. Live releases can be returned for corrections or archived.
`archived` (not editable) can be restored to `live` by an admin; neither move needs a message, and the store delivery records are left as they were. A release that ONErpm rejects after it was sent (`processing_distribution` or `scheduled`) goes back to `changes_requested` with a required public message and optional `fields`, so the creator can fix and resubmit. `rejected` stays an admin-only terminal state for policy violations.
`changes_requested -> waiting_for_review` happens when the owner resubmits.
Rejected releases are terminal in this version of the API.

Only `draft` and `changes_requested` allow metadata or file changes. A user
change request adds a visible history entry; it does not unlock the release.
The admin must return it to `changes_requested`. Each resubmission increments
`version`, preserves earlier snapshots/files and internal audit events, and creates
a fresh set of per-store delivery records. The previous distribution record remains
in the admin audit; the current distribution record is cleared for the new version.

Change requests set `has_change_request=true` and appear in the admin queue using
`?has_change_request=1`. Duplicate requests return 409. While a request is open,
the admin must return the release for corrections or reject it before advancing
distribution; this clears the flag and preserves the request in history.

## Admin endpoints

Paths below are relative to `/api/admin/catalog/releases`.

| Method | Path | Body / purpose |
|---|---|---|
| GET | `/` | Queue with customer filters plus `assigned_admin_id`. `sort=release_date` orders by the requested release date, nearest first, undated last, ties by id; the default is most recently updated. Unknown sort values return 422; customer lists accept but ignore `sort`. `artist` matches release-level `metadata.artists[].name` case-insensitively (substring; `%` and `_` are literal; PostgreSQL in production, SQLite in tests). Matching is case-insensitive for ASCII letters and best-effort for other scripts, which depends on the database collation. Releases whose `artists` value is not a list are simply not matched |
| POST | `/{id}/claim` | `version`. Atomically assigns the calling admin and moves `waiting_for_review` to `under_review`, with an internal `assigned` and a `status_changed` entry. An open customer change request is kept (the release must still be returned or rejected before it can advance). 409 if the release is not waiting for review, the version is stale, or another admin holds the assignment |
| GET | `/{id}` | Full detail, owner ID, assignment, internal distribution, audit, allowed transitions |
| PATCH | `/{id}/assignment` | `assigned_admin_id`: active staff ID or null |
| POST | `/{id}/status` | `status`, `version`, optional public `message`, `fields`, and an optional internal `note` (max 5000) that is saved in the same transaction as the move, so a refused move leaves no note. Archiving, like any advance, is refused with 409 while a customer change request is open |
| POST | `/{id}/notes` | `message`: internal-only note |
| PUT | `/{id}/distribution` | Save manual partner submission details |
| PUT | `/{id}/stores/{store}` | `version`, `status`, `url` (required for live) |
| POST | `/{id}/stores/live` | `version`. Marks every selected store live, except those recorded as `removed` or `failed`; no URL needed |
| GET | `/{id}/assets/{assetId}` | Download original asset |
| GET | `/{id}/submissions/{version}` | Saved submission |
| GET | `/{id}/submissions/{version}/export` | ZIP of metadata JSON/CSV and original files |

Status, distribution, and store updates require the current submission `version`;
a stale version returns 409. Invalid transitions also return 409.
Assignment is for team coordination; any active staff account with `catalog.view` can operate a release.
Customers cannot filter by internal assignment.

Correction example:

```json
{
  "version": 1,
  "status": "changes_requested",
  "message": "Please correct the artwork and title.",
  "fields": [{"field": "title", "message": "Match the title on the cover."}]
}
```

A public `message` is required for corrections and rejection. Keep partner names
and operational details in `/notes`, not public messages.

After manually submitting the approved package, record:

```json
{
  "version": 1,
  "provider": "onerpm",
  "reference": "partner-release-id",
  "url": "https://dashboard.onerpm.com/",
  "submitted_at": "2026-09-07T10:00:00+07:00",
  "notes": "Entered and uploaded by our team.",
  "upc": "012345678901",
  "isrcs": [{"track_id": "5698fdb4-783a-4d67-80f6-90b4076f5a32", "isrc": "IDABC2600001"}]
}
```

Then transition to `processing_distribution`. The partner reference is required
before this transition. This endpoint replaces the internal distribution object.
For videos use optional `video_isrc`; music `isrcs` must reference existing tracks.
Only generated identifiers (`upc`, `isrcs`, `video_isrc`) are exposed to customers
in `identifiers`; partner references, links, notes, assignments, and internal audit
never appear in customer responses.

Store statuses: `pending`, `processing`, `scheduled`, `live`, `failed`, `removed`.
A release can become `live` only after every selected store is confirmed live.
Before then the customer still sees individual live stores and their links.
Removing/failing a store after a release is live returns the aggregate release
status to `processing_distribution`. Dates do not automatically mark anything live.

Exports always use the selected immutable submission version, verify file SHA-256
hashes, and include metadata.xlsx, metadata.csv, metadata.json, README.txt, and original assets.
They require PHP's zip extension and temporary disk space for staged assets plus
the archive. Temporary export files are deleted after the response is sent.

## Installation and operational boundaries

Revenue money math needs PHP's `bcmath` extension (`ext-bcmath` in composer.json). The Docker image installs it, so
**rebuild the image** (`docker compose build`) before deploying this version; native hosts must enable it.

Run `php artisan migrate`, `php artisan db:seed --class=CatalogMasterDataSeeder`,
and `php artisan config:clear` using PHP compatible with
the installed Laravel dependencies (this implementation was tested on PHP 8.5).
The catalog migrations add thirteen `catalog_*` tables and do not change existing
users/events. The master-data seeder adds starter entries without overwriting
admin edits or reactivating disabled entries.

For native PHP hosting, configure `upload_max_filesize`, `post_max_size`, web-server
body limits, and request timeouts to accommodate the configured catalog limits.
The repository includes `docker/catalog.ini` and an Nginx catalog upload limit;
rebuild the container to apply those settings. Ensure the Docker PHP version also
meets the installed Composer platform requirements before deploying.

The initial API uses direct uploads and synchronous exports. It does not yet offer
resumable uploads, automatic transcoding/video inspection, external status
sync, royalty accounting, payouts, or takedown execution. Plan temporary storage and
proxy timeouts for large video exports. Media is retained for submission history;
retention and storage quotas should be defined operationally.

Review feedback is available in the release's visible `history`; the frontend should
refresh it to display corrections and progress. No outbound email notifications or
automated partner submissions are sent by this module.


## Revenue reports, ledger and artist shares (admin)

Paths are under `/api/admin/catalog/revenue`. Reading needs `catalog.view`; every change needs `catalog.manage`.
Customers have no access. All money is returned as decimal **strings** in USD (ten decimals for report rows,
two for shares); it is computed in PHP with bcmath, never with floats or SQL sums.

| Method | Path | Body / purpose |
|---|---|---|
| POST | `/imports` | multipart `file` (`.xlsx`) and `accounted_month` (`YYYY-MM`). Parses, matches and keeps a **preview**; nothing reaches the ledger. 201 with the preview |
| GET | `/imports` | List; filters `status`, `accounted_month`, `page`, `limit` |
| GET | `/imports/{id}` | Totals, `store_totals` (Gross/Net per store), `summary_net` and `summary_net_source` (`sheet` or `admin`), `difference`, match counts, `blockers`, `ready_to_post` |
| GET | `/imports/{id}/lines` | Rows with Gross, Net, fees and ONErpm share; `filter=unmatched|matched|ignored`, `page`, `limit` (1–200) |
| PATCH | `/imports/{id}/lines/{line}` | `release_id` + `track_id` to map (the track must belong to the release, which must not be a draft), or `ignore: true`. With `apply_to_similar: true` (default **false**) the choice also applies to the other unmatched rows with the same ISRC, UPC and title (a blank or punctuation-only title is never similar); `also_updated` lists them. Preview only |
| PATCH | `/imports/{id}` | `summary_net`: enter or correct the Summary Net total. Preview only |
| POST | `/imports/{id}/post` | Post to the ledger (see below). 409 if already posted or discarded |
| DELETE | `/imports/{id}` | Discard a preview: deletes the stored file, then its rows. If the file cannot be deleted the import stays a preview and the call returns 503, so it can be retried. 409 once posted |
| GET | `/accounts?search=` | Up to 20 accounts that own a release, matched by name or email, for picking an account override (`catalog.manage`) |
| GET/PUT | `/shares`, `/shares/default` | Read all shares; set the default (`share_pct`, 0–100, up to 2 decimals) |
| PUT/DELETE | `/shares/accounts/{ownerId}`, `/shares/releases/{releaseId}` | Set or remove an override |

Each override in `GET /shares` carries a readable `label` (account name and email, or release title). `GET /imports` is ordered by accounted month, newest first. The admin release detail carries `owner` (`id`, `name`, `email`).

**Report file.** The `Masters` sheet is read row by row, matching columns by header name. Required: `UPC`, `ISRC`,
`Track Title`, `Store`, `Territory`, `Transaction Month`, `Accounted Date`, `Currency`, `Gross`, `Net`; `Currency` must
be `USD`. Optional: `Album Title`, `Product Type`, `Sale Type`, `Fees`, `% Share`, `Quantity`, `Creations`, `Views`
(counts may be negative). A bad cell returns 422 with its sheet row number; a corrupt or non-`.xlsx` file, a missing
sheet or column, a number that does not fit its column (ten digits before the point, rows and totals), or more than `catalog.revenue.max_rows` rows (default 100000, `CATALOG_REVENUE_MAX_ROWS`; file size
`CATALOG_REVENUE_MAX_FILE_KB`, default 50 MB) also return 422 and nothing is kept. The original is stored on the
private catalog disk. Row numbers in errors are the worksheet's own. Excel stores numeric cells as doubles, so a
number typed as a number cannot carry more than about 15 significant digits; text cells are read exactly. The `Summary` Net total is read when it can be found (a `Total` row under a `Net` column, or a
number beside a `Net` label).

**Matching.** Only identifiers an admin recorded for a release the distributor received are used: the `isrcs`,
`video_isrc` and `upc` of a distribution record that has a partner `reference` (it keeps matching after the release is
archived). ISRC is tried first, then UPC plus the track title. ISRC and UPC typed into a release by its creator are
never match keys. A distribution record an admin entered, with a partner `reference`, is accepted as evidence of
distribution on its own (admins are trusted; the release's status does not matter). The UPC and title fallback never
chooses when the distributor UPC belongs to releases of more than one owner. Releases never distributed, or whose distribution record was cleared by a resubmission, stay
unmatched, as does anything that could mean two releases or two tracks; an admin maps those by hand.

**Posting** needs: no unmatched rows, a known Summary Net within 0.000001 of the rows' Net total (ignored rows
included), and a default share. In one transaction: the share resolves release → account → default and is frozen with
each row's artist Net; a previously posted import for the same accounted month is superseded and its live entries are
reversed; then one `revenue` entry is added per owner × store × transaction month, rounded half away from zero to cents.
Entries that round to 0.00 are skipped, so `|sum of ledger − sum of artist Net| ≤ 0.005 × (owner × store × month
groups, counting the skipped ones)`. Only one import can be `posted` per accounted month (enforced by the database);
a post that loses a race returns 409 and is rolled back entirely. The ledger is
append-only: entries are never changed or deleted, and an entry can be reversed only once.

## Creator earnings

Paths are under `/api/catalog`, for the signed-in creator only. Only their own money is returned: **artist Net**,
quantity (streams and uses) and dates. Gross, fees, the ONErpm and Ples+ shares and partner data are never included.
Money is a decimal string in USD. Statistics and monthly figures use only rows of **posted** imports (never previewed,
superseded or discarded imports, never ignored rows); the balance and ledger come from ledger entries.
Every response is read from one consistent snapshot (on PostgreSQL a read-only `REPEATABLE READ` transaction), so a
posting that commits while it is being built cannot mix old and new figures. Ledger amounts are
rounded to cents per owner, store and month, so statistics (ten decimals) can differ from the ledger by rounding.

| Method | Path | Returns |
|---|---|---|
| GET | `/earnings/balance` | `{balance, currency}` |
| GET | `/earnings/ledger` | Newest first, paginated (`limit` 1–100, `page`): `id`, `type` (`revenue`, `reversal`, ...), `amount`, `currency`, `reference_month`, `store`, `created_at`, `running_balance` |
| GET | `/earnings/monthly` | `{currency, months: [{accounted_month, artist_net}]}`, newest first |
| GET | `/earnings/stats` | Filters `from`, `to` (transaction month `YYYY-MM`), `release_id`, and `limit` (default 100, max 500). `{currency, totals, by_month, by_track, by_artist, by_store, by_country, others}`, each figure with `artist_net` and `quantity`; `by_track` also has `release_id`, `track_id`, `release_title`, `track_title`. `by_artist` groups by the release's first primary artist (`artist`, null if none). `by_track`, `by_artist` and `by_country` list the top `limit` by artist Net; `others.by_track`, `others.by_artist` and `others.by_country` (`artist_net`, `quantity`, `count`) sum the rest, and `totals` cover everything |
| GET | `/releases/{id}` | The release detail also has `revenue: {artist_net, quantity, tracks: [{track_id, quantity, artist_net}]}` |

## Withdrawals

Money is a decimal string in USD with at most two decimals. A request writes a negative `withdrawal` ledger entry at
once (the money is reserved); rejecting it adds a `reversal` entry that points at it, which can happen only once.
Posting a report takes the same per-account lock as a withdrawal request, so a request cannot be accepted against a
balance that a post is changing. Only the detail read returns the full account number; process, reject and paid answer
with the masked one.

An account can have **one open** withdrawal (`requested` or `processing`) and needs `minimum <= amount <= balance`
(minimum: USD 100 unless an admin changed it). A negative balance blocks new requests.

Status: `requested -> processing -> paid`, or `requested|processing -> rejected`. Any other change answers 409.

### Creator (under `/api/catalog/earnings`, own account only)

| Method | Path | Body / result |
|---|---|---|
| GET | `/withdrawals/context` | `{currency, balance, minimum, has_open, has_payout_method, can_request, blocked_reason, payout_method}`; `blocked_reason` is `open_request`, `below_minimum`, `no_payout_method` or null |
| PUT | `/payout-method` | `bank_name`, `account_number` (5-34 digits; spaces and dashes are ignored), `account_holder`. The number is encrypted at rest and only returned masked |
| GET | `/withdrawals` | Own history, newest first (`limit`, `page`) |
| POST | `/withdrawals` | `amount` (a string) and `request_key` (a UUID per submission); 201 with the new withdrawal, 200 with the earlier one when the same key is sent again, 409 if one is open or the key was used for another amount, 422 otherwise |
| GET | `/withdrawals/{id}/proof` | The transfer proof, once paid |

A withdrawal is `{id, amount, currency, status, method, bank_name, account_holder, account_number_masked, reason,
exchange_rate, amount_idr, has_proof, requested_at, processed_at, paid_at, rejected_at}` (timestamps ISO 8601).

### Admin (under `/api/admin/catalog/withdrawals`)

Staff only. Reading needs `withdrawals.view`; every change needs `withdrawals.manage`. These are separate from the
organizer payout permissions.

| Method | Path | Body / result |
|---|---|---|
| GET | `/` | Queue, filters `status`, `q` (owner name or email), `limit`, `page`; rows add `owner {id, name, email}` |
| GET | `/{id}` | Adds the full `account_number` (nowhere else) |
| POST | `/{id}/process` | `requested -> processing` |
| POST | `/{id}/reject` | `reason` (required); returns the money to the balance |
| POST | `/{id}/paid` | Multipart `exchange_rate` (IDR per USD, up to 4 decimals) and `proof` (PDF, JPG or PNG, 10 MB). Only from `processing`; stores `amount_idr` |
| GET | `/{id}/proof` | The transfer proof |
| GET, PUT | `/settings` | `{currency, minimum}` |

Bank details are copied onto each withdrawal, so later edits do not change an open request. Proofs are kept on the
private catalog disk and are only served through the two authenticated download routes.

## Support tickets

A ticket is `{id, title, status, created_at, last_message_at}`; `status` is `open`, `answered` or `closed`. The single
ticket adds `has_earlier` and `messages: [{id, from_staff, body, created_at}]`: the newest 50, oldest first; pass
`?before={message id}` for earlier ones. Creating, replying and changing status answer without messages. A creator's message sets `open`, a staff reply sets
`answered`, and staff can set any status. Staff identities are not shown to creators.

| Method | Path | Body / result |
|---|---|---|
| GET, POST | `/api/catalog/tickets` | Own tickets; create with `title` (150) and `message` (5000) |
| GET | `/api/catalog/tickets/{id}` | Own ticket with messages |
| POST | `/api/catalog/tickets/{id}/replies` | `message`; reopens the ticket |
| GET | `/api/admin/catalog/tickets` | `support.view`; filters `status`, `q` (title); rows add `owner` |
| GET | `/api/admin/catalog/tickets/{id}` | `support.view` |
| POST | `/api/admin/catalog/tickets/{id}/replies` | `support.manage`; `message` |
| PUT | `/api/admin/catalog/tickets/{id}/status` | `support.manage`; `status` |

## Contributor suggestions

`GET /api/catalog/options` includes `contributor_names`: up to 500 distinct names (ignoring case) already credited on the
account's 200 newest releases, sorted. They are suggestions for the form, never a constraint.

## Genre and language master data

Catalog masters are separate from event categories. Tables: `catalog_genres` and
`catalog_languages`. Each entry has an immutable `code`, editable `name`,
`is_active`, and `sort_order`. Names are unique within each master type.

Customer lookups (active PlesConnect account):

- `GET /api/catalog/genres`
- `GET /api/catalog/languages`
- `GET /api/catalog/options` also includes both lists.

Lists return active entries ordered by `sort_order`, then `name`. Example:

```json
{"status":"success","message":"Catalog master data retrieved.","data":[{"code":"pop","name":"Pop","is_active":true,"sort_order":0}]}
```

Admin management (active staff with `catalog.view`):

| Method | Path | Purpose |
|---|---|---|
| GET | `/api/admin/catalog/genres` | All genres, including inactive entries |
| POST | `/api/admin/catalog/genres` | Create genre |
| PATCH | `/api/admin/catalog/genres/{code}` | Rename, reorder, activate/deactivate |
| GET | `/api/admin/catalog/languages` | All languages, including inactive entries |
| POST | `/api/admin/catalog/languages` | Create language |
| PATCH | `/api/admin/catalog/languages/{code}` | Rename, reorder, activate/deactivate |

Create body: `{"code":"shoegaze","name":"Shoegaze","is_active":true,"sort_order":10}`.
Deactivate body: `{"is_active":false}`. Codes use lowercase letters/digits with
optional hyphen/underscore separators and cannot change after creation. There is
no hard-delete endpoint, so saved catalog references remain meaningful.

Submit master codes in `metadata.primary_genre`, `metadata.secondary_genre`,
`metadata.language`, and `metadata.tracks[].language`. For example, `pop` and `id`.
Known active display names from earlier clients (e.g. `Pop`, `Indonesian`) are
accepted case-insensitively and normalized to codes when saving/submitting. Unknown
or inactive choices return 422 with the corresponding metadata field path.
Existing stored drafts and submission snapshots are not rewritten by migration.
A draft referencing a newly inactive entry must choose an active value before
resubmission; title-only edits remain possible.

New submission snapshots and ZIP exports include a `master_data` array of
`{field, code, name}` records. Those labels are frozen at submission time, so later
admin renames do not alter historical distribution packages. Existing snapshots
created before master data was added retain their original free-text metadata.

The starter list contains 22 genres and 16 languages; the seeder also adds the ONErpm
main genres and languages and the 12 starting instruments (`catalog_instruments`, same
shape as genres, available at `/api/catalog/instruments` and `/api/admin/catalog/instruments`).
Admins can extend them.


## Territory master data

Table: `catalog_territories`. Releases target one of the 11 ONErpm regions: `WORLD`
(Worldwide), `US`, `CA` (Canada), `MX` (Mexico), `LATAM` (Latin America), `BR` (Brazil),
`EUROPE`, `ANZ` (Australia/New Zealand), `JP` (Japan), `PAN_ASIA` (Pan-Asia), `AFRICA`.
A one-time migration adds the regions and deactivates (does not delete) the former
country entries, so old drafts and snapshots still resolve their labels. Dropdown
entries include `code`, `name`, `is_active`, and `sort_order`; Worldwide is first.

| Method | Path | Purpose |
|---|---|---|
| GET | `/api/catalog/territories` | Active territory dropdown (PlesConnect account) |
| GET | `/api/admin/catalog/territories` | All territories, including inactive (staff with `catalog.view`) |
| POST | `/api/admin/catalog/territories` | Add a missing entry using a code recognized by the bundled dataset |
| PATCH | `/api/admin/catalog/territories/{code}` | Rename, reorder, or activate/deactivate |

`GET /api/catalog/options` also includes the active `territories` list.

Send exactly one region code, e.g. `metadata.territories: ["ANZ"]`. Names, lowercase
codes, unknown or inactive codes, and more than one entry are rejected. Active
selections are checked on metadata saves (an unchanged saved value is tolerated on a
draft save) and strictly at submission.
The distribution team must still review territorial rights and partner eligibility.

Codes are immutable; entries are deactivated rather than deleted. Admin code
creation only accepts the region codes above. Names and activation states can be customized
without being overwritten on reseed. Customer snapshots and exports include frozen
territory labels in `master_data`, as they do for genres and languages.

Apply `php artisan migrate`, then `php artisan db:seed --class=CatalogTerritorySeeder`
(or `CatalogMasterDataSeeder`, which also seeds territories).


## Timezone master data

Table: `catalog_timezones`. It holds ONErpm's 37 GMT-offset entries, each stored as a representative IANA code
(`CatalogTimezoneChoices`) and named with ONErpm's label, e.g. code `Asia/Jakarta` named
`(GMT +7:00) Bangkok, Hanoi, Jakarta`. A one-time migration deactivates every other IANA row (never deleting it), so
older drafts that still reference one are tolerated when saved unchanged but are rejected at submission.
Codes preserve their exact case. The first entry in sort order is `(GMT -12:00) Eniwetok, Kwajalein`.

| Method | Path | Purpose |
|---|---|---|
| GET | `/api/catalog/timezones` | Active timezone dropdown (PlesConnect account) |
| GET | `/api/admin/catalog/timezones` | All timezones, including inactive (staff with `catalog.view`) |
| POST | `/api/admin/catalog/timezones` | Add a missing identifier recognized by the PHP runtime |
| PATCH | `/api/admin/catalog/timezones/{code}` | Rename, reorder, or activate/deactivate |

`GET /api/catalog/options` also includes the active `timezones` list. Each entry
contains `code`, `name`, `is_active`, and `sort_order`. PATCH accepts slash-containing
codes, for example `/api/admin/catalog/timezones/Asia/Jakarta` (or `Asia%2FJakarta`).
Codes are immutable. Use `{"is_active":false}` to deactivate an entry.

Example fields within a complete metadata payload:

```json
{
  "release_date": "2026-10-15",
  "release_time": "09:00",
  "timezone": "Asia/Jakarta"
}
```

Timezone is required when `release_time` is supplied; otherwise it may be omitted
or null. Supply an exact active code, not a display label or a fixed offset such
as `+07:00`. Unknown or inactive zones are rejected on metadata saves and submission.
Submission snapshots and
exports freeze timezone labels in `master_data`. Release timing remains metadata
for manual distribution; these fields do not automatically schedule publication.

Apply `php artisan migrate`, then `php artisan db:seed --class=CatalogTimezoneSeeder`
(or `CatalogMasterDataSeeder`). Reseeding adds missing entries while preserving
admin labels, order, and activation settings. The admin `code_options` list still offers every
PHP-recognised identifier if an admin wants to add one.


## Destination DSP master data

Destinations are stored in `catalog_dsps`; admins can add them without code changes.
The seeder preserves the previous 10 destination codes and does not overwrite admin
changes. Each entry has immutable `code`, editable `name`, `supported_types`
(`music`, `music_video`, or both), `is_active`, `sort_order`, and `logo_url`.
Logos are initially null until an admin uploads the image.

| Method | Path | Purpose |
|---|---|---|
| GET | `/api/catalog/dsps` | Active destinations with labels, logos, and supported types |
| GET | `/api/admin/catalog/dsps` | All destinations, including inactive |
| POST | `/api/admin/catalog/dsps` | Create destination |
| PATCH | `/api/admin/catalog/dsps/{code}` | Update name, supported types, status, or order |
| POST | `/api/admin/catalog/dsps/{code}/logo` | Upload or replace logo |

Admin routes require active staff with `catalog.view`. Example create body:

```json
{
  "code": "new_dsp",
  "name": "New DSP",
  "supported_types": ["music", "music_video"],
  "is_active": true,
  "sort_order": 10
}
```

Upload a logo using multipart form-data with file field `logo`: JPG, PNG, or WebP,
maximum 2 MB and 4096 × 4096 pixels. Uploading a replacement removes the old file.
Images use the public storage disk; run `php artisan storage:link` to expose them.
Set `APP_URL` to the backend's public URL so returned logo URLs resolve correctly.

`GET /api/catalog/options` includes the full active `dsps` list. Existing
`music_stores` and `video_stores` remain arrays of codes, now read from the database.
The frontend can filter `dsps` by `supported_types` to display logos and names.
Send selected codes in `metadata.stores`. Active status and catalog-type support
are checked on saving metadata and submitting, including drafts saved before an
admin change. Deactivate with `{"is_active":false}`; there is no hard delete.
Existing submissions and delivery records retain their codes. New snapshots freeze
DSP names in `master_data`; logo URLs represent the current uploaded image.

Apply `php artisan migrate`, then `php artisan db:seed --class=CatalogDspSeeder`
(or `CatalogMasterDataSeeder`). The initial destinations preserve the previous
configuration; admins should maintain availability according to the distribution
team's supported destinations.

## Store status and Live

A release can go `live` when every selected store that is not `removed` is `live`, and at least one is. Once live, removing a store keeps it live; any other non-live status, or removing the last store, returns it to `processing_distribution`.

## Session refresh

`POST /api/auth/refresh` (Bearer token, which may have expired within `JWT_REFRESH_TTL`) returns `{token}`. It refuses deactivated accounts with 401. The previous token stays usable for `JWT_BLACKLIST_GRACE_PERIOD` seconds (default 30) so parallel requests do not fail.
