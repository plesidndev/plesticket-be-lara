<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalog_support_tickets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('owner_id')->constrained('users')->cascadeOnDelete();
            $table->string('title', 150);
            $table->string('status', 10)->default('open');
            $table->timestamp('last_message_at');
            $table->timestamps();
            $table->index(['owner_id', 'last_message_at']);
            $table->index(['status', 'last_message_at']);
        });
        Schema::create('catalog_support_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ticket_id')->constrained('catalog_support_tickets')->cascadeOnDelete();
            // A deleted staff account leaves its replies behind.
            $table->foreignId('sender_id')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('from_staff');
            $table->text('body');
            $table->timestamp('created_at');
            $table->index(['ticket_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalog_support_messages');
        Schema::dropIfExists('catalog_support_tickets');
    }
};
