<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('event_community_rule_settings', function (Blueprint $table) {
            $table->string('phrase_mode')->default('SINGLE');
        });
        Schema::table('event_community_rules', function (Blueprint $table) {
            $table->string('confirmation_phrase', 120)->nullable();
        });
        Schema::table('order_community_rule_agreements', function (Blueprint $table) {
            $table->json('rule_confirmation_phrases')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('event_community_rule_settings', function (Blueprint $table) {
            $table->dropColumn('phrase_mode');
        });
        Schema::table('event_community_rules', function (Blueprint $table) {
            $table->dropColumn('confirmation_phrase');
        });
        Schema::table('order_community_rule_agreements', function (Blueprint $table) {
            $table->dropColumn('rule_confirmation_phrases');
        });
    }
};
