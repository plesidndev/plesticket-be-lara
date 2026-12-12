<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('catalog_dsps', function (Blueprint $table) {
            $table->string('group', 40)->nullable()->after('supported_types');
        });
    }

    public function down(): void
    {
        Schema::table('catalog_dsps', function (Blueprint $table) {
            $table->dropColumn('group');
        });
    }
};
