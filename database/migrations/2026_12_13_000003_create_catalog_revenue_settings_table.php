<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalog_revenue_settings', function (Blueprint $table) {
            $table->string('key', 50)->primary();
            $table->string('value', 100);
            $table->foreignId('updated_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });
        // One row per thing that must be changed one at a time, such as a month being posted.
        Schema::create('catalog_revenue_locks', function (Blueprint $table) {
            $table->string('key', 50)->primary();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalog_revenue_locks');
        Schema::dropIfExists('catalog_revenue_settings');
    }
};
