<?php

namespace Tests\Feature;

use App\Enums\Permission;
use App\Models\CatalogLedgerEntry;
use App\Models\CatalogRelease;
use App\Models\CatalogReportImport;
use App\Models\CatalogRevenueLine;
use App\Models\User;
use App\Repositories\CatalogRevenueRepository;
use App\Repositories\Contracts\CatalogRevenueRepositoryInterface;
use App\Services\Catalog\Revenue\Decimal;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use LogicException;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Tests\TestCase;

class CatalogRevenueApiTest extends TestCase
{
    use RefreshDatabase;

    private const HEADERS = ['Album Title', 'Track Title', 'Artists', 'Label', 'UPC', 'ISRC', 'Product Type', 'Store', 'Territory', 'Sale Type', 'Transaction Month', 'Accounted Date', 'Original Currency', 'Gross (Original Currency)', 'Exchange Rate', 'Currency', 'Gross', 'Quantity', 'Creations', 'Views', 'Average Unit Gross', '% Share', 'Fees', 'Net'];

    private const BASE = '/api/admin/catalog/revenue';

    private User $admin;

    private User $owner;

    private User $other;

    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('catalog');
        config()->set('catalog.disk', 'catalog');
        $this->admin = User::factory()->create(['role' => 'SUPER_ADMIN', 'is_active' => true]);
        $this->owner = User::factory()->create(['is_plesconnect_user' => true, 'is_active' => true, 'role' => 'REGISTERED_USER']);
        $this->other = User::factory()->create(['is_plesconnect_user' => true, 'is_active' => true, 'role' => 'REGISTERED_USER']);
        $this->actingAs($this->admin, 'api');
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    public function test_an_upload_is_matched_by_isrc_then_upc_and_title_and_kept_as_a_preview_with_exact_totals(): void
    {
        $first = $this->release($this->owner, '111', ['Alpha' => 'IDAAA2600001', 'Beta' => null]);
        $second = $this->release($this->other, '222', ['Gamma' => 'IDBBB2600001']);
        $import = $this->upload([
            $this->row(['isrc' => 'idaaa2600001 ', 'net' => 0.00001234, 'gross' => 0.00001234]),
            $this->row(['isrc' => '', 'upc' => ' 111 ', 'track' => 'beta', 'store' => 'Deezer', 'net' => 1.5E-7, 'gross' => 1.5E-7]),
            $this->row(['isrc' => 'IDBBB2600001', 'net' => '0.0123 ', 'gross' => '0.0123 ']),
            $this->row(['isrc' => 'ZZZZZ2600001', 'upc' => '999', 'net' => -0.0001, 'gross' => -0.0001]),
        ], summary: '0.01221249');

        $import->assertCreated()->assertJsonPath('data.status', 'previewed')->assertJsonPath('data.row_count', 4)
            ->assertJsonPath('data.matched_count', 3)->assertJsonPath('data.unmatched_count', 1)
            ->assertJsonPath('data.total_net', '0.0122124900')->assertJsonPath('data.summary_net', '0.0122124900')
            ->assertJsonPath('data.summary_net_source', 'sheet')->assertJsonPath('data.difference', '0.0000000000')
            ->assertJsonPath('data.ready_to_post', false);
        $this->assertEqualsCanonicalizing(['lines', 'share'], array_keys($import->json('data.blockers')));
        $stores = collect($import->json('data.store_totals'))->keyBy('store');
        $this->assertSame('0.0122123400', $stores['Spotify']['net']);
        $this->assertSame('0.0000001500', $stores['Deezer']['net']);

        $lines = CatalogRevenueLine::orderBy('row_number')->get();
        $this->assertSame([2, 3, 4, 5], $lines->pluck('row_number')->all());
        $this->assertSame(['isrc', 'upc_title', 'isrc', null], $lines->pluck('match_method')->all());
        $this->assertSame([$first->id, $first->id, $second->id, null], $lines->pluck('release_id')->all());
        $this->assertSame([$this->owner->id, $this->owner->id, $this->other->id, null], $lines->pluck('owner_id')->all());
        $this->assertSame('2026-10-01', $lines[0]->transaction_month->format('Y-m-d'));
        Storage::disk('catalog')->assertExists(CatalogReportImport::sole()->path);
    }

    public function test_numbers_keep_their_precision_and_negative_quantities_are_allowed(): void
    {
        $this->release($this->owner, '111', ['Alpha' => 'IDAAA2600001']);
        $this->upload([
            $this->row(['net' => 0.1234567891, 'gross' => '1,234.5', 'quantity' => -3]),
            $this->row(['net' => -0.00001234, 'gross' => '-0.0000001', 'quantity' => '12']),
        ])->assertCreated()->assertJsonPath('data.total_net', '0.1234444491')->assertJsonPath('data.total_gross', '1234.4999999000');
        $lines = CatalogRevenueLine::orderBy('row_number')->get();
        $this->assertSame('0.1234567891', Decimal::parse($lines[0]->net));
        $this->assertSame([-3, 12], $lines->pluck('quantity')->all());
    }

    public function test_ambiguous_identifiers_are_left_for_a_person(): void
    {
        // The same ISRC on two releases, and one UPC carrying two tracks with the same title.
        $this->release($this->owner, '111', ['Same' => 'IDAAA2600001']);
        $this->release($this->other, '222', ['Other' => 'IDAAA2600001']);
        $this->release($this->owner, '333', ['Intro' => null, 'intro!' => null]);
        $this->upload([
            $this->row(['isrc' => 'IDAAA2600001', 'upc' => '999']),
            $this->row(['isrc' => '', 'upc' => '333', 'track' => 'Intro']),
            $this->row(['isrc' => 'IDAAA2600001', 'upc' => '222']),
        ])->assertCreated()->assertJsonPath('data.unmatched_count', 2);
        $this->assertSame([null, null, 'isrc'], CatalogRevenueLine::orderBy('row_number')->pluck('match_method')->all());
    }

    public function test_bad_files_and_bad_cells_return_422_with_the_row_and_store_nothing(): void
    {
        $this->release($this->owner, '111', ['Alpha' => 'IDAAA2600001']);
        $cases = [
            'Row 3: Net is not a number.' => [$this->row(), $this->row(['net' => 'abc'])],
            'Row 2: Gross is empty.' => [$this->row(['gross' => ''])],
            'Row 2: Currency must be USD.' => [$this->row(['currency' => 'IDR'])],
            'Row 2: Transaction Month is not a valid date.' => [$this->row(['month' => 'soon'])],
            'Row 2: Quantity must be a whole number.' => [$this->row(['quantity' => 1.5])],
            'Row 2: Store is empty.' => [$this->row(['store' => ' '])],
        ];
        foreach ($cases as $message => $rows) {
            $this->upload($rows)->assertUnprocessable()->assertJsonPath('errors.file.0', $message);
        }
        $missing = $this->workbook([['UPC', 'ISRC', 'Net'], ['1', '2', 3]]);
        $this->send($missing)->assertUnprocessable()->assertJsonPath('errors.file.0', fn (string $message) => str_contains($message, 'Missing columns'));
        $this->send($this->workbook([self::HEADERS, $this->row()], sheet: 'Sheet1'))->assertUnprocessable()->assertJsonPath('errors.file.0', 'The workbook has no "Masters" sheet.');
        $this->send(UploadedFile::fake()->createWithContent('broken.xlsx', 'not a zip'))->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->send(UploadedFile::fake()->createWithContent('report.csv', 'a,b'))->assertUnprocessable()->assertJsonValidationErrors('file');
        config()->set('catalog.revenue.max_file_kb', 1);
        $this->send(UploadedFile::fake()->create('big.xlsx', 2))->assertUnprocessable()->assertJsonValidationErrors('file');
        config()->set('catalog.revenue.max_file_kb', 51200);
        config()->set('catalog.revenue.max_rows', 2);
        $this->upload([$this->row(), $this->row(), $this->row()])->assertUnprocessable()->assertJsonPath('errors.file.0', 'The report has more than 2 rows.');

        $this->assertDatabaseCount('catalog_report_imports', 0);
        $this->assertDatabaseCount('catalog_revenue_lines', 0);
        $this->assertCount(0, Storage::disk('catalog')->allFiles());
    }

    public function test_posting_needs_matched_rows_a_matching_summary_and_a_default_share(): void
    {
        $this->release($this->owner, '111', ['Alpha' => 'IDAAA2600001']);
        $id = $this->upload([$this->row(['net' => '10']), $this->row(['isrc' => 'ZZ', 'upc' => '999', 'net' => '1'])], summary: null)->json('data.id');
        $this->postJson(self::BASE."/imports/$id/post")->assertUnprocessable()->assertJsonValidationErrors(['lines', 'summary_net', 'share']);
        $line = CatalogRevenueLine::whereNull('match_method')->sole();
        $this->patchJson(self::BASE."/imports/$id/lines/$line->id", ['ignore' => true])->assertOk()->assertJsonPath('data.import.ignored_count', 1);
        $this->setDefaultShare('70');
        $this->postJson(self::BASE."/imports/$id/post")->assertUnprocessable()->assertJsonValidationErrors(['summary_net'])->assertJsonMissingValidationErrors(['lines', 'share']);
        $this->patchJson(self::BASE."/imports/$id", ['summary_net' => '10.5'])->assertOk()->assertJsonPath('data.summary_net_source', 'admin');
        $this->postJson(self::BASE."/imports/$id/post")->assertUnprocessable()->assertJsonValidationErrors(['summary_net']);
        // Ignored rows count towards the Summary reconciliation but never reach the ledger.
        $this->patchJson(self::BASE."/imports/$id", ['summary_net' => '11'])->assertOk()->assertJsonPath('data.ready_to_post', true);
        $this->postJson(self::BASE."/imports/$id/post")->assertOk()->assertJsonPath('data.status', 'posted');
        $this->assertSame(['7.00'], CatalogLedgerEntry::pluck('amount')->map(fn ($amount) => Decimal::ledger((string) $amount))->all());
        $this->assertNull(CatalogRevenueLine::where('match_method', 'ignored')->sole()->artist_net);
    }

    public function test_posting_groups_by_owner_store_and_month_rounds_once_and_freezes_the_applied_share(): void
    {
        $first = $this->release($this->owner, '111', ['Alpha' => 'IDAAA2600001']);
        $this->release($this->other, '222', ['Gamma' => 'IDBBB2600001']);
        $this->setDefaultShare('70');
        $this->putJson(self::BASE."/shares/accounts/{$this->other->id}", ['share_pct' => '50'])->assertOk();
        $this->putJson(self::BASE."/shares/releases/{$first->id}", ['share_pct' => 100])->assertOk()->assertJsonPath('data.share_pct', '100.00');
        $rows = [];
        // 400 rows of 0.00001 are below a cent each but must add up before rounding.
        for ($i = 0; $i < 400; $i++) {
            $rows[] = $this->row(['net' => 0.00001, 'gross' => 0.00002]);
        }
        $rows[] = $this->row(['net' => '0.003', 'month' => '2026-09 ']);
        $rows[] = $this->row(['net' => '0.001', 'store' => 'Deezer']);
        $rows[] = $this->row(['isrc' => 'IDBBB2600001', 'net' => '10.01']);
        $id = $this->upload($rows, summary: '10.018')->assertCreated()->json('data.id');
        $this->postJson(self::BASE."/imports/$id/post")->assertOk();

        $entries = CatalogLedgerEntry::orderBy('owner_id')->orderBy('store')->orderBy('reference_month')->get()
            ->map(fn ($entry) => [$entry->owner_id, $entry->store, $entry->reference_month->format('Y-m'), Decimal::ledger((string) $entry->amount)])->all();
        // 400 x 0.00001 = 0.004 rounds to 0.00 and is skipped; 0.003 and 0.001 round to 0.00 too.
        $this->assertSame([[$this->other->id, 'Spotify', '2026-10', '5.01']], $entries);
        // The bound is per owner x store x month group, counting the skipped ones.
        $posted = CatalogRevenueLine::whereNotNull('artist_net')->get();
        $groups = $posted->groupBy(fn ($row) => $row->owner_id.'|'.$row->store.'|'.$row->transaction_month->format('Y-m'))->count();
        $artist = $posted->reduce(fn (string $sum, $row) => Decimal::add($sum, $row->artist_net), '0');
        $ledger = CatalogLedgerEntry::get()->reduce(fn (string $sum, $entry) => Decimal::add($sum, $entry->amount), '0');
        $difference = Decimal::sub($artist, $ledger);
        $this->assertSame(4, $groups);
        $this->assertTrue(Decimal::compare(ltrim($difference, '-'), Decimal::mul('0.005', (string) $groups)) <= 0, $difference);
        $line = CatalogRevenueLine::where('isrc', 'IDBBB2600001')->sole();
        $this->assertSame('50.00', Decimal::ledger((string) $line->share_pct));
        $this->assertSame('5.0050000000', Decimal::parse($line->artist_net));
        $this->assertSame('0.0000100000', Decimal::parse(CatalogRevenueLine::where('isrc', 'IDAAA2600001')->where('store', 'Spotify')->first()->artist_net));

        $this->setDefaultShare('10');
        $this->putJson(self::BASE."/shares/accounts/{$this->other->id}", ['share_pct' => '1'])->assertOk();
        $this->assertSame('5.0050000000', Decimal::parse($line->fresh()->artist_net));
        $this->postJson(self::BASE."/imports/$id/post")->assertConflict();
        $this->assertDatabaseCount('catalog_ledger_entries', 1);
    }

    public function test_reimporting_a_month_reverses_only_the_live_entries_of_the_replaced_import(): void
    {
        $this->release($this->owner, '111', ['Alpha' => 'IDAAA2600001']);
        $this->release($this->other, '222', ['Gamma' => 'IDBBB2600001']);
        $this->setDefaultShare('100');
        $a = $this->postedImport([$this->row(['net' => '10']), $this->row(['isrc' => 'IDBBB2600001', 'net' => '4'])]);
        $b = $this->postedImport([$this->row(['net' => '12'])]);
        $this->assertSame('superseded', CatalogReportImport::find($a)->status);
        $this->assertSame(['12.00', '0.00'], [$this->balance($this->owner), $this->balance($this->other)]);
        $c = $this->postedImport([$this->row(['net' => '3']), $this->row(['isrc' => 'IDBBB2600001', 'net' => '5'])]);
        $this->assertSame('superseded', CatalogReportImport::find($b)->status);
        $this->assertSame(['3.00', '5.00'], [$this->balance($this->owner), $this->balance($this->other)]);
        // Importing the very same file again nets to no change.
        $again = $this->postedImport([$this->row(['net' => '3']), $this->row(['isrc' => 'IDBBB2600001', 'net' => '5'])]);
        $this->assertSame(['3.00', '5.00'], [$this->balance($this->owner), $this->balance($this->other)]);
        $this->assertSame('superseded', CatalogReportImport::find($c)->status);
        $this->assertSame('posted', CatalogReportImport::find($again)->status);
        // Every reversal points at one revenue entry, at most once, and nothing was rewritten.
        $reversed = CatalogLedgerEntry::where('type', 'reversal')->pluck('reverses_id');
        $this->assertSame($reversed->count(), $reversed->unique()->count());
        $this->assertSame(2 + 1 + 2 + 2, CatalogLedgerEntry::where('type', 'revenue')->count());
        $this->assertSame(2 + 1 + 2, $reversed->count());
    }

    public function test_another_accounted_month_is_not_reversed(): void
    {
        $this->release($this->owner, '111', ['Alpha' => 'IDAAA2600001']);
        $this->setDefaultShare('100');
        $this->postedImport([$this->row(['net' => '10'])], '2026-10');
        $this->postedImport([$this->row(['net' => '2'])], '2026-11');
        $this->assertSame('12.00', $this->balance($this->owner));
        $this->assertDatabaseMissing('catalog_ledger_entries', ['type' => 'reversal']);
    }

    public function test_a_failure_while_posting_leaves_nothing_behind(): void
    {
        // Bound before any request: controllers are cached per route once built.
        $this->app->bind(CatalogRevenueRepositoryInterface::class, fn () => new class extends CatalogRevenueRepository
        {
            public function insertLedgerEntries(array $rows): void
            {
                parent::insertLedgerEntries($rows);
                if (config('testing.fail_ledger') && $rows !== [] && $rows[0]['type'] === 'revenue') {
                    throw new \RuntimeException('Disk full.');
                }
            }
        });
        $this->release($this->owner, '111', ['Alpha' => 'IDAAA2600001']);
        $this->setDefaultShare('70');
        $first = $this->postedImport([$this->row(['net' => '10'])]);
        $second = $this->upload([$this->row(['net' => '20'])])->json('data.id');
        config()->set('testing.fail_ledger', true);
        $this->postJson(self::BASE."/imports/$second/post")->assertStatus(500);
        $this->assertDatabaseCount('catalog_ledger_entries', 1);
        $this->assertSame('posted', CatalogReportImport::find($first)->status);
        $this->assertSame('previewed', CatalogReportImport::find($second)->status);
        $this->assertNull(CatalogRevenueLine::where('import_id', $second)->sole()->artist_net);
    }

    public function test_rows_can_be_mapped_only_while_previewed_and_only_to_a_track_of_the_release(): void
    {
        $release = $this->release($this->owner, '111', ['Alpha' => null]);
        $track = $release->metadata['tracks'][0]['id'];
        $draft = $this->release($this->owner, '222', ['Draft track' => null], status: 'draft');
        $id = $this->upload([$this->row(['isrc' => 'ZZ1', 'upc' => '9']), $this->row(['isrc' => 'ZZ1', 'upc' => '9', 'store' => 'Deezer'])], summary: '2')->json('data.id');
        $line = CatalogRevenueLine::orderBy('row_number')->first();
        $this->patchJson(self::BASE."/imports/$id/lines/$line->id", ['release_id' => $draft->id, 'track_id' => $draft->metadata['tracks'][0]['id']])->assertUnprocessable()->assertJsonValidationErrors('release_id');
        $this->patchJson(self::BASE."/imports/$id/lines/$line->id", ['release_id' => $release->id, 'track_id' => (string) Str::uuid()])->assertUnprocessable()->assertJsonValidationErrors('track_id');
        $this->patchJson(self::BASE."/imports/$id/lines/$line->id", ['release_id' => $release->id])->assertUnprocessable()->assertJsonValidationErrors('track_id');
        $this->getJson(self::BASE."/imports/$id/lines?filter=unmatched")->assertOk()->assertJsonPath('meta.total', 2);
        $this->patchJson(self::BASE."/imports/$id/lines/$line->id", ['release_id' => $release->id, 'track_id' => $track, 'apply_to_similar' => true])
            ->assertOk()->assertJsonCount(1, 'data.also_updated')->assertJsonPath('data.also_updated.0.store', 'Deezer')->assertJsonPath('data.import.unmatched_count', 0)->assertJsonPath('data.line.match_method', 'manual')->assertJsonPath('data.line.owner_id', $this->owner->id);
        $this->setDefaultShare('70');
        $this->postJson(self::BASE."/imports/$id/post")->assertOk();
        $this->patchJson(self::BASE."/imports/$id/lines/$line->id", ['ignore' => true])->assertConflict();
        $this->patchJson(self::BASE."/imports/$id", ['summary_net' => '2'])->assertConflict();
        $this->deleteJson(self::BASE."/imports/$id")->assertConflict();
    }

    public function test_discarding_removes_the_rows_and_the_stored_file(): void
    {
        $id = $this->upload([$this->row(['isrc' => 'ZZ'])])->json('data.id');
        $path = CatalogReportImport::find($id)->path;
        Storage::disk('catalog')->assertExists($path);
        $this->deleteJson(self::BASE."/imports/$id")->assertOk();
        Storage::disk('catalog')->assertMissing($path);
        $this->assertDatabaseCount('catalog_revenue_lines', 0);
        $this->assertDatabaseHas('catalog_report_imports', ['id' => $id, 'status' => 'discarded']);
        $this->postJson(self::BASE."/imports/$id/post")->assertConflict();
    }

    public function test_shares_are_percentages_the_default_is_a_single_row_and_overrides_fall_back(): void
    {
        foreach (['101', '-1', '50.123', 'abc', ''] as $value) {
            $this->putJson(self::BASE.'/shares/default', ['share_pct' => $value])->assertUnprocessable();
        }
        $this->putJson(self::BASE.'/shares/default', ['share_pct' => 70])->assertOk();
        $this->putJson(self::BASE.'/shares/default', ['share_pct' => '0'])->assertOk()->assertJsonPath('data.share_pct', '0.00');
        $this->assertDatabaseCount('catalog_revenue_shares', 1);
        $this->assertDatabaseHas('catalog_revenue_shares', ['scope' => 'default', 'scope_id' => '*']);
        $this->getJson(self::BASE.'/shares')->assertOk()->assertJsonPath('data.default.share_pct', '0.00')->assertJsonPath('data.default.scope_id', null);
        $this->putJson(self::BASE."/shares/accounts/{$this->owner->id}", ['share_pct' => '80'])->assertOk();
        $this->getJson(self::BASE.'/shares')->assertJsonPath('data.accounts.0.scope_id', (string) $this->owner->id);
        $this->deleteJson(self::BASE."/shares/accounts/{$this->owner->id}")->assertOk();
        $this->deleteJson(self::BASE."/shares/accounts/{$this->owner->id}")->assertNotFound();
        $this->putJson(self::BASE.'/shares/accounts/999999', ['share_pct' => '80'])->assertNotFound();
        $this->putJson(self::BASE.'/shares/releases/'.Str::uuid(), ['share_pct' => '80'])->assertNotFound();

        $this->release($this->owner, '111', ['Alpha' => 'IDAAA2600001']);
        $zero = $this->upload([$this->row(['net' => '5'])])->json('data.id');
        // A default of 0 % is a real share: it posts, and there is simply nothing to add.
        $this->postJson(self::BASE."/imports/$zero/post")->assertOk();
        $this->assertDatabaseCount('catalog_ledger_entries', 0);
    }

    public function test_the_ledger_cannot_be_updated_or_deleted(): void
    {
        $this->release($this->owner, '111', ['Alpha' => 'IDAAA2600001']);
        $this->setDefaultShare('100');
        $this->postedImport([$this->row(['net' => '1'])]);
        $entry = CatalogLedgerEntry::sole();
        foreach ([fn () => $entry->update(['amount' => '5.00']), fn () => $entry->delete()] as $change) {
            try {
                $change();
                $this->fail('The ledger entry changed.');
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_only_staff_can_read_and_only_catalog_managers_can_change(): void
    {
        $this->release($this->owner, '111', ['Alpha' => 'IDAAA2600001']);
        $id = $this->upload([$this->row()])->json('data.id');
        $this->actingAs($this->owner, 'api');
        $this->getJson(self::BASE.'/imports')->assertForbidden();
        $this->getJson(self::BASE."/imports/$id")->assertForbidden();
        $this->getJson(self::BASE.'/shares')->assertForbidden();
        $viewer = User::factory()->create(['role' => 'ADMIN', 'is_active' => true]);
        $viewer->permissions()->create(['permission' => Permission::CatalogView->value, 'granted_at' => now()]);
        $this->actingAs($viewer, 'api');
        $this->getJson(self::BASE.'/imports')->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson(self::BASE."/imports/$id/lines")->assertOk();
        $this->getJson(self::BASE.'/shares')->assertOk();
        $this->putJson(self::BASE.'/shares/default', ['share_pct' => '70'])->assertForbidden();
        $this->postJson(self::BASE."/imports/$id/post")->assertForbidden();
        $this->deleteJson(self::BASE."/imports/$id")->assertForbidden();
        $this->patchJson(self::BASE."/imports/$id", ['summary_net' => '1'])->assertForbidden();
    }

    public function test_identifiers_typed_by_a_creator_never_decide_who_is_paid(): void
    {
        // A copies B's ISRC and UPC into their own metadata; neither release has a distributor ISRC.
        $attacker = $this->release($this->owner, '111', ['Stolen Song' => null]);
        $this->setMetadata($attacker, ['upc' => '222'], ['isrc' => 'IDBBB2600001']);
        $victim = $this->release($this->other, '222', ['Real Song' => null]);
        $this->upload([
            $this->row(['isrc' => 'IDBBB2600001', 'upc' => '222', 'track' => 'Real Song']),
            $this->row(['isrc' => 'IDBBB2600001', 'upc' => '999', 'track' => 'Real Song']),
        ])->assertCreated()->assertJsonPath('data.matched_count', 1)->assertJsonPath('data.unmatched_count', 1);
        $lines = CatalogRevenueLine::orderBy('row_number')->get();
        $this->assertSame([$victim->id, null], $lines->pluck('release_id')->all());
        $this->assertNotContains($attacker->id, $lines->pluck('release_id')->all());
    }

    public function test_a_creators_upc_and_title_do_not_match_when_the_distribution_record_has_no_upc(): void
    {
        $attacker = $this->release($this->owner, '111', ['Hit' => null]);
        $attacker->distribution = ['reference' => 'REF', 'isrcs' => []];
        $attacker->save();
        $this->setMetadata($attacker, ['upc' => '555']);
        $this->upload([$this->row(['isrc' => 'IDZZZ2600001', 'upc' => '555', 'track' => 'Hit'])])
            ->assertCreated()->assertJsonPath('data.unmatched_count', 1);
    }

    public function test_only_releases_with_a_distribution_reference_match_and_archived_ones_still_do(): void
    {
        $never = $this->release($this->owner, '111', ['Never' => 'IDAAA2600001']);
        $never->distribution = ['upc' => '111', 'isrcs' => $never->distribution['isrcs']];
        $never->save();
        $archived = $this->release($this->owner, '333', ['Archived' => 'IDCCC2600001'], status: 'archived');
        $this->upload([
            $this->row(['isrc' => 'IDAAA2600001', 'upc' => '111', 'track' => 'Never']),
            $this->row(['isrc' => 'IDCCC2600001', 'upc' => '333', 'track' => 'Archived']),
        ])->assertCreated()->assertJsonPath('data.matched_count', 1);
        $this->assertSame([null, $archived->id], CatalogRevenueLine::orderBy('row_number')->pluck('release_id')->all());
    }

    public function test_two_imports_can_never_both_be_posted_for_one_month(): void
    {
        // Bound before any request: controllers are cached per route once built.
        $this->app->bind(CatalogRevenueRepositoryInterface::class, fn () => new class extends CatalogRevenueRepository
        {
            public function postedImportForMonth(string $accountedMonth, string $exceptId): ?CatalogReportImport
            {
                return config('testing.lose_the_race') ? null : parent::postedImportForMonth($accountedMonth, $exceptId);
            }
        });
        $this->release($this->owner, '111', ['Alpha' => 'IDAAA2600001']);
        $this->setDefaultShare('100');
        $first = $this->postedImport([$this->row(['net' => '10'])]);
        $second = $this->upload([$this->row(['net' => '20'])])->json('data.id');
        config()->set('testing.lose_the_race', true);
        $this->postJson(self::BASE."/imports/$second/post")->assertConflict();
        $this->assertSame('posted', CatalogReportImport::find($first)->status);
        $this->assertSame('previewed', CatalogReportImport::find($second)->status);
        $this->assertDatabaseCount('catalog_ledger_entries', 1);
        $this->assertNull(CatalogRevenueLine::where('import_id', $second)->sole()->artist_net);
        // The database refuses it on its own, too.
        $this->expectException(UniqueConstraintViolationException::class);
        CatalogReportImport::whereKey($second)->update(['status' => 'posted']);
    }

    public function test_mapping_touches_only_the_chosen_row_unless_similar_rows_are_asked_for(): void
    {
        $release = $this->release($this->owner, '111', ['Alpha' => null]);
        $track = $release->metadata['tracks'][0]['id'];
        $id = $this->upload([
            $this->row(['isrc' => 'ZZ1', 'upc' => '9', 'track' => 'Alpha']),
            $this->row(['isrc' => 'ZZ1', 'upc' => '9', 'track' => 'alpha!', 'store' => 'Deezer']),
            $this->row(['isrc' => 'ZZ1', 'upc' => '8', 'track' => 'Alpha']),
            $this->row(['isrc' => 'ZZ1', 'upc' => '9', 'track' => 'Other']),
            $this->row(['isrc' => 'ZZ2', 'upc' => '9', 'track' => 'Alpha']),
        ])->json('data.id');
        $lines = CatalogRevenueLine::orderBy('row_number')->get();
        $target = ['release_id' => $release->id, 'track_id' => $track];
        $this->patchJson(self::BASE."/imports/$id/lines/{$lines[0]->id}", $target)->assertOk()->assertJsonCount(0, 'data.also_updated')->assertJsonPath('data.import.unmatched_count', 4);
        $this->patchJson(self::BASE."/imports/$id/lines/{$lines[0]->id}", $target + ['apply_to_similar' => true])->assertOk()
            ->assertJsonCount(1, 'data.also_updated')->assertJsonPath('data.also_updated.0.row_number', 3)->assertJsonPath('data.also_updated.0.upc', '9');
        $this->assertSame(['manual', 'manual', null, null, null], CatalogRevenueLine::orderBy('row_number')->pluck('match_method')->all());
    }

    public function test_money_is_read_back_from_models_as_exact_strings(): void
    {
        $this->release($this->owner, '111', ['Alpha' => 'IDAAA2600001']);
        $this->setDefaultShare('70');
        $this->postedImport([$this->row(['net' => '10.0000000001', 'gross' => '12.5'])]);
        $line = CatalogRevenueLine::sole();
        $this->assertSame(['12.5000000000', '10.0000000001', '7.0000000001', '70.00'], [$line->gross, $line->net, $line->artist_net, $line->share_pct]);
        $this->assertSame('10.0000000001', CatalogReportImport::sole()->total_net);
        $this->assertSame('7.00', CatalogLedgerEntry::sole()->amount);
    }

    public function test_values_that_do_not_fit_the_money_columns_return_422_with_the_row(): void
    {
        $huge = '10000000000';
        $cases = [
            'Row 2: Gross is out of range.' => [$this->row(['gross' => $huge])],
            'Row 2: Net is out of range.' => [$this->row(['net' => '-'.$huge])],
            'Row 3: Net is not a number.' => [$this->row(), $this->row(['net' => '1e500000'])],
            'The Net total is out of range.' => [$this->row(['net' => '9999999999']), $this->row(['net' => '9999999999'])],
        ];
        foreach ($cases as $message => $rows) {
            $this->upload($rows, summary: '1')->assertUnprocessable()->assertJsonPath('errors.file.0', $message);
        }
        $fees = $this->row();
        $fees[22] = $huge;
        $this->upload([$fees], summary: '1')->assertUnprocessable()->assertJsonPath('errors.file.0', 'Row 2: Fees is out of range.');
        $this->assertDatabaseCount('catalog_report_imports', 0);
        $this->assertCount(0, Storage::disk('catalog')->allFiles());
    }

    public function test_errors_name_the_real_worksheet_row_even_after_blank_rows(): void
    {
        $this->send($this->workbook([self::HEADERS, [''], [''], $this->row(['net' => 'abc'])]))->assertUnprocessable()->assertJsonPath('errors.file.0', 'Row 4: Net is not a number.');
    }

    public function test_a_file_that_cannot_be_deleted_keeps_the_import_so_discard_can_be_retried(): void
    {
        $id = $this->upload([$this->row(['isrc' => 'ZZ'])])->json('data.id');
        $real = Storage::disk('catalog');
        $broken = \Mockery::mock($real)->makePartial();
        $broken->shouldReceive('delete')->andReturn(false);
        Storage::set('catalog', $broken);
        $this->deleteJson(self::BASE."/imports/$id")->assertStatus(503);
        $this->assertDatabaseHas('catalog_report_imports', ['id' => $id, 'status' => 'previewed']);
        $this->assertDatabaseCount('catalog_revenue_lines', 1);
        Storage::set('catalog', $real);
        $this->deleteJson(self::BASE."/imports/$id")->assertOk();
        $this->assertDatabaseHas('catalog_report_imports', ['id' => $id, 'status' => 'discarded']);
    }

    public function test_a_upc_shared_by_two_owners_is_never_resolved_by_the_title(): void
    {
        $this->release($this->owner, '777', ['Alpha – Original' => null]);
        $this->release($this->other, '777', ['Alpha' => null]);
        $this->upload([
            $this->row(['isrc' => 'IDQQQ2600001', 'upc' => '777', 'track' => 'Alpha']),
            $this->row(['isrc' => '', 'upc' => '777', 'track' => 'Alpha – Original']),
        ])->assertCreated()->assertJsonPath('data.unmatched_count', 2);
    }

    public function test_one_owners_releases_under_one_upc_are_told_apart_by_title_only_when_unambiguous(): void
    {
        $first = $this->release($this->owner, '888', ['Alpha' => null]);
        $this->release($this->owner, '888', ['Beta' => null]);
        $this->release($this->owner, '888', ['Beta' => null]);
        $this->upload([
            $this->row(['isrc' => '', 'upc' => '888', 'track' => 'Alpha']),
            $this->row(['isrc' => '', 'upc' => '888', 'track' => 'Beta']),
        ])->assertCreated()->assertJsonPath('data.matched_count', 1);
        $this->assertSame([$first->id, null], CatalogRevenueLine::orderBy('row_number')->pluck('release_id')->all());
    }

    public function test_a_punctuation_only_title_is_never_similar_to_an_untitled_row(): void
    {
        $release = $this->release($this->owner, '111', ['Alpha' => null]);
        $id = $this->upload([
            $this->row(['isrc' => 'ZZ1', 'upc' => '9', 'track' => '!!!']),
            $this->row(['isrc' => 'ZZ1', 'upc' => '9', 'track' => '']),
        ])->json('data.id');
        $first = CatalogRevenueLine::orderBy('row_number')->first();
        $this->patchJson(self::BASE."/imports/$id/lines/$first->id", ['release_id' => $release->id, 'track_id' => $release->metadata['tracks'][0]['id'], 'apply_to_similar' => true])
            ->assertOk()->assertJsonCount(0, 'data.also_updated')->assertJsonPath('data.import.unmatched_count', 1);
    }

    public function test_the_total_range_check_does_not_depend_on_row_order(): void
    {
        $rows = fn (array $nets) => array_map(fn (string $net) => $this->row(['net' => $net, 'gross' => $net]), $nets);
        foreach ([['9000000000', '9000000000', '-9000000000'], ['9000000000', '-9000000000', '9000000000']] as $nets) {
            $this->upload($rows($nets), summary: '9000000000')->assertCreated()->assertJsonPath('data.total_net', '9000000000.0000000000');
        }
    }

    public function test_a_disk_that_throws_on_delete_keeps_the_import_so_discard_can_be_retried(): void
    {
        $id = $this->upload([$this->row(['isrc' => 'ZZ'])])->json('data.id');
        $real = Storage::disk('catalog');
        $broken = \Mockery::mock($real)->makePartial();
        $broken->shouldReceive('delete')->andThrow(new \RuntimeException('Permission denied.'));
        Storage::set('catalog', $broken);
        $this->deleteJson(self::BASE."/imports/$id")->assertStatus(503);
        $this->assertDatabaseHas('catalog_report_imports', ['id' => $id, 'status' => 'previewed']);
        $this->assertDatabaseCount('catalog_revenue_lines', 1);
        Storage::set('catalog', $real);
        $this->deleteJson(self::BASE."/imports/$id")->assertOk();
    }

    private function setMetadata(CatalogRelease $release, array $releaseLevel, array $track = []): void
    {
        $metadata = $release->metadata;
        $metadata = array_merge($metadata, $releaseLevel);
        $metadata['tracks'][0] = array_merge($metadata['tracks'][0], $track);
        $release->metadata = $metadata;
        $release->save();
    }

    private function release(User $owner, string $upc, array $tracks, string $status = 'live'): CatalogRelease
    {
        $list = [];
        $isrcs = [];
        foreach ($tracks as $title => $isrc) {
            $trackId = (string) Str::uuid();
            $list[] = ['id' => $trackId, 'title' => $title];
            if ($isrc !== null) {
                $isrcs[] = ['track_id' => $trackId, 'isrc' => $isrc];
            }
        }

        return CatalogRelease::create(['user_id' => $owner->id, 'type' => 'music', 'title' => "Release $upc", 'status' => $status, 'metadata' => ['tracks' => $list], 'distribution' => ['reference' => "REF-$upc", 'upc' => $upc, 'isrcs' => $isrcs]]);
    }

    private function row(array $values = []): array
    {
        $values += ['isrc' => 'IDAAA2600001', 'upc' => '111', 'track' => 'Alpha', 'store' => 'Spotify', 'month' => '2026-10 ', 'currency' => 'USD', 'net' => 1, 'gross' => 2, 'quantity' => 10];

        return ['Album', $values['track'], 'Artist', 'Label', $values['upc'], $values['isrc'], 'Track', $values['store'], 'ID', 'Stream', $values['month'], '2026-11-30', 'EUR', 1.1, 1.1, $values['currency'], $values['gross'], $values['quantity'], 0, 0, 0.1, 70, 0.3, $values['net']];
    }

    private function workbook(array $rows, ?string $summary = '', string $sheet = 'Masters'): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'report-');
        $this->files[] = $path;
        $writer = new Writer;
        $writer->openToFile($path);
        $writer->getCurrentSheet()->setName($sheet);
        foreach ($rows as $row) {
            $writer->addRow(Row::fromValues($row, detectFormulas: false));
        }
        if ($summary !== null && $summary !== '') {
            $writer->addNewSheetAndMakeItCurrent()->setName('Summary');
            $writer->addRow(Row::fromValues(['Monthly report']));
            $writer->addRow(Row::fromValues(['Net', $summary]));
        }
        $writer->close();

        return new UploadedFile($path, 'Details.xlsx', null, null, true);
    }

    private function send(UploadedFile $file, string $month = '2026-11')
    {
        return $this->actingAs($this->admin, 'api')->post(self::BASE.'/imports', ['file' => $file, 'accounted_month' => $month], ['Accept' => 'application/json']);
    }

    /** `$summary` defaults to the exact Net of the rows; null leaves the workbook without a Summary sheet. */
    private function upload(array $rows, string $month = '2026-11', ?string $summary = 'auto')
    {
        if ($summary === 'auto') {
            $summary = '0';
            foreach ($rows as $row) {
                $net = $row[23];
                try {
                    $summary = Decimal::add($summary, Decimal::parse($net));
                } catch (\InvalidArgumentException) {
                    $summary = '0';
                }
            }
        }

        return $this->send($this->workbook([self::HEADERS, ...$rows], $summary), $month);
    }

    private function postedImport(array $rows, string $month = '2026-11'): string
    {
        $id = $this->upload($rows, $month)->assertCreated()->json('data.id');
        $this->postJson(self::BASE."/imports/$id/post")->assertOk();

        return $id;
    }

    private function setDefaultShare(string $share): void
    {
        $this->actingAs($this->admin, 'api')->putJson(self::BASE.'/shares/default', ['share_pct' => $share])->assertOk();
    }

    private function balance(User $user): string
    {
        return Decimal::ledger(CatalogLedgerEntry::where('owner_id', $user->id)->get()->reduce(fn (string $sum, $entry) => Decimal::add($sum, Decimal::parse($entry->amount)), '0'));
    }
}
