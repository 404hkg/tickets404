<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('event_settings', function (Blueprint $table) {
            $table->string('fps_proxy_type', 16)->nullable();
            $table->string('fps_proxy_value', 255)->nullable();
            $table->string('fps_payee_name', 255)->nullable();
            $table->boolean('fps_qr_enabled')->default(false);
            $table->string('payme_qr_image_url', 2048)->nullable();
            $table->string('payme_paylink_url', 2048)->nullable();
            $table->string('payme_display_name', 255)->nullable();
            $table->text('payme_instructions')->nullable();
            $table->unsignedSmallInteger('offline_payment_hold_hours')->default(24);
            $table->unsignedSmallInteger('offline_payment_reupload_hours')->default(12);
            $table->string('offline_payment_help_note', 500)->nullable();
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('payment_due_at')->nullable();
            $table->string('payment_proof_path')->nullable();
            $table->string('payment_proof_method', 16)->nullable();
            $table->string('payment_proof_reference', 255)->nullable();
            $table->text('payment_proof_note')->nullable();
            $table->timestamp('payment_proof_submitted_at')->nullable();
            $table->timestamp('payment_proof_reminder_sent_at')->nullable();
            $table->string('payment_proof_rejected_reason', 500)->nullable();
            $table->timestamp('payment_proof_token_created_at')->nullable();
            $table->index(['status', 'payment_due_at']);
        });

        DB::table('orders')
            ->where('status', 'AWAITING_OFFLINE_PAYMENT')
            ->whereNull('payment_proof_token_created_at')
            ->update(['payment_proof_token_created_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['status', 'payment_due_at']);
            $table->dropColumn([
                'payment_due_at',
                'payment_proof_path',
                'payment_proof_method',
                'payment_proof_reference',
                'payment_proof_note',
                'payment_proof_submitted_at',
                'payment_proof_reminder_sent_at',
                'payment_proof_rejected_reason',
                'payment_proof_token_created_at',
            ]);
        });

        Schema::table('event_settings', function (Blueprint $table) {
            $table->dropColumn([
                'fps_proxy_type',
                'fps_proxy_value',
                'fps_payee_name',
                'fps_qr_enabled',
                'payme_qr_image_url',
                'payme_paylink_url',
                'payme_display_name',
                'payme_instructions',
                'offline_payment_hold_hours',
                'offline_payment_reupload_hours',
                'offline_payment_help_note',
            ]);
        });
    }
};
