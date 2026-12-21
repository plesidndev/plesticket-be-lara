<?php

namespace Tests\Feature;

use App\Enums\Permission;
use App\Models\CatalogLedgerEntry;
use App\Models\CatalogRelease;
use App\Models\CatalogReportImport;
use App\Models\CatalogRevenueLine;
use App\Models\User;
use App\Repositories\CatalogRevenueRepository;
use App\Repositories\CatalogWithdrawalRepository;
use App\Repositories\Contracts\CatalogRevenueRepositoryInterface;
use App\Repositories\Contracts\CatalogWithdrawalRepositoryInterface;
use App\Services\Catalog\Revenue\Decimal;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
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

    public function test_overrides_carry_names_and_accounts_can_be_searched_by_name_or_email(): void
    {
        $this->release($this->owner, '8991100000013', ['Langit' => null]);
        // A second owner: a scalar subquery would pass on SQLite and fail on MySQL and PostgreSQL.
        $this->release($this->other, '8991100000020', ['Senja' => null]);
        $this->putJson(self::BASE."/shares/accounts/{$this->owner->id}", ['share_pct' => '80'])->assertOk();
        $this->getJson(self::BASE.'/shares')->assertJsonPath('data.accounts.0.label', $this->owner->name.' · '.$this->owner->email);
        $this->getJson(self::BASE.'/accounts?search='.urlencode(mb_strtoupper($this->owner->email)))->assertOk()->assertJsonPath('data.0.id', $this->owner->id)->assertJsonCount(1, 'data');
        $this->getJson(self::BASE.'/accounts?search='.urlencode('%'))->assertOk()->assertJsonCount(0, 'data');
        $this->getJson(self::BASE.'/accounts')->assertUnprocessable();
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

    public function test_earnings_expose_only_the_creators_artist_net_quantity_and_dates(): void
    {
        $release = $this->release($this->owner, '111', ['Alpha' => 'IDAAA2600001', 'Beta' => 'IDAAA2600002']);
        $this->release($this->other, '222', ['Gamma' => 'IDBBB2600001']);
        $this->setDefaultShare('50');
        $this->postedImport([
            $this->row(['net' => '10', 'gross' => '20', 'quantity' => 5]),
            $this->row(['isrc' => 'IDAAA2600002', 'track' => 'Beta', 'net' => '4', 'store' => 'Deezer', 'quantity' => 2, 'month' => '2026-09']),
            $this->row(['isrc' => 'IDBBB2600001', 'net' => '100', 'quantity' => 1000]),
        ]);

        $this->actingAs($this->owner, 'api');
        $balance = $this->getJson('/api/catalog/earnings/balance')->assertOk()->json('data');
        $this->assertSame(['balance' => '7.00', 'currency' => 'USD'], $balance);

        $ledger = $this->getJson('/api/catalog/earnings/ledger')->assertOk()->json('data');
        $this->assertCount(2, $ledger);
        $this->assertSame(['id', 'type', 'amount', 'currency', 'reference_month', 'store', 'created_at', 'running_balance'], array_keys($ledger[0]));
        $this->assertSame(['7.00', '2.00'], [$ledger[0]['running_balance'], $ledger[1]['running_balance']]);

        $monthly = $this->getJson('/api/catalog/earnings/monthly')->assertOk()->json('data');
        $this->assertSame(['currency', 'months'], array_keys($monthly));
        $this->assertSame([['accounted_month' => '2026-11', 'artist_net' => '7.0000000000']], $monthly['months']);

        $stats = $this->getJson('/api/catalog/earnings/stats')->assertOk()->json('data');
        $this->assertSame(['currency', 'totals', 'by_month', 'by_track', 'by_artist', 'by_store', 'by_country', 'others'], array_keys($stats));
        $this->assertSame(['artist', 'artist_net', 'quantity'], array_keys($stats['by_artist'][0]));
        $this->assertSame(['artist_net' => '0.0000000000', 'quantity' => 0, 'count' => 0], $stats['others']['by_track']);
        $this->assertSame(['artist_net' => '7.0000000000', 'quantity' => 7], $stats['totals']);
        $this->assertSame(['month', 'artist_net', 'quantity'], array_keys($stats['by_month'][0]));
        $this->assertSame(['2026-09', '2026-10'], array_column($stats['by_month'], 'month'));
        $this->assertSame(['release_id', 'track_id', 'release_title', 'track_title', 'artist_net', 'quantity'], array_keys($stats['by_track'][0]));
        $this->assertSame(['Alpha', 'Beta'], array_column($stats['by_track'], 'track_title'));
        $this->assertSame(['store', 'artist_net', 'quantity'], array_keys($stats['by_store'][0]));
        $this->assertSame(['country', 'artist_net', 'quantity'], array_keys($stats['by_country'][0]));
        $this->assertSame('ID', $stats['by_country'][0]['country']);
        $this->getJson('/api/catalog/earnings/stats?from=2026-10&to=2026-10')->assertOk()->assertJsonPath('data.totals.quantity', 5);
        $this->getJson("/api/catalog/earnings/stats?release_id={$release->id}")->assertOk()->assertJsonPath('data.totals.quantity', 7);
        $this->getJson('/api/catalog/earnings/stats?from=2026-11&to=2026-10')->assertUnprocessable();
        $this->getJson('/api/catalog/earnings/stats?release_id=nope')->assertUnprocessable();

        $detail = $this->getJson("/api/catalog/releases/{$release->id}")->assertOk()->json('data.revenue');
        $this->assertSame(['artist_net', 'quantity', 'tracks'], array_keys($detail));
        $this->assertSame(['track_id', 'quantity', 'artist_net'], array_keys($detail['tracks'][0]));
        $this->assertSame([7, '7.0000000000'], [$detail['quantity'], $detail['artist_net']]);

        // Nothing about money the creator does not get, anywhere.
        foreach (['/api/catalog/earnings/ledger', '/api/catalog/earnings/monthly', '/api/catalog/earnings/stats', "/api/catalog/releases/{$release->id}"] as $url) {
            $body = $this->getJson($url)->getContent();
            foreach (['gross', 'fees', 'share', 'onerpm', 'owner_id', 'import_id', 'description'] as $forbidden) {
                $this->assertStringNotContainsStringIgnoringCase('"'.$forbidden, $body, "$url leaks $forbidden");
            }
        }
    }

    public function test_earnings_are_scoped_to_their_owner(): void
    {
        $mine = $this->release($this->owner, '111', ['Alpha' => 'IDAAA2600001']);
        $theirs = $this->release($this->other, '222', ['Gamma' => 'IDBBB2600001']);
        $this->setDefaultShare('100');
        $this->postedImport([$this->row(['net' => '3']), $this->row(['isrc' => 'IDBBB2600001', 'net' => '8', 'quantity' => 4])]);
        $this->actingAs($this->other, 'api');
        $this->getJson('/api/catalog/earnings/balance')->assertJsonPath('data.balance', '8.00');
        $this->getJson("/api/catalog/earnings/stats?release_id={$mine->id}")->assertOk()->assertJsonPath('data.totals.artist_net', '0.0000000000')->assertJsonCount(0, 'data.by_track');
        $this->getJson("/api/catalog/releases/{$mine->id}")->assertNotFound();
        $this->actingAs($this->owner, 'api')->getJson("/api/catalog/releases/{$theirs->id}")->assertNotFound();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/catalog/earnings/balance')->assertUnauthorized();
    }

    public function test_only_posted_imports_count_and_reimports_replace_statistics(): void
    {
        $this->release($this->owner, '111', ['Alpha' => 'IDAAA2600001']);
        $this->setDefaultShare('100');
        $this->postedImport([$this->row(['net' => '10', 'quantity' => 10])]);
        $this->upload([$this->row(['net' => '999', 'quantity' => 999])], month: '2026-12');
        $discarded = $this->upload([$this->row(['net' => '555', 'quantity' => 555])], month: '2027-01')->json('data.id');
        $this->actingAs($this->admin, 'api')->deleteJson(self::BASE."/imports/$discarded")->assertOk();
        $this->postedImport([$this->row(['net' => '4', 'quantity' => 4])]);
        $this->actingAs($this->owner, 'api');
        $this->getJson('/api/catalog/earnings/stats')->assertJsonPath('data.totals.artist_net', '4.0000000000')->assertJsonPath('data.totals.quantity', 4);
        $this->getJson('/api/catalog/earnings/monthly')->assertJsonCount(1, 'data.months')->assertJsonPath('data.months.0.artist_net', '4.0000000000');
        $this->getJson('/api/catalog/earnings/balance')->assertJsonPath('data.balance', '4.00');
        // The ledger keeps the whole history, reversal included, and its running balance ends at the balance.
        $ledger = $this->getJson('/api/catalog/earnings/ledger?limit=2')->assertOk()->assertJsonPath('meta.total', 3)->json('data');
        $this->assertSame(['4.00', '0.00'], array_column($ledger, 'running_balance'));
        $second = $this->getJson('/api/catalog/earnings/ledger?limit=2&page=2')->json('data');
        $this->assertSame(['10.00'], array_column($second, 'running_balance'));
        $this->assertSame(['revenue', 'reversal', 'revenue'], [...array_column($ledger, 'type'), ...array_column($second, 'type')]);
    }

    public function test_track_and_country_lists_are_bounded_and_the_rest_is_summed_into_others(): void
    {
        $this->release($this->owner, '111', ['Alpha' => 'IDAAA2600001', 'Beta' => 'IDAAA2600002', 'Gamma' => 'IDAAA2600003']);
        $this->setDefaultShare('100');
        $row = fn (string $isrc, string $track, string $net, string $country) => array_replace($this->row(['isrc' => $isrc, 'track' => $track, 'net' => $net, 'quantity' => 1]), [8 => $country]);
        $this->postedImport([
            $row('IDAAA2600001', 'Alpha', '3', 'ID'), $row('IDAAA2600002', 'Beta', '2', 'US'), $row('IDAAA2600003', 'Gamma', '1', 'SG'),
        ]);
        $this->actingAs($this->owner, 'api');
        $stats = $this->getJson('/api/catalog/earnings/stats?limit=2')->assertOk()->json('data');
        $this->assertSame(['Alpha', 'Beta'], array_column($stats['by_track'], 'track_title'));
        $this->assertSame(['ID', 'US'], array_column($stats['by_country'], 'country'));
        $this->assertSame(['artist_net' => '1.0000000000', 'quantity' => 1, 'count' => 1], $stats['others']['by_track']);
        $this->assertSame(['artist_net' => '1.0000000000', 'quantity' => 1, 'count' => 1], $stats['others']['by_country']);
        $this->assertSame(['artist_net' => '6.0000000000', 'quantity' => 3], $stats['totals']);
        foreach (['0', '501', 'all'] as $limit) {
            $this->getJson("/api/catalog/earnings/stats?limit=$limit")->assertUnprocessable()->assertJsonValidationErrors('limit');
        }
        $this->getJson('/api/catalog/earnings/stats?limit=500')->assertOk();
    }

    public function test_every_earnings_read_happens_inside_its_own_snapshot_transaction(): void
    {
        // Bound before any request: controllers are cached per route once built.
        $this->app->bind(CatalogRevenueRepositoryInterface::class, fn () => new class extends CatalogRevenueRepository
        {
            public function eachLedgerAmount(int $ownerId, ?int $afterId, callable $each): void
            {
                $this->record('amounts');
                parent::eachLedgerAmount($ownerId, $afterId, $each);
            }

            public function ledgerPage(int $ownerId, int $limit): LengthAwarePaginator
            {
                $this->record('page');

                return parent::ledgerPage($ownerId, $limit);
            }

            public function eachPostedLine(int $ownerId, array $filters, callable $each): void
            {
                $this->record('lines');
                parent::eachPostedLine($ownerId, $filters, $each);
            }

            public function releasesByIds(int $ownerId, array $ids): Collection
            {
                $this->record('releases');

                return parent::releasesByIds($ownerId, $ids);
            }

            private function record(string $read): void
            {
                config()->push('testing.reads', [$read, DB::transactionLevel()]);
            }
        });
        $release = $this->release($this->owner, '111', ['Alpha' => 'IDAAA2600001']);
        $this->setDefaultShare('100');
        $this->postedImport([$this->row(['net' => '1'])]);
        $this->actingAs($this->owner, 'api');
        $outside = DB::transactionLevel();
        foreach (['/api/catalog/earnings/balance', '/api/catalog/earnings/ledger', '/api/catalog/earnings/monthly', '/api/catalog/earnings/stats', "/api/catalog/releases/{$release->id}"] as $url) {
            config()->set('testing.reads', []);
            $this->getJson($url)->assertOk();
            $reads = config('testing.reads');
            $this->assertNotEmpty($reads, $url);
            foreach ($reads as [$read, $level]) {
                $this->assertGreaterThan($outside, $level, "$url read $read outside a transaction");
            }
        }
    }

    public function test_statistics_group_by_the_releases_primary_artist_owner_scoped_and_bounded(): void
    {
        $nara = $this->release($this->owner, '111', ['Alpha' => 'IDAAA2600001', 'Beta' => 'IDAAA2600002']);
        $budi = $this->release($this->owner, '222', ['Gamma' => 'IDCCC2600001']);
        $same = $this->release($this->owner, '333', ['Delta' => 'IDDDD2600001']);
        $foreign = $this->release($this->other, '444', ['Epsilon' => 'IDBBB2600001']);
        foreach ([[$nara, 'Nara'], [$budi, 'Budi'], [$same, 'Nara'], [$foreign, 'Nara']] as [$release, $name]) {
            $this->setMetadata($release, ['artists' => [['name' => 'Guest', 'role' => 'performer'], ['name' => $name, 'role' => 'primary']]]);
        }
        $this->setDefaultShare('100');
        $this->postedImport([
            $this->row(['isrc' => 'IDAAA2600001', 'upc' => '111', 'net' => '2', 'quantity' => 2]),
            $this->row(['isrc' => 'IDAAA2600002', 'upc' => '111', 'track' => 'Beta', 'net' => '1', 'quantity' => 1]),
            $this->row(['isrc' => 'IDCCC2600001', 'upc' => '222', 'track' => 'Gamma', 'net' => '5', 'quantity' => 5]),
            $this->row(['isrc' => 'IDDDD2600001', 'upc' => '333', 'track' => 'Delta', 'net' => '4', 'quantity' => 4]),
            $this->row(['isrc' => 'IDBBB2600001', 'upc' => '444', 'track' => 'Epsilon', 'net' => '99', 'quantity' => 99]),
        ]);
        $this->actingAs($this->owner, 'api');
        $stats = $this->getJson('/api/catalog/earnings/stats')->assertOk()->json('data');
        $this->assertSame([['artist' => 'Nara', 'artist_net' => '7.0000000000', 'quantity' => 7], ['artist' => 'Budi', 'artist_net' => '5.0000000000', 'quantity' => 5]], $stats['by_artist']);
        $limited = $this->getJson('/api/catalog/earnings/stats?limit=1')->assertOk()->json('data');
        $this->assertSame(['Nara'], array_column($limited['by_artist'], 'artist'));
        $this->assertSame(['artist_net' => '5.0000000000', 'quantity' => 5, 'count' => 1], $limited['others']['by_artist']);
        $this->getJson("/api/catalog/earnings/stats?release_id={$budi->id}")->assertJsonPath('data.by_artist.0.artist', 'Budi')->assertJsonCount(1, 'data.by_artist');
    }

    public function test_store_names_that_differ_only_in_case_post_as_separate_entries(): void
    {
        $this->release($this->owner, '111', ['Alpha' => 'IDAAA2600001']);
        $this->setDefaultShare('100');

        $this->postedImport([$this->row(['store' => 'YouTube', 'net' => '1']), $this->row(['store' => 'Youtube', 'net' => '2'])]);

        $this->assertSame(['YouTube', 'Youtube'], CatalogLedgerEntry::pluck('store')->sort()->values()->all());
    }

    public function test_posting_takes_the_withdrawal_lock_of_every_account_it_changes(): void
    {
        $this->release($this->owner, '111', ['Alpha' => 'IDAAA2600001']);
        $this->release($this->other, '222', ['Gamma' => 'IDBBB2600001']);
        $this->setDefaultShare('100');
        $locks = new class extends CatalogWithdrawalRepository
        {
            public array $accounts = [];

            public function lockAccount(int $ownerId): void
            {
                $this->accounts[] = $ownerId;
            }
        };
        $this->app->instance(CatalogWithdrawalRepositoryInterface::class, $locks);
        $owners = [$this->owner->id, $this->other->id];
        sort($owners);

        $this->postedImport([$this->row(['isrc' => 'IDBBB2600001']), $this->row()]);
        $this->assertSame($owners, $locks->accounts);

        // The replacement no longer pays the second account, but still takes its money back.
        $locks->accounts = [];
        $this->postedImport([$this->row()]);
        $this->assertSame($owners, $locks->accounts);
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
