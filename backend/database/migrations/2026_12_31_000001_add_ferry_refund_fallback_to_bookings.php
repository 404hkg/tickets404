<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendee_ferry_bookings', function (Blueprint $table) {
            $table->boolean('refund_if_not_running')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('attendee_ferry_bookings', function (Blueprint $table) {
            $table->dropColumn('refund_if_not_running');
        });
    }
};
