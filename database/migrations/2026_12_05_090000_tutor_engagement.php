<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('learning_periods', 'tutor_tone')) {
            Schema::table('learning_periods', function (Blueprint $table) {
                // playful | friendly | neutral: how lively the Tutor sounds.
                $table->string('tutor_tone', 10)->default('friendly');
                // off | occasional | on: icebreakers after objectives.
                $table->string('tutor_icebreakers', 12)->default('occasional');
            });
        }

        if (!Schema::hasColumn('tutor_session_objectives', 'felt')) {
            Schema::table('tutor_session_objectives', function (Blueprint $table) {
                // Student's one-tap rating of how the objective went:
                // easy | ok | hard. Used to adapt the Tutor and to show the
                // teacher a class-level picture. Not stored as an emotion label.
                $table->string('felt', 8)->nullable();
                // shown | tried | skipped
                $table->string('icebreaker_state', 8)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('tutor_session_objectives', 'felt')) {
            Schema::table('tutor_session_objectives', function (Blueprint $table) {
                $table->dropColumn(['felt', 'icebreaker_state']);
            });
        }

        if (Schema::hasColumn('learning_periods', 'tutor_tone')) {
            Schema::table('learning_periods', function (Blueprint $table) {
                $table->dropColumn(['tutor_tone', 'tutor_icebreakers']);
            });
        }
    }
};
