<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('assessment_groups', 'grading_omitted_at')) {
            Schema::table('assessment_groups', function (Blueprint $table) {
                // The teacher chose not to review or mark this assessment for
                // this class. It is then left out of grade averages.
                $table->timestamp('grading_omitted_at')->nullable();
                $table->unsignedBigInteger('grading_omitted_by')->nullable();
                $table->string('grading_omitted_reason', 255)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('assessment_groups', 'grading_omitted_at')) {
            Schema::table('assessment_groups', function (Blueprint $table) {
                $table->dropColumn([
                    'grading_omitted_at',
                    'grading_omitted_by',
                    'grading_omitted_reason',
                ]);
            });
        }
    }
};
