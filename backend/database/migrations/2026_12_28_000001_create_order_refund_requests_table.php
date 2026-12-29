<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_refund_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained();
            $table->uuid('request_id');
            $table->json('payload');
            $table->bigInteger('amount_minor');
            $table->string('status');
            $table->boolean('keeps_ferry_bookings')->default(false);
            $table->timestamps();
            $table->unique(['order_id', 'request_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_refund_requests');
    }
};
