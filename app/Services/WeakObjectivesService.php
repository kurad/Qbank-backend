<?php

namespace App\Services;

use App\Models\Group;
use App\Models\LearningObjective;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Which learning objectives a subject teacher's classes are weakest on, so
 * the teacher can decide what to re-teach and who needs small-group help.
 *
 * Evidence, per objective and class:
 *   - marked assessment answers (a multi-part question counts per part, using
 *     each part's own objective; omitted work and excluded questions are ignored)
 *   - Tutor goals: students who keep failing the checks, and students who
 *     rated the goal "hard"
 *
 * An objective is weak when its marked-answer average is below the pass mark
 * (3+ students), or at least 40% of the students with Tutor evidence are
 * struggling on it (3+ students). Read-only.
 */
class WeakObjectivesService
{
    private const SCORED = ['completed', 'graded'];
    private const MIN_STUDENTS = 3;

    public function forTeacher(User $teacher, array $filters = []): array
    {
        $days = max(14, min((int) ($filters['days'] ?? 90), 365));
        $passMark = max(1, min((int) ($filters['pass_mark'] ?? 50), 100));
        $since = now()->subDays($days);

        $groups = Group::query()
            ->with(['gradeSubject:id,subject_id,grade_level_id', 'gradeSubject.subject:id,name', 'gradeSubject.gradeLevel:id,grade_name'])
            ->whereNotNull('grade_subject_id')
            ->when(
                $teacher->role === 'admin',
                fn ($q) => $q->whereHas('creator', fn ($c) => $c->where('school_id', $teacher->school_id)),
                fn ($q) => $q->where('created_by', $teacher->id)
            )
            ->when(!empty($filters['grade_subject_id']), fn ($q) => $q->where('grade_subject_id', (int) $filters['grade_subject_id']))
            ->get()
            ->keyBy('id');

        $classes = $groups->map(fn (Group $g) => [
            'group_id' => $g->id,
            'name' => $g->group_name,
            'grade_subject_id' => $g->grade_subject_id,
            'subject' => trim(implode(' - ', array_filter([$g->gradeSubject?->subject?->name, $g->gradeSubject?->gradeLevel?->grade_name]))),
        ])->values();

        $selected = !empty($filters['group_id'])
            ? $groups->only([(int) $filters['group_id']])
            : $groups;

        $groupIds = $selected->keys()->all();
        $members = $groupIds
            ? DB::table('group_students')->whereIn('group_id', $groupIds)->get(['group_id', 'student_id'])
            : collect();

        $names = User::whereIn('id', $members->pluck('student_id')->unique())
            ->where('role', 'student')->where('status', 'active')->pluck('name', 'id');

        $membersByGroup = [];
        foreach ($members as $m) {
            if ($names->has($m->student_id)) {
                $membersByGroup[(int) $m->group_id][] = (int) $m->student_id;
            }
        }

        // ---- marked answers per objective -------------------------------------
        $links = $groupIds
            ? DB::table('assessment_groups')->whereIn('group_id', $groupIds)->whereNull('grading_omitted_at')->get(['assessment_id', 'group_id'])
            : collect();
        $groupsByAssessment = [];
        foreach ($links as $l) {
            $groupsByAssessment[(int) $l->assessment_id][] = (int) $l->group_id;
        }

        $excluded = $groupsByAssessment
            ? DB::table('assessment_question_exclusions')
                ->whereIn('assessment_id', array_keys($groupsByAssessment))
                ->where('is_excluded', true)
                ->get(['assessment_id', 'question_id'])
                ->mapWithKeys(fn ($r) => [$r->assessment_id . ':' . $r->question_id => true])
                ->all()
            : [];

        $ev = []; // [objective][group][student] => [earned, possible]
        if ($groupsByAssessment) {
            $rows = DB::table('student_answers as sa')
                ->join('student_assessments as st', 'st.id', '=', 'sa.student_assessment_id')
                ->join('questions as q', 'q.id', '=', 'sa.question_id')
                ->whereIn('st.assessment_id', array_keys($groupsByAssessment))
                ->whereIn('st.student_id', $names->keys()->all())
                ->whereIn('st.status', self::SCORED)
                ->where('st.completed_at', '>=', $since)
                ->whereNotNull('q.learning_objective_id')
                ->get(['st.assessment_id', 'st.student_id', 'sa.question_id', 'sa.points_earned',
                    'sa.is_correct', 'q.marks', 'q.learning_objective_id', 'q.parent_question_id']);

            foreach ($rows as $r) {
                if (isset($excluded[$r->assessment_id . ':' . $r->question_id])) {
                    continue;
                }
                $possible = max(0.0, (float) $r->marks);
                if ($possible <= 0) {
                    continue; // a parent holding a shared passage carries no marks
                }
                $earned = $r->points_earned !== null ? min($possible, (float) $r->points_earned) : ($r->is_correct ? $possible : 0.0);

                foreach ($groupsByAssessment[(int) $r->assessment_id] as $gid) {
                    if (!in_array((int) $r->student_id, $membersByGroup[$gid] ?? [], true)) {
                        continue;
                    }
                    $cell = &$ev[(int) $r->learning_objective_id][$gid][(int) $r->student_id];
                    $cell ??= [0.0, 0.0];
                    $cell[0] += $earned;
                    $cell[1] += $possible;
                    unset($cell);
                }
            }
        }

        // ---- Tutor evidence per objective --------------------------------------
        $subjectByGroup = $selected->pluck('grade_subject_id', 'id')->all();
        $tutor = []; // [objective][group][student] => ['struggling'=>bool,'hard'=>bool]
        if ($names->isNotEmpty() && $subjectByGroup) {
            $rows = DB::table('tutor_session_objectives as o')
                ->join('tutor_sessions as s', 's.id', '=', 'o.tutor_session_id')
                ->whereIn('s.student_id', $names->keys()->all())
                ->whereIn('s.grade_subject_id', array_unique(array_values($subjectByGroup)))
                ->where(function ($q) use ($since) {
                    $q->where('s.last_activity_at', '>=', $since)->orWhere('s.started_at', '>=', $since);
                })
                ->get(['s.student_id', 's.grade_subject_id', 'o.learning_objective_id', 'o.attempts',
                    'o.correct_attempts', 'o.revision_attempts', 'o.revision_correct', 'o.felt', 'o.status']);

            foreach ($rows as $r) {
                $attempts = (int) $r->attempts;
                $revision = (int) $r->revision_attempts;
                $struggling = ($attempts >= 3 && (int) $r->correct_attempts * 2 < $attempts && strtolower((string) $r->status) !== 'completed')
                    || ($revision >= 2 && (int) $r->revision_correct * 2 < $revision);

                foreach ($subjectByGroup as $gid => $subjectId) {
                    if ((int) $subjectId !== (int) $r->grade_subject_id
                        || !in_array((int) $r->student_id, $membersByGroup[$gid] ?? [], true)) {
                        continue;
                    }
                    $cell = &$tutor[(int) $r->learning_objective_id][$gid][(int) $r->student_id];
                    $cell ??= ['struggling' => false, 'hard' => false];
                    $cell['struggling'] = $cell['struggling'] || $struggling;
                    $cell['hard'] = $cell['hard'] || $r->felt === 'hard';
                    unset($cell);
                }
            }
        }

        // ---- combine ---------------------------------------------------------------
        $objectiveIds = array_values(array_unique(array_merge(array_keys($ev), array_keys($tutor))));
        $objectives = LearningObjective::query()
            ->whereIn('id', $objectiveIds)
            ->with(['topic:id,topic_name,unit_id', 'topic.unit:id,name'])
            ->get()->keyBy('id');

        $out = [];
        foreach ($objectiveIds as $oid) {
            $objective = $objectives[$oid] ?? null;
            if (!$objective) {
                continue;
            }

            $perClass = [];
            $allStudents = []; // student => weak?
            $earnedAll = 0.0;
            $possibleAll = 0.0;
            $assessedStudents = [];
            $tutorStudents = [];
            $tutorStruggling = [];
            $hard = [];

            foreach ($groupIds as $gid) {
                $cells = $ev[$oid][$gid] ?? [];
                $tcells = $tutor[$oid][$gid] ?? [];
                if (!$cells && !$tcells) {
                    continue;
                }

                $e = array_sum(array_column($cells, 0));
                $p = array_sum(array_column($cells, 1));
                $weakInClass = [];
                foreach ($cells as $sid => [$earned, $possible]) {
                    $earnedAll += $earned;
                    $possibleAll += $possible;
                    $assessedStudents[$sid] = true;
                    if ($possible > 0 && ($earned / $possible) * 100 < $passMark) {
                        $weakInClass[$sid] = true;
                    }
                }
                foreach ($tcells as $sid => $t) {
                    $tutorStudents[$sid] = true;
                    if ($t['struggling']) {
                        $tutorStruggling[$sid] = true;
                        $weakInClass[$sid] = true;
                    }
                    if ($t['hard']) {
                        $hard[$sid] = true;
                    }
                }

                foreach ($weakInClass as $sid => $_) {
                    $allStudents[$sid] = true;
                }

                $perClass[] = [
                    'group_id' => $gid,
                    'class' => $groups[$gid]->group_name,
                    'average' => $p > 0 ? round($e / $p * 100, 1) : null,
                    'students_assessed' => count($cells),
                    'students_weak' => count($weakInClass),
                ];
            }

            $average = $possibleAll > 0 ? round($earnedAll / $possibleAll * 100, 1) : null;
            $weakByMarks = $average !== null && count($assessedStudents) >= self::MIN_STUDENTS && $average < $passMark;
            $weakByTutor = count($tutorStudents) >= self::MIN_STUDENTS
                && count($tutorStruggling) / count($tutorStudents) >= 0.4;

            if (!$weakByMarks && !$weakByTutor) {
                continue;
            }

            $population = count($assessedStudents + $tutorStudents);
            $share = $population ? count($allStudents) / $population : 0;

            $reasons = [];
            if ($weakByMarks) {
                $reasons[] = "Class average {$average}% on " . count($assessedStudents) . ' students (pass mark ' . $passMark . '%)';
            }
            if ($weakByTutor) {
                $reasons[] = count($tutorStruggling) . ' of ' . count($tutorStudents) . ' students keep failing the Tutor checks';
            }
            if (count($hard) >= self::MIN_STUDENTS) {
                $reasons[] = count($hard) . ' students rated it hard';
            }

            $out[] = [
                'objective_id' => (int) $oid,
                'code' => $objective->code,
                'objective' => $objective->objective,
                'topic' => $objective->topic?->topic_name,
                'unit' => $objective->topic?->unit?->name,
                'average' => $average,
                'students_assessed' => count($assessedStudents),
                'students_weak' => count($allStudents),
                'share_weak' => round($share, 2),
                'felt_hard' => count($hard),
                'reasons' => $reasons,
                'action' => $share >= 0.4 ? 'reteach' : 'small_group',
                'students' => collect(array_keys($allStudents))
                    ->map(fn ($sid) => $names[$sid] ?? null)->filter()->sort()->values()->take(12)->all(),
                'classes' => $perClass,
                '_sort' => $share + ($average !== null ? (1 - $average / 100) : 0),
            ];
        }

        usort($out, fn ($a, $b) => $b['_sort'] <=> $a['_sort']);
        $out = array_map(function ($row) { unset($row['_sort']); return $row; }, $out);

        return [
            'generated_at' => now()->toIso8601String(),
            'rules' => [
                'pass_mark' => $passMark,
                'days' => $days,
                'text' => "An objective is listed when the class average is below {$passMark}% (3+ students), or 40% or more of students with Tutor evidence keep failing its checks. Based on the last {$days} days; omitted work and excluded questions are ignored.",
            ],
            'classes' => $classes->all(),
            'objectives' => $out,
        ];
    }
}
