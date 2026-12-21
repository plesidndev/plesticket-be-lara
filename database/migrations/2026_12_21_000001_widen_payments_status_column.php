<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `awaiting_verification` is 21 characters and did not fit the original 20, so every
 * transfer proof upload failed on MySQL. SQLite ignores the length, which hid it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->string('status', 40)->default('pending')->change();
        });
    }

    public function down(): void
    {
        // Narrowing again would break the rows that need the room.
    }
};
