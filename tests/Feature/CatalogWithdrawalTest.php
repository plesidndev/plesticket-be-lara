<?php

namespace Tests\Feature;

use App\Enums\Permission;
use App\Models\CatalogLedgerEntry;
use App\Models\CatalogWithdrawal;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class CatalogWithdrawalTest extends TestCase
{
    use RefreshDatabase;

    private const MINE = '/api/catalog/earnings';

    private const ADMIN = '/api/admin/catalog/withdrawals';

    private User $admin;

    private User $owner;

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('catalog');
        config()->set('catalog.disk', 'catalog');
        $this->admin = User::factory()->create(['role' => 'SUPER_ADMIN', 'is_active' => true]);
        $this->owner = User::factory()->create(['is_plesconnect_user' => true, 'is_active' => true, 'role' => 'REGISTERED_USER']);
        $this->other = User::factory()->create(['is_plesconnect_user' => true, 'is_active' => true, 'role' => 'REGISTERED_USER']);
    }

    public function test_the_creator_sees_why_a_withdrawal_is_not_possible_yet(): void
    {
        $this->context()->assertOk()->assertJsonPath('data.balance', '0.00')->assertJsonPath('data.minimum', '100.00')
            ->assertJsonPath('data.can_request', false)->assertJsonPath('data.blocked_reason', 'below_minimum')->assertJsonPath('data.payout_method', null);
        $this->earn($this->owner, '150.00');
        $this->context()->assertJsonPath('data.blocked_reason', 'no_payout_method')->assertJsonPath('data.can_request', false);
        $this->saveBank();
        $this->context()->assertJsonPath('data.can_request', true)->assertJsonPath('data.blocked_reason', null)->assertJsonPath('data.balance', '150.00');
    }

    public function test_the_account_number_is_encrypted_at_rest_and_masked_for_its_owner(): void
    {
        $this->saveBank('1234-5678 9012')->assertOk()->assertJsonPath('data.account_number_masked', '•••• 9012')->assertJsonMissingPath('data.account_number');
        $stored = DB::table('catalog_payout_methods')->value('account_number');
        $this->assertStringNotContainsString('123456789012', $stored);
        $this->assertSame('123456789012', decrypt($stored, false));
        $this->assertStringNotContainsString('123456789012', $this->context()->getContent());
        $this->saveBank('12ab')->assertUnprocessable()->assertJsonValidationErrors('account_number');
    }

    public function test_a_request_reserves_the_money_at_once_and_only_one_can_be_open(): void
    {
        $this->earn($this->owner, '250.00');
        $this->saveBank();

        $response = $this->withdraw('120.50')->assertCreated()->assertJsonPath('data.status', 'requested')->assertJsonPath('data.amount', '120.50')
            ->assertJsonPath('data.account_number_masked', '•••• 9012')->assertJsonMissingPath('data.account_number');

        $this->assertStringNotContainsString('123456789012', $response->getContent());
        $this->assertStringNotContainsString('123456789012', DB::table('catalog_withdrawals')->value('account_number'));
        $this->assertDatabaseHas('catalog_ledger_entries', ['owner_id' => $this->owner->id, 'type' => 'withdrawal']);
        $this->context()->assertJsonPath('data.balance', '129.50')->assertJsonPath('data.blocked_reason', 'open_request');
        $this->withdraw('100.00')->assertConflict();
        $this->assertSame(1, CatalogWithdrawal::count());
        $this->assertSame(2, CatalogLedgerEntry::count());
    }

    public function test_the_database_refuses_a_second_open_withdrawal(): void
    {
        $this->earn($this->owner, '500.00');
        $this->saveBank();
        $this->withdraw('100.00')->assertCreated();
        $entry = $this->earn($this->owner, '1.00');

        $this->expectException(UniqueConstraintViolationException::class);
        CatalogWithdrawal::create(['owner_id' => $this->owner->id, 'request_key' => (string) Str::uuid(), 'amount' => '100.00', 'status' => 'processing', 'method' => 'bank', 'bank_name' => 'BCA', 'account_number' => '123456', 'account_holder' => 'A', 'ledger_entry_id' => $entry->id]);
    }

    public function test_the_amount_must_be_between_the_minimum_and_the_balance_with_at_most_two_decimals(): void
    {
        $this->withdraw('100.00')->assertUnprocessable()->assertJsonValidationErrors('payout_method');
        $this->earn($this->owner, '200.00');
        $this->saveBank();
        foreach (['99.99', '200.01', '150.001', '-150', '0', 'abc', '1e3'] as $amount) {
            $this->withdraw($amount)->assertUnprocessable()->assertJsonValidationErrors('amount');
        }
        $this->assertSame(0, CatalogWithdrawal::count());
        $this->assertSame(1, CatalogLedgerEntry::count());
        $this->withdraw('200')->assertCreated()->assertJsonPath('data.amount', '200.00');
        $this->context()->assertJsonPath('data.balance', '0.00');
    }

    public function test_a_negative_balance_blocks_new_withdrawals(): void
    {
        $this->earn($this->owner, '150.00');
        $this->saveBank();
        $this->earn($this->owner, '-200.00');

        $this->context()->assertJsonPath('data.balance', '-50.00')->assertJsonPath('data.blocked_reason', 'below_minimum');
        $this->withdraw('100.00')->assertUnprocessable()->assertJsonValidationErrors('amount');
    }

    public function test_the_admin_processes_and_pays_with_a_rate_and_a_proof(): void
    {
        $id = $this->requested('120.50');

        $this->actingAs($this->admin, 'api')->postJson(self::ADMIN."/$id/paid")->assertUnprocessable()->assertJsonValidationErrors(['exchange_rate', 'proof']);
        $this->pay($id)->assertConflict();
        $this->postJson(self::ADMIN."/$id/process")->assertOk()->assertJsonPath('data.status', 'processing')->assertJsonMissingPath('data.account_number')->assertJsonPath('data.account_number_masked', '•••• 9012');
        $this->getJson(self::ADMIN."/$id")->assertOk()->assertJsonPath('data.account_number', '123456789012');
        $this->postJson(self::ADMIN."/$id/process")->assertConflict();
        $this->assertEmpty(Storage::disk('catalog')->allFiles('withdrawal-proofs'));

        $this->pay($id, '16250.5')->assertOk()->assertJsonPath('data.status', 'paid')->assertJsonPath('data.exchange_rate', '16250.5000000000')
            ->assertJsonPath('data.amount_idr', '1958185.25')->assertJsonPath('data.has_proof', true);

        $this->assertCount(1, Storage::disk('catalog')->allFiles('withdrawal-proofs'));
        $this->pay($id)->assertConflict();
        $this->actingAs($this->admin, 'api')->postJson(self::ADMIN."/$id/reject", ['reason' => 'late'])->assertConflict();
        $this->assertCount(1, Storage::disk('catalog')->allFiles('withdrawal-proofs'));
        $this->context()->assertJsonPath('data.balance', '79.50')->assertJsonPath('data.has_open', false);
    }

    public function test_the_proof_must_be_a_pdf_or_an_image(): void
    {
        $id = $this->requested('100.00');
        $this->actingAs($this->admin, 'api')->postJson(self::ADMIN."/$id/process")->assertOk();

        $this->post(self::ADMIN."/$id/paid", ['exchange_rate' => '16000', 'proof' => UploadedFile::fake()->create('proof.exe', 5, 'application/octet-stream')], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('proof');
        $this->post(self::ADMIN."/$id/paid", ['exchange_rate' => '0', 'proof' => $this->proof()], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('exchange_rate');
        $this->assertSame('processing', CatalogWithdrawal::sole()->status);
    }

    public function test_the_proof_is_downloadable_only_by_admins_and_the_owner_once_paid(): void
    {
        $id = $this->requested('100.00');
        $this->actingAs($this->owner, 'api')->getJson(self::MINE."/withdrawals/$id/proof")->assertNotFound();
        $this->actingAs($this->admin, 'api')->postJson(self::ADMIN."/$id/process")->assertOk();
        $this->pay($id)->assertOk();

        $this->actingAs($this->owner, 'api')->get(self::MINE."/withdrawals/$id/proof")->assertOk()->assertDownload('transfer.pdf');
        $this->actingAs($this->admin, 'api')->get(self::ADMIN."/$id/proof")->assertOk()->assertDownload('transfer.pdf');
        $this->actingAs($this->other, 'api')->getJson(self::MINE."/withdrawals/$id/proof")->assertNotFound();
        $this->actingAs($this->owner, 'api')->getJson(self::ADMIN."/$id/proof")->assertForbidden();
    }

    public function test_the_proof_and_admin_routes_require_sign_in(): void
    {
        $id = (string) Str::uuid();

        $this->getJson(self::ADMIN."/$id/proof")->assertUnauthorized();
        $this->getJson(self::MINE."/withdrawals/$id/proof")->assertUnauthorized();
        $this->postJson(self::MINE.'/withdrawals', ['amount' => '100'])->assertUnauthorized();
    }

    public function test_rejecting_returns_the_money_exactly_once_and_needs_a_reason(): void
    {
        $id = $this->requested('150.00');

        $this->actingAs($this->admin, 'api')->postJson(self::ADMIN."/$id/reject", [])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->postJson(self::ADMIN."/$id/reject", ['reason' => 'Name does not match the bank account.'])->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->postJson(self::ADMIN."/$id/reject", ['reason' => 'again'])->assertConflict();
        $this->postJson(self::ADMIN."/$id/process")->assertConflict();

        $this->assertSame(1, CatalogLedgerEntry::where('type', 'reversal')->count());
        $this->context()->assertJsonPath('data.balance', '200.00')->assertJsonPath('data.can_request', true);
        $this->actingAs($this->owner, 'api')->getJson(self::MINE.'/withdrawals')->assertOk()->assertJsonPath('data.0.status', 'rejected')
            ->assertJsonPath('data.0.reason', 'Name does not match the bank account.');

        // Even if the status were wrong, the unique `reverses_id` stops a second reversal.
        CatalogWithdrawal::query()->update(['status' => 'processing']);
        $this->actingAs($this->admin, 'api')->postJson(self::ADMIN."/$id/reject", ['reason' => 'x'])->assertConflict();
        $this->assertSame(1, CatalogLedgerEntry::where('type', 'reversal')->count());
    }

    public function test_an_account_sees_only_its_own_withdrawals(): void
    {
        $this->requested('100.00');
        $this->actingAs($this->other, 'api')->getJson(self::MINE.'/withdrawals')->assertOk()->assertJsonPath('meta.total', 0);
        $this->actingAs($this->other, 'api')->getJson(self::MINE.'/withdrawals/context')->assertJsonPath('data.balance', '0.00')->assertJsonPath('data.payout_method', null);
    }

    public function test_the_admin_queue_is_filtered_and_masks_account_numbers(): void
    {
        $id = $this->requested('100.00');

        $list = $this->actingAs($this->admin, 'api')->getJson(self::ADMIN.'?status=requested&q='.urlencode($this->owner->email))->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.owner.email', $this->owner->email)->assertJsonMissingPath('data.0.account_number');
        $this->assertStringNotContainsString('123456789012', $list->getContent());
        $this->getJson(self::ADMIN.'?status=paid')->assertJsonPath('meta.total', 0);
        $this->getJson(self::ADMIN.'?q=%25%25')->assertJsonPath('meta.total', 0);
        $this->getJson(self::ADMIN."/$id")->assertOk()->assertJsonPath('data.account_number', '123456789012');
    }

    public function test_money_actions_need_the_payout_permissions(): void
    {
        $id = $this->requested('100.00');
        $viewer = User::factory()->create(['role' => 'ADMIN', 'is_active' => true]);
        $viewer->permissions()->create(['permission' => Permission::WithdrawalsView->value, 'granted_at' => now()]);
        $outsider = User::factory()->create(['role' => 'ADMIN', 'is_active' => true]);
        $outsider->permissions()->create(['permission' => Permission::CatalogView->value, 'granted_at' => now()]);

        $this->actingAs($viewer, 'api')->getJson(self::ADMIN)->assertOk();
        $this->postJson(self::ADMIN."/$id/process")->assertForbidden();
        $this->postJson(self::ADMIN."/$id/reject", ['reason' => 'x'])->assertForbidden();
        $this->putJson(self::ADMIN.'/settings', ['minimum' => '50'])->assertForbidden();
        $this->actingAs($outsider, 'api')->getJson(self::ADMIN)->assertForbidden();
        $this->actingAs($this->owner, 'api')->getJson(self::ADMIN)->assertForbidden();
    }

    public function test_the_admin_changes_the_minimum(): void
    {
        $this->actingAs($this->admin, 'api')->getJson(self::ADMIN.'/settings')->assertJsonPath('data.minimum', '100.00');
        $this->putJson(self::ADMIN.'/settings', ['minimum' => '25.5'])->assertOk()->assertJsonPath('data.minimum', '25.50');
        foreach (['0', '1.001', '-5', ''] as $minimum) {
            $this->putJson(self::ADMIN.'/settings', ['minimum' => $minimum])->assertUnprocessable();
        }
        $this->earn($this->owner, '30.00');
        $this->saveBank();
        $this->withdraw('25.50')->assertCreated();
    }

    public function test_sending_a_submission_again_never_reserves_more_money(): void
    {
        $this->earn($this->owner, '250.00');
        $this->saveBank();
        $key = (string) Str::uuid();
        $id = $this->withdraw('100.00', $key)->assertCreated()->json('data.id');

        $this->withdraw('100.00', $key)->assertOk()->assertJsonPath('data.id', $id);
        $this->actingAs($this->admin, 'api')->postJson(self::ADMIN."/$id/process")->assertOk();
        $this->pay($id)->assertOk();
        $this->withdraw('100.00', $key)->assertOk()->assertJsonPath('data.id', $id)->assertJsonPath('data.status', 'paid');
        $this->withdraw('120.00', $key)->assertConflict();

        $this->assertSame(1, CatalogWithdrawal::count());
        $this->context()->assertJsonPath('data.balance', '150.00');
    }

    public function test_the_amount_must_be_sent_as_text_with_a_submission_key(): void
    {
        $this->earn($this->owner, '250.00');
        $this->saveBank();
        $this->actingAs($this->owner, 'api')->postJson(self::MINE.'/withdrawals', ['amount' => 100, 'request_key' => (string) Str::uuid()])
            ->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->postJson(self::MINE.'/withdrawals', ['amount' => '100'])->assertUnprocessable()->assertJsonValidationErrors('request_key');
        $this->assertSame(0, CatalogWithdrawal::count());
    }

    public function test_organizer_payout_permissions_do_not_reach_creator_withdrawals(): void
    {
        $staff = User::factory()->create(['role' => 'ADMIN', 'is_active' => true]);
        foreach ([Permission::ConsoleAccess, Permission::PayoutsView, Permission::PayoutsManage] as $permission) {
            $staff->permissions()->create(['permission' => $permission->value, 'granted_at' => now()]);
        }

        $this->actingAs($staff, 'api')->getJson(self::ADMIN)->assertForbidden();
    }

    public function test_the_balance_is_summed_from_a_single_read_of_the_ledger(): void
    {
        DB::table('catalog_ledger_entries')->insert(array_fill(0, 1001, [
            'owner_id' => $this->owner->id, 'type' => 'revenue', 'amount' => '1.00', 'currency' => 'USD',
            'reference_month' => '2026-11-01', 'description' => 'Report', 'created_by' => $this->admin->id, 'created_at' => now(),
        ]));
        $reads = 0;
        DB::listen(function ($query) use (&$reads) {
            $reads += preg_match('/from .catalog_ledger_entries./', $query->sql) === 1 ? 1 : 0;
        });

        $this->context()->assertOk()->assertJsonPath('data.balance', '1001.00');

        $this->assertSame(1, $reads);
    }

    private function earn(User $user, string $amount): CatalogLedgerEntry
    {
        return CatalogLedgerEntry::create(['owner_id' => $user->id, 'type' => 'adjustment', 'amount' => $amount, 'reference_month' => '2026-10-01', 'description' => 'Test', 'created_by' => $this->admin->id]);
    }

    private function context(): TestResponse
    {
        return $this->actingAs($this->owner, 'api')->getJson(self::MINE.'/withdrawals/context');
    }

    private function saveBank(string $number = '123456789012'): TestResponse
    {
        return $this->actingAs($this->owner, 'api')->putJson(self::MINE.'/payout-method', ['bank_name' => 'BCA', 'account_number' => $number, 'account_holder' => 'Dewi Lestari']);
    }

    private function withdraw(string $amount, ?string $requestKey = null): TestResponse
    {
        return $this->actingAs($this->owner, 'api')->postJson(self::MINE.'/withdrawals', ['amount' => $amount, 'request_key' => $requestKey ?? (string) Str::uuid()]);
    }

    private function requested(string $amount): string
    {
        $this->earn($this->owner, '200.00');
        $this->saveBank();

        return $this->withdraw($amount)->assertCreated()->json('data.id');
    }

    private function proof(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('transfer.pdf', "%PDF-1.4\n%%EOF\n");
    }

    private function pay(string $id, string $rate = '16000'): TestResponse
    {
        return $this->actingAs($this->admin, 'api')->post(self::ADMIN."/$id/paid", ['exchange_rate' => $rate, 'proof' => $this->proof()], ['Accept' => 'application/json']);
    }
}
