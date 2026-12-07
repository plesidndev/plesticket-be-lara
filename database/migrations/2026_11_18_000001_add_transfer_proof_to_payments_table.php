<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Manual bank transfer: the buyer uploads a proof of transfer and a staff
 * member confirms it against the bank statement before tickets are issued.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            // Kept on a private disk and only ever served through the console.
            $table->string('proof_disk', 30)->nullable()->after('checkout_url');
            $table->string('proof_path')->nullable()->after('proof_disk');
            $table->timestamp('proof_uploaded_at')->nullable()->after('proof_path');

            // What the buyer says they sent from, so staff can match the mutation.
            $table->string('sender_name', 100)->nullable()->after('proof_uploaded_at');
            $table->string('sender_bank', 100)->nullable()->after('sender_name');

            $table->foreignId('verified_by')->nullable()->after('paid_at')
                ->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable()->after('verified_by');
            $table->string('rejection_reason', 500)->nullable()->after('verified_at');

            $table->index(['provider', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropIndex(['provider', 'status']);
            $table->dropConstrainedForeignId('verified_by');
            $table->dropColumn([
                'proof_disk', 'proof_path', 'proof_uploaded_at',
                'sender_name', 'sender_bank', 'verified_at', 'rejection_reason',
            ]);
        });
    }
};
