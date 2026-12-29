<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ferry_waitlist_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ferry_sailing_id')->constrained('event_ferry_sailings')->cascadeOnDelete();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->json('attendee_ids');
            $table->string('email');
            $table->string('token_hash', 64)->unique();
            $table->text('manage_token_encrypted');
            $table->string('preference', 20);
            $table->string('status', 30);
            $table->unsignedInteger('position');
            $table->unsignedTinyInteger('missed_offers_count')->default(0);
            $table->timestamps();
            $table->index(['ferry_sailing_id', 'status', 'position'], 'ferry_waitlist_queue_idx');
        });

        Schema::create('ferry_waitlist_offers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ferry_waitlist_entry_id')->constrained()->cascadeOnDelete();
            $table->string('token_hash', 64)->unique();
            $table->text('token_encrypted');
            $table->unsignedSmallInteger('held_seats');
            $table->json('attendee_ids');
            $table->string('status', 12);
            $table->timestamp('expires_at');
            $table->timestamp('reminder_sent_at')->nullable();
            $table->timestamps();
            $table->index(['ferry_waitlist_entry_id', 'status', 'expires_at'], 'ferry_waitlist_offer_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ferry_waitlist_offers');
        Schema::dropIfExists('ferry_waitlist_entries');
    }
};
