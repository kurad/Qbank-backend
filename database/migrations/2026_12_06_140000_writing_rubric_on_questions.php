<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('questions', function (Blueprint $table) {
            $table->json('writing_rubric')->nullable(); // {criteria:[{key,label,max}], min_words, max_words}
        });
        Schema::table('student_answers', function (Blueprint $table) {
            $table->json('rubric_scores')->nullable(); // {criterion key: score}
        });
    }

    public function down(): void
    {
        Schema::table('student_answers', fn (Blueprint $t) => $t->dropColumn('rubric_scores'));
        Schema::table('questions', fn (Blueprint $t) => $t->dropColumn('writing_rubric'));
    }
};
