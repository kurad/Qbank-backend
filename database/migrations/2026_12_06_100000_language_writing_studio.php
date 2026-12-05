<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('grade_subjects', 'language_profile')) {
            Schema::table('grade_subjects', function (Blueprint $table) {
                $table->string('language_profile', 20)->nullable();
            });
        }

        Schema::create('writing_tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('grade_subject_id')->constrained('grade_subjects')->cascadeOnDelete();
            $table->foreignId('group_id')->constrained('groups')->cascadeOnDelete();
            $table->foreignId('created_by')->constrained('users')->cascadeOnDelete();
            $table->string('title', 160);
            $table->text('instructions');
            $table->string('language_profile', 20);
            $table->unsignedSmallInteger('min_words')->default(0);
            $table->unsignedSmallInteger('max_words')->nullable();
            $table->timestamp('due_at')->nullable();
            $table->json('rubric');
            $table->decimal('max_marks', 6, 2)->default(0);
            $table->unsignedTinyInteger('feedback_limit')->default(5);
            $table->string('status', 10)->default('open');
            $table->timestamps();
            $table->index(['group_id', 'status']);
        });

        Schema::create('writing_submissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('writing_task_id')->constrained('writing_tasks')->cascadeOnDelete();
            $table->foreignId('student_id')->constrained('users')->cascadeOnDelete();
            $table->string('status', 12)->default('draft'); // draft | submitted | marked
            $table->string('title', 160)->nullable();
            $table->longText('body')->nullable();
            $table->unsignedInteger('word_count')->default(0);
            $table->unsignedTinyInteger('feedback_used')->default(0);
            $table->timestamp('last_saved_at')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->json('marks')->nullable();
            $table->decimal('total_marks', 6, 2)->nullable();
            $table->json('ai_suggestion')->nullable();
            $table->text('teacher_comment')->nullable();
            $table->foreignId('marked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('marked_at')->nullable();
            $table->timestamp('released_at')->nullable();
            $table->text('return_note')->nullable();
            $table->timestamps();
            $table->unique(['writing_task_id', 'student_id']);
            $table->index(['student_id', 'status']);
        });

        Schema::create('writing_revisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('writing_submission_id')->constrained('writing_submissions')->cascadeOnDelete();
            $table->unsignedInteger('revision_number');
            $table->string('kind', 12); // feedback | submitted
            $table->longText('body');
            $table->unsignedInteger('word_count')->default(0);
            $table->json('feedback')->nullable();
            $table->timestamps();
            $table->unique(['writing_submission_id', 'revision_number'], 'writing_revision_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('writing_revisions');
        Schema::dropIfExists('writing_submissions');
        Schema::dropIfExists('writing_tasks');
        if (Schema::hasColumn('grade_subjects', 'language_profile')) {
            Schema::table('grade_subjects', function (Blueprint $table) {
                $table->dropColumn('language_profile');
            });
        }
    }
};
