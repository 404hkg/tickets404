<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->text('refund_policy')->nullable();
            $table->boolean('require_refund_policy_acknowledgement')->default(false);
        });
        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('refund_policy_acknowledged_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('refund_policy_acknowledged_at');
        });
        Schema::table('events', function (Blueprint $table) {
            $table->dropColumn(['refund_policy', 'require_refund_policy_acknowledgement']);
        });
    }
};
