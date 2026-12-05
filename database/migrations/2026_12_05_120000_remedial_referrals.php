<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('remedial_referrals')) {
            return;
        }

        Schema::create('remedial_referrals', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('school_id');
            $table->unsignedBigInteger('student_id');
            // The class (and so subject) the support is for.
            $table->unsignedBigInteger('group_id');
            // approved | dismissed | completed
            $table->string('status', 12);
            $table->text('note')->nullable();
            // The student's average in that class when the admin decided,
            // so later reports can show whether it helped.
            $table->decimal('baseline_average', 5, 1)->nullable();
            $table->unsignedBigInteger('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->unique(['student_id', 'group_id'], 'remedial_student_group_unique');
            $table->index(['school_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('remedial_referrals');
    }
};
