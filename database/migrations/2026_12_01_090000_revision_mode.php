<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('learning_periods', 'tutor_mode')) {
            Schema::table('learning_periods', function (Blueprint $table) {
                // learn = teaching with required checks; revise = revision with
                // optional practice and no gates.
                $table->string('tutor_mode', 10)->default('learn');
            });
        }

        if (!Schema::hasColumn('tutor_session_objectives', 'revision_state')) {
            Schema::table('tutor_session_objectives', function (Blueprint $table) {
                // covered | practised | secure (revision sessions only)
                $table->string('revision_state', 12)->nullable();
                $table->unsignedSmallInteger('revision_attempts')->default(0);
                $table->unsignedSmallInteger('revision_correct')->default(0);
                $table->json('revision_misconceptions')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('tutor_session_objectives', 'revision_state')) {
            Schema::table('tutor_session_objectives', function (Blueprint $table) {
                $table->dropColumn([
                    'revision_state',
                    'revision_attempts',
                    'revision_correct',
                    'revision_misconceptions',
                ]);
            });
        }

        if (Schema::hasColumn('learning_periods', 'tutor_mode')) {
            Schema::table('learning_periods', function (Blueprint $table) {
                $table->dropColumn('tutor_mode');
            });
        }
    }
};
