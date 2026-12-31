<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->unsignedSmallInteger('ferry_change_cutoff_hours')->default(2);
        });

        Schema::table('event_ferry_sailings', function (Blueprint $table) {
            $table->unsignedSmallInteger('change_cutoff_hours')->nullable();
            $table->boolean('manifest_locked')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('event_ferry_sailings', function (Blueprint $table) {
            $table->dropColumn(['change_cutoff_hours', 'manifest_locked']);
        });

        Schema::table('events', function (Blueprint $table) {
            $table->dropColumn('ferry_change_cutoff_hours');
        });
    }
};
