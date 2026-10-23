<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bri_payment_references', function (Blueprint $table) {
            // Persistent sequence; never recycle customer/partner references.
            $table->id();
            $table->foreignUuid('payment_id')->unique()->constrained('payments')->cascadeOnDelete();
            $table->string('bank_transaction_id', 100)->nullable()->unique();
            $table->timestamp('created_at');
        });
        Schema::create('bri_api_requests', function (Blueprint $table) {
            $table->id();
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bri_api_requests');
        Schema::dropIfExists('bri_payment_references');
    }
};
