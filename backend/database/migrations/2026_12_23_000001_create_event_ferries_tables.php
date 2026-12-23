<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('event_ferry_piers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('short_description')->nullable();
            $table->string('colour', 7);
            $table->string('symbol', 20);
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_tbc')->default(false);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('event_ferry_sailings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->constrained()->cascadeOnDelete();
            $table->string('direction', 10);
            $table->dateTime('departs_at');
            $table->dateTime('arrives_at')->nullable();
            $table->foreignId('departure_pier_id')->constrained('event_ferry_piers');
            $table->text('arrival_label');
            $table->string('boat_name')->nullable();
            $table->unsignedSmallInteger('capacity');
            $table->unsignedSmallInteger('staff_hold')->default(0);
            $table->text('description')->nullable();
            $table->decimal('price', 12, 2)->default(0);
            $table->boolean('is_hidden')->default(false);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
            $table->softDeletes();
            $table->index(['event_id', 'direction', 'departs_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('event_ferry_sailings');
        Schema::dropIfExists('event_ferry_piers');
    }
};
