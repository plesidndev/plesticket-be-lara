<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalog_withdrawals', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('owner_id')->constrained('users')->restrictOnDelete();
            // One per submission: sending it again returns the first result instead of reserving more money.
            $table->uuid('request_key');
            $table->decimal('amount', 14, 2);
            $table->string('currency', 3)->default('USD');
            // requested -> processing -> paid; requested or processing -> rejected
            $table->string('status', 12)->default('requested');
            // Bank details as they were when the money was asked for.
            $table->string('method', 20);
            $table->string('bank_name', 100);
            $table->text('account_number');
            $table->string('account_holder', 150);
            $table->foreignId('ledger_entry_id')->unique()->constrained('catalog_ledger_entries')->restrictOnDelete();
            $table->string('reason', 500)->nullable();
            $table->decimal('exchange_rate', 14, 4)->nullable();
            $table->decimal('amount_idr', 20, 2)->nullable();
            $table->string('proof_path')->nullable();
            $table->string('proof_name')->nullable();
            $table->string('proof_mime', 50)->nullable();
            $table->foreignId('processed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('processed_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->timestamps();
            $table->unique(['owner_id', 'request_key']);
            $table->index(['status', 'created_at']);
            $table->index(['owner_id', 'created_at']);
        });
        // One open withdrawal per account.
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            Schema::table('catalog_withdrawals', function (Blueprint $table) {
                $table->unsignedBigInteger('open_owner_id')->nullable()->virtualAs("CASE WHEN status IN ('requested', 'processing') THEN owner_id END")->unique('catalog_withdrawals_one_open_per_owner');
            });

            return;
        }
        DB::statement("CREATE UNIQUE INDEX catalog_withdrawals_one_open_per_owner ON catalog_withdrawals (owner_id) WHERE status IN ('requested', 'processing')");
    }

    public function down(): void
    {
        Schema::dropIfExists('catalog_withdrawals');
    }
};
