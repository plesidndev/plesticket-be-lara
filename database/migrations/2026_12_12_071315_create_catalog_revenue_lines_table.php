<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalog_revenue_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('import_id')->constrained('catalog_report_imports')->restrictOnDelete();
            $table->unsignedInteger('row_number');
            $table->foreignUuid('release_id')->nullable()->constrained('catalog_releases')->restrictOnDelete();
            $table->uuid('track_id')->nullable();
            $table->foreignId('owner_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('upc', 20)->nullable();
            $table->string('isrc', 20)->nullable();
            $table->string('album_title')->nullable();
            $table->string('track_title')->nullable();
            $table->string('product_type', 50)->nullable();
            $table->string('store', 100);
            $table->string('territory', 10)->nullable();
            $table->string('sale_type', 50)->nullable();
            $table->date('transaction_month');
            $table->date('accounted_date');
            // Money is exact: never summed or multiplied in SQL.
            $table->decimal('gross', 20, 10);
            $table->decimal('net', 20, 10);
            $table->decimal('fees', 20, 10)->nullable();
            $table->decimal('onerpm_share_pct', 20, 10)->nullable();
            $table->bigInteger('quantity')->default(0);
            $table->bigInteger('creations')->default(0);
            $table->bigInteger('views')->default(0);
            // isrc, upc_title, manual, ignored, or null while unmatched
            $table->string('match_method', 10)->nullable();
            $table->decimal('share_pct', 5, 2)->nullable();
            $table->decimal('artist_net', 20, 10)->nullable();
            $table->index(['import_id', 'match_method']);
            $table->index(['import_id', 'isrc']);
            $table->index(['owner_id', 'transaction_month']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalog_revenue_lines');
    }
};
