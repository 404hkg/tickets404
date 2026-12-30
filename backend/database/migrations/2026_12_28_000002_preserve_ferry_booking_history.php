<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendee_ferry_bookings', function (Blueprint $table) {
            $table->dropUnique(['attendee_id', 'direction']);
        });
        DB::statement("CREATE UNIQUE INDEX attendee_ferry_bookings_active_attendee_direction_unique ON attendee_ferry_bookings (attendee_id, direction) WHERE status IN ('RESERVED', 'CONFIRMED')");
    }

    public function down(): void
    {
        Schema::table('attendee_ferry_bookings', function (Blueprint $table) {
            $table->unique(['attendee_id', 'direction']);
        });
        DB::statement('DROP INDEX attendee_ferry_bookings_active_attendee_direction_unique');
    }
};
