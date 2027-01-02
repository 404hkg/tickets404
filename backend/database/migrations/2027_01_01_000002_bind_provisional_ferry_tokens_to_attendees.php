<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ferry_provisional_action_tokens', function (Blueprint $table) {
            $table->foreignId('attendee_id')->nullable()->after('booking_id')->constrained()->nullOnDelete();
        });

        DB::table('ferry_provisional_action_tokens')->orderBy('id')->chunkById(500, function ($tokens): void {
            foreach ($tokens as $token) {
                $attendeeId = DB::table('attendee_ferry_bookings')
                    ->where('id', $token->booking_id)
                    ->value('attendee_id');
                DB::table('ferry_provisional_action_tokens')->where('id', $token->id)->update([
                    'attendee_id' => $attendeeId,
                    'used_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('ferry_provisional_action_tokens', function (Blueprint $table) {
            $table->dropConstrainedForeignId('attendee_id');
        });
    }
};
