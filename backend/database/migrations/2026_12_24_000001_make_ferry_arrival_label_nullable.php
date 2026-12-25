<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('event_ferry_sailings', function (Blueprint $table) {
            $table->text('arrival_label')->nullable()->change();
        });
    }

    public function down(): void
    {
        DB::table('event_ferry_sailings')->whereNull('arrival_label')->update(['arrival_label' => '']);
        Schema::table('event_ferry_sailings', function (Blueprint $table) {
            $table->text('arrival_label')->nullable(false)->change();
        });
    }
};
