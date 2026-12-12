<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalog_ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('owner_id')->constrained('users')->restrictOnDelete();
            // revenue, reversal, withdrawal, adjustment. Entries are append-only; a mistake is corrected by a reversal.
            $table->string('type', 12);
            $table->decimal('amount', 14, 2);
            $table->string('currency', 3)->default('USD');
            $table->date('reference_month');
            // Compared exactly on every driver: "YouTube" and "Youtube" are separate entries, not a duplicate.
            $store = $table->string('store', 100)->nullable();
            if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                $store->collation('utf8mb4_bin');
            }
            $table->foreignUuid('import_id')->nullable()->constrained('catalog_report_imports')->restrictOnDelete();
            $table->foreignId('reverses_id')->nullable()->unique()->constrained('catalog_ledger_entries')->restrictOnDelete();
            $table->string('description');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at')->useCurrent();
            // One revenue entry (and at most one reversal) per owner x store x transaction month of an import.
            $table->unique(['import_id', 'owner_id', 'store', 'reference_month', 'type'], 'catalog_ledger_entries_import_group_unique');
            $table->index(['owner_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalog_ledger_entries');
    }
};
