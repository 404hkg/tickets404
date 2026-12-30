<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('taxes_and_fees', static function (Blueprint $table) {
            $table->string('payment_method_scope')->default('ALL');
        });

        Schema::table('order_items', static function (Blueprint $table) {
            $table->jsonb('fee_pricing_snapshot')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('order_items', static function (Blueprint $table) {
            $table->dropColumn('fee_pricing_snapshot');
        });

        Schema::table('taxes_and_fees', static function (Blueprint $table) {
            $table->dropColumn('payment_method_scope');
        });
    }
};
