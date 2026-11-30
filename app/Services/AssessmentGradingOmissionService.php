<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * An assessment can be omitted from grading for one class. Omitted work is
 * never counted in averages, for the teacher or for the student.
 */
class AssessmentGradingOmissionService
{
    /** Assessment ids omitted for any of the given classes. */
    public function omittedAssessmentIdsForGroups(array $groupIds): array
    {
        if (empty($groupIds)) {
            return [];
        }

        return DB::table('assessment_groups')
            ->whereIn('group_id', $groupIds)
            ->whereNotNull('grading_omitted_at')
            ->pluck('assessment_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /** Assessment ids omitted in the classes this student belongs to. */
    public function omittedAssessmentIdsForStudent(int $studentId): array
    {
        return DB::table('assessment_groups')
            ->join('group_students', 'group_students.group_id', '=', 'assessment_groups.group_id')
            ->where('group_students.student_id', $studentId)
            ->whereNotNull('assessment_groups.grading_omitted_at')
            ->pluck('assessment_groups.assessment_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }
}
