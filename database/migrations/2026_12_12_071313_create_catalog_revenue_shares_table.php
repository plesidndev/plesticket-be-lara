<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalog_revenue_shares', function (Blueprint $table) {
            $table->id();
            // `default`, `account` (release owner id) or `release` (release uuid). The default row uses the sentinel '*'.
            $table->string('scope', 16);
            $table->string('scope_id', 64);
            $table->decimal('share_pct', 5, 2);
            $table->foreignId('updated_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['scope', 'scope_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalog_revenue_shares');
    }
};
