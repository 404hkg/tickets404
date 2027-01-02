<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('event_community_rules', function (Blueprint $table) {
            $table->string('quiz_question', 500)->nullable();
            $table->json('quiz_options')->nullable();
            $table->unsignedTinyInteger('quiz_correct_answer')->nullable();
        });

        Schema::table('order_community_rule_agreements', function (Blueprint $table) {
            $table->json('quiz_answers')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('order_community_rule_agreements', function (Blueprint $table) {
            $table->dropColumn('quiz_answers');
        });

        Schema::table('event_community_rules', function (Blueprint $table) {
            $table->dropColumn(['quiz_question', 'quiz_options', 'quiz_correct_answer']);
        });
    }
};
