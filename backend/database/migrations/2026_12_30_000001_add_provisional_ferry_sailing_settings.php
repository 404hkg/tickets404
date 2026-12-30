<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('event_ferry_sailings', function (Blueprint $table) {
            $table->unsignedSmallInteger('min_passengers')->nullable();
            $table->dateTime('confirmation_deadline_at')->nullable();
            $table->string('confirmation_status', 24)->default('CONFIRMED');
            $table->boolean('include_processing_fee_on_refund')->default(true);
            $table->unsignedSmallInteger('refund_window_hours')->nullable();
        });

        Schema::table('attendee_ferry_bookings', function (Blueprint $table) {
            $table->foreignId('provisional_sailing_id')->nullable()->after('ferry_sailing_id')
                ->constrained('event_ferry_sailings')->nullOnDelete();
            $table->foreignId('backup_sailing_id')->nullable()->after('provisional_sailing_id')
                ->constrained('event_ferry_sailings')->nullOnDelete();
            $table->dateTime('provisional_paid_at')->nullable()->after('backup_sailing_id');
            $table->index(
                ['provisional_sailing_id', 'status', 'provisional_paid_at'],
                'ferry_bookings_provisional_progress',
            );
        });

        Schema::table('events', function (Blueprint $table) {
            $table->unsignedSmallInteger('ferry_refund_window_hours')->default(72);
        });

        Schema::create('ferry_provisional_action_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->constrained()->cascadeOnDelete();
            $table->foreignId('booking_id')->constrained('attendee_ferry_bookings')->cascadeOnDelete();
            $table->foreignId('provisional_sailing_id')->constrained('event_ferry_sailings')->cascadeOnDelete();
            $table->string('action', 24);
            $table->char('token_hash', 64)->unique();
            $table->uuid('request_id')->unique();
            $table->boolean('include_processing_fee')->default(true);
            $table->timestamp('expires_at');
            $table->timestamp('refund_deadline_at')->nullable();
            $table->timestamp('used_at')->nullable();
            $table->timestamps();
            $table->index(['booking_id', 'action', 'used_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ferry_provisional_action_tokens');
        Schema::table('events', function (Blueprint $table) {
            $table->dropColumn('ferry_refund_window_hours');
        });
        Schema::table('attendee_ferry_bookings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('backup_sailing_id');
            $table->dropConstrainedForeignId('provisional_sailing_id');
            $table->dropColumn('provisional_paid_at');
        });
        Schema::table('event_ferry_sailings', function (Blueprint $table) {
            $table->dropColumn([
                'min_passengers',
                'confirmation_deadline_at',
                'confirmation_status',
                'include_processing_fee_on_refund',
                'refund_window_hours',
            ]);
        });
    }
};
