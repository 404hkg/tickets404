<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendee_ferry_bookings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->constrained()->cascadeOnDelete();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('attendee_id')->constrained()->cascadeOnDelete();
            $table->string('direction', 10);
            $table->foreignId('ferry_sailing_id')->constrained('event_ferry_sailings')->cascadeOnDelete();
            $table->decimal('price', 12, 2);
            $table->string('status', 10)->default('RESERVED');
            $table->timestamps();
            $table->unique(['attendee_id', 'direction']);
            $table->index(['ferry_sailing_id', 'status']);
            $table->index('order_id');
        });

        Schema::create('order_community_rule_agreements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->constrained()->cascadeOnDelete();
            $table->foreignId('order_id')->unique()->constrained()->cascadeOnDelete();
            $table->unsignedInteger('rules_version');
            $table->string('confirmation_phrase', 120);
            $table->boolean('is_group_order')->default(false);
            $table->json('agreed_rule_ids');
            $table->timestamp('accepted_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_community_rule_agreements');
        Schema::dropIfExists('attendee_ferry_bookings');
    }
};
