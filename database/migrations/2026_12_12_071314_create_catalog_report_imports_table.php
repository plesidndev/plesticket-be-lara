<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalog_report_imports', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->date('accounted_month');
            $table->string('original_name');
            $table->string('path');
            $table->string('sha256', 64);
            // previewed -> posted -> superseded, or previewed -> discarded
            $table->string('status', 16)->default('previewed');
            $table->unsignedInteger('row_count')->default(0);
            $table->decimal('total_gross', 20, 10)->default(0);
            $table->decimal('total_net', 20, 10)->default(0);
            $table->decimal('summary_net', 20, 10)->nullable();
            $table->string('summary_net_source', 8)->nullable();
            $table->json('store_totals')->nullable();
            $table->unsignedInteger('matched_count')->default(0);
            $table->unsignedInteger('unmatched_count')->default(0);
            $table->unsignedInteger('ignored_count')->default(0);
            $table->foreignId('uploaded_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('posted_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('posted_at')->nullable();
            $table->timestamps();
            $table->index(['accounted_month', 'status']);
        });
        // At most one posted import per accounted month.
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            Schema::table('catalog_report_imports', function (Blueprint $table) {
                $table->date('posted_month')->nullable()->virtualAs("CASE WHEN status = 'posted' THEN accounted_month END")->unique('catalog_report_imports_one_posted_per_month');
            });

            return;
        }
        DB::statement("CREATE UNIQUE INDEX catalog_report_imports_one_posted_per_month ON catalog_report_imports (accounted_month) WHERE status = 'posted'");
    }

    public function down(): void
    {
        Schema::dropIfExists('catalog_report_imports');
    }
};
