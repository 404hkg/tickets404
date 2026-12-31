<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_prices', static function (Blueprint $table) {
            $table->boolean('is_bundle')->default(false);
        });

        Schema::table('order_items', static function (Blueprint $table) {
            $table->boolean('is_bundle')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('order_items', static function (Blueprint $table) {
            $table->dropColumn('is_bundle');
        });

        Schema::table('product_prices', static function (Blueprint $table) {
            $table->dropColumn('is_bundle');
        });
    }
};
