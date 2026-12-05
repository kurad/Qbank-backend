<?php

namespace App\Services;

use App\Models\Group;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Students who may need remedial support, per class (and so per subject),
 * for the school administrator to decide on.
 *
 * Every flag shows the evidence behind it. Nothing is a hidden score:
 *
 *   Warning signs (each counts once per class):
 *     - below the pass mark (needs at least 2 marked results)
 *     - marks falling (4+ results, later half 10+ points below the earlier half)
 *     - overdue work not handed in (1 or more)
 *     - Tutor goals the student keeps failing (attempts without success)
 *     - no activity for 14 days
 *
 *   Remedial recommended: below the pass mark AND at least one other warning,
 *   or three or more warnings. Monitor: any other warning.
 *
 * Work the teacher omitted from grading never counts. Read-only.
 */
class RemedialSupportService
{
    private const SUBMITTED = ['completed', 'graded', 'under_review'];
    private const SCORED = ['completed', 'graded'];
    private const INACTIVE_DAYS = 14;

    public function __construct(protected SchoolInsightsService $insights)
    {
    }

    public function forSchool(int $schoolId, int $days = 90, int $passMark = 50): array
    {
        $days = max(14, min($days, 365));
        $passMark = max(1, min($passMark, 100));
        $now = now();
        $since = $now->copy()->subDays($days);

        $groups = Group::query()
            ->with([
                'creator:id,name',
                'gradeSubject:id,subject_id,grade_level_id',
                'gradeSubject.subject:id,name',
                'gradeSubject.gradeLevel:id,grade_name',
            ])
            ->where(function ($q) use ($schoolId) {
                $q->whereHas('creator', fn ($c) => $c->where('school_id', $schoolId))
                    ->orWhereHas('gradeSubject', fn ($g) => $g->where('school_id', $schoolId));
            })
            ->get()
            ->keyBy('id');

        $groupIds = $groups->keys()->all();
        $memberships = $groupIds
            ? DB::table('group_students')->whereIn('group_id', $groupIds)->get(['group_id', 'student_id'])
            : collect();

        $students = $this->insights->activeStudents($memberships->pluck('student_id')->unique()->values()->all());
        $studentIds = $students->keys()->all();

        $membersByGroup = [];
        foreach ($memberships as $m) {
            if ($students->has($m->student_id)) {
                $membersByGroup[(int) $m->group_id][] = (int) $m->student_id;
            }
        }

        $activity = $this->insights->activityByStudent($studentIds, $now->copy()->subDays(7), $now->copy()->subDays(14));

        // ---- marked results per student per class (omitted work excluded) -----
        $links = $groupIds
            ? DB::table('assessment_groups')
                ->whereIn('group_id', $groupIds)
                ->whereNull('grading_omitted_at')
                ->get(['assessment_id', 'group_id'])
            : collect();
        $groupsByAssessment = [];
        foreach ($links as $l) {
            $groupsByAssessment[(int) $l->assessment_id][] = (int) $l->group_id;
        }

        $resultsBy = []; // [group][student] => [[at, pct], ...]
        if ($groupsByAssessment && $studentIds) {
            foreach (array_chunk($studentIds, 1000) as $chunk) {
                $rows = DB::table('student_assessments')
                    ->whereIn('student_id', $chunk)
                    ->whereIn('assessment_id', array_keys($groupsByAssessment))
                    ->whereIn('status', self::SCORED)
                    ->whereNotNull('score')
                    ->where('max_score', '>', 0)
                    ->where('completed_at', '>=', $since)
                    ->get(['student_id', 'assessment_id', 'score', 'max_score', 'completed_at']);
                foreach ($rows as $r) {
                    foreach ($groupsByAssessment[(int) $r->assessment_id] as $gid) {
                        if (in_array((int) $r->student_id, $membersByGroup[$gid] ?? [], true)) {
                            $resultsBy[$gid][(int) $r->student_id][] = [
                                'at' => Carbon::parse($r->completed_at),
                                'pct' => ((float) $r->score / (float) $r->max_score) * 100,
                            ];
                        }
                    }
                }
            }
        }

        $missingBy = $this->overdueByClass($groupIds, $membersByGroup, $now, $since);
        $tutorBy = $this->tutorEvidence($studentIds, $since);
        $writingBy = $this->writingEvidence($groupIds, $membersByGroup, $now, $since, $passMark);

        // ---- decisions already taken ---------------------------------------------
        $referrals = DB::table('remedial_referrals')->where('school_id', $schoolId)->get()
            ->keyBy(fn ($r) => $r->student_id . ':' . $r->group_id);

        $rows = collect();

        foreach ($membersByGroup as $gid => $members) {
            $group = $groups[$gid] ?? null;
            if (!$group || !$group->grade_subject_id) {
                continue; // a class with no subject has nothing to be remedial in
            }
            $subjectLabel = trim(implode(' - ', array_filter([
                $group->gradeSubject?->subject?->name,
                $group->gradeSubject?->gradeLevel?->grade_name,
            ])));

            foreach ($members as $sid) {
                $signals = [];
                $below = false;

                $results = collect($resultsBy[$gid][$sid] ?? [])->sortBy(fn ($r) => $r['at']->timestamp)->values();
                $average = $results->isNotEmpty() ? round($results->avg('pct'), 1) : null;

                if ($results->count() >= 2 && $average < $passMark) {
                    $below = true;
                    $signals[] = ['key' => 'below_pass', 'text' => "Averaging {$average}% (pass mark {$passMark}%) over {$results->count()} marked results"];
                }

                $trend = null;
                if ($results->count() >= 4) {
                    $half = intdiv($results->count(), 2);
                    $early = round($results->take($half)->avg('pct'), 1);
                    $late = round($results->skip($results->count() - $half)->avg('pct'), 1);
                    $trend = ['early' => $early, 'late' => $late];
                    if ($early - $late >= 10) {
                        $signals[] = ['key' => 'falling', 'text' => "Marks falling: {$early}% earlier, {$late}% recently"];
                    }
                }

                $missing = $missingBy[$gid][$sid] ?? [];
                if (count($missing)) {
                    $signals[] = ['key' => 'missing', 'text' => count($missing) . ' overdue assessment' . (count($missing) === 1 ? '' : 's') . ' not handed in'];
                }

                $tutor = $tutorBy[$sid][$group->grade_subject_id] ?? ['struggling' => 0, 'hard' => 0];
                if ($tutor['struggling'] > 0) {
                    $signals[] = ['key' => 'tutor', 'text' => $tutor['struggling'] . ' Tutor goal' . ($tutor['struggling'] === 1 ? '' : 's') . ' not secured after repeated tries'];
                }

                $writing = $writingBy[$gid][$sid] ?? null;
                if ($writing && $writing['late'] > 0) {
                    $signals[] = ['key' => 'writing_late', 'text' => $writing['late'] . ' writing task' . ($writing['late'] === 1 ? '' : 's') . ' past due and not handed in'];
                }

                $last = $activity[$sid]['last'] ?? null;
                $inactive = $last
                    ? $last->lt($now->copy()->subDays(self::INACTIVE_DAYS))
                    : (($students[$sid]->created_at ?? null) && Carbon::parse($students[$sid]->created_at)->lt($now->copy()->subDays(self::INACTIVE_DAYS)));
                if ($inactive) {
                    $signals[] = ['key' => 'inactive', 'text' => $last ? 'No activity for ' . (int) $last->diffInDays($now) . ' days' : 'No activity recorded'];
                }

                $referral = $referrals[$sid . ':' . $gid] ?? null;

                if (!$signals && !$referral) {
                    continue;
                }

                $count = count($signals);
                $level = ($below && $count >= 2) || $count >= 3 ? 'remedial' : ($count ? 'monitor' : 'none');

                $change = ($referral && $referral->baseline_average !== null && $average !== null)
                    ? round($average - (float) $referral->baseline_average, 1)
                    : null;

                $rows->push([
                    'student_id' => $sid,
                    'name' => $students[$sid]->name,
                    'group_id' => $gid,
                    'class' => $group->group_name,
                    'subject' => $subjectLabel,
                    'teacher' => $group->creator?->name,
                    'average' => $average,
                    'results' => $results->count(),
                    'trend' => $trend,
                    'overdue' => count($missing),
                    'struggling_goals' => $tutor['struggling'],
                    'felt_hard' => $tutor['hard'],
                    'last_active' => $last?->toDateString(),
                    'signals' => $signals,
                    'level' => $level,
                    'decision' => $referral ? [
                        'status' => $referral->status,
                        'note' => $referral->note,
                        'decided_at' => $referral->decided_at,
                        'baseline_average' => $referral->baseline_average !== null ? (float) $referral->baseline_average : null,
                        'change' => $change,
                    ] : null,
                    '_rank' => ($level === 'remedial' ? 100 : ($level === 'monitor' ? 50 : 0)) + $count * 5 + ($below ? 10 : 0),
                ]);
            }
        }

        $rows = $rows->sortBy([['_rank', 'desc'], ['average', 'asc']])
            ->map(function ($row) { unset($row['_rank']); return $row; })
            ->values();

        $open = $rows->filter(fn ($r) => !$r['decision'] || !in_array($r['decision']['status'], ['dismissed', 'completed'], true));

        return [
            'generated_at' => $now->toIso8601String(),
            'rules' => [
                'pass_mark' => $passMark,
                'days' => $days,
                'text' => "Remedial recommended: below the {$passMark}% pass mark plus at least one other warning sign, or three or more warning signs. Monitor: any other warning sign. Based on the last {$days} days; omitted work is ignored.",
            ],
            'summary' => [
                'remedial' => $open->where('level', 'remedial')->whereNull('decision')->count(),
                'monitor' => $open->where('level', 'monitor')->whereNull('decision')->count(),
                'approved' => $rows->filter(fn ($r) => ($r['decision']['status'] ?? null) === 'approved')->count(),
                'dismissed' => $rows->filter(fn ($r) => ($r['decision']['status'] ?? null) === 'dismissed')->count(),
                'completed' => $rows->filter(fn ($r) => ($r['decision']['status'] ?? null) === 'completed')->count(),
            ],
            'rows' => $rows->all(),
        ];
    }

    /** Overdue, published work a student has not handed in, per class. */
    private function overdueByClass(array $groupIds, array $membersByGroup, Carbon $now, Carbon $since): array
    {
        if (!$groupIds) {
            return [];
        }

        $links = DB::table('assessment_groups as ag')
            ->join('assessments as a', 'a.id', '=', 'ag.assessment_id')
            ->whereIn('ag.group_id', $groupIds)
            ->whereNull('ag.grading_omitted_at')
            ->where('a.status', 'published')
            ->whereNotNull('a.due_date')
            ->where('a.due_date', '<', $now)
            ->where('a.due_date', '>=', $since)
            ->where(function ($q) {
                $q->whereNull('a.is_system_generated')->orWhere('a.is_system_generated', false);
            })
            ->get(['ag.assessment_id', 'ag.group_id', 'ag.audience', 'a.title']);

        if ($links->isEmpty()) {
            return [];
        }

        $assigned = [];
        $submitted = [];
        foreach (DB::table('student_assessments')
            ->whereIn('assessment_id', $links->pluck('assessment_id')->unique()->all())
            ->get(['assessment_id', 'student_id', 'status']) as $row) {
            $assigned[$row->assessment_id][$row->student_id] = true;
            if (in_array($row->status, self::SUBMITTED, true)) {
                $submitted[$row->assessment_id][$row->student_id] = true;
            }
        }

        $out = [];
        foreach ($links as $link) {
            $members = $membersByGroup[$link->group_id] ?? [];
            $recipients = ($link->audience ?? 'all') === 'selected'
                ? array_filter($members, fn ($id) => isset($assigned[$link->assessment_id][$id]))
                : $members;
            foreach ($recipients as $sid) {
                if (!isset($submitted[$link->assessment_id][$sid])) {
                    $out[(int) $link->group_id][(int) $sid][] = $link->title;
                }
            }
        }

        return $out;
    }

    /**
     * Tutor goals a student keeps failing, and goals they rated hard, per
     * student and teaching area. A goal counts as struggling after three or
     * more tries with under half correct, or two or more revision tries with
     * under half right.
     */
    /** Writing Studio evidence per class and student: overdue tasks not handed in, marked writing average. */
    private function writingEvidence(array $groupIds, array $membersByGroup, Carbon $now, Carbon $since, int $passMark): array
    {
        if (!$groupIds || !\Illuminate\Support\Facades\Schema::hasTable('writing_tasks')) {
            return [];
        }

        $tasks = DB::table('writing_tasks')->whereIn('group_id', $groupIds)->where('created_at', '>=', $since)->get(['id', 'group_id', 'due_at', 'max_marks']);
        if ($tasks->isEmpty()) {
            return [];
        }
        $subs = DB::table('writing_submissions')->whereIn('writing_task_id', $tasks->pluck('id'))->get()->groupBy('writing_task_id');

        $out = [];
        foreach ($tasks as $task) {
            $bySubmission = collect($subs[$task->id] ?? [])->keyBy('student_id');
            foreach ($membersByGroup[$task->group_id] ?? [] as $sid) {
                $cell = &$out[$task->group_id][$sid];
                $cell ??= ['late' => 0, 'marked' => 0, 'sum' => 0.0, 'average' => null];
                $sub = $bySubmission->get($sid);
                $handedIn = $sub && in_array($sub->status, ['submitted', 'marked'], true);

                if (!$handedIn && $task->due_at && Carbon::parse($task->due_at)->lt($now)) {
                    $cell['late']++;
                }
                if ($sub && $sub->status === 'marked' && $sub->total_marks !== null && (float) $task->max_marks > 0) {
                    $cell['marked']++;
                    $cell['sum'] += (float) $sub->total_marks / (float) $task->max_marks * 100;
                }
                unset($cell);
            }
        }
        foreach ($out as $gid => $students) {
            foreach ($students as $sid => $cell) {
                $out[$gid][$sid]['average'] = $cell['marked'] ? round($cell['sum'] / $cell['marked'], 1) : null;
            }
        }
        return $out;
    }

    private function tutorEvidence(array $studentIds, Carbon $since): array
    {
        $out = [];
        foreach (array_chunk($studentIds, 1000) as $chunk) {
            $rows = DB::table('tutor_session_objectives as o')
                ->join('tutor_sessions as s', 's.id', '=', 'o.tutor_session_id')
                ->whereIn('s.student_id', $chunk)
                ->whereNotNull('s.grade_subject_id')
                ->where(function ($q) use ($since) {
                    $q->where('s.last_activity_at', '>=', $since)->orWhere('s.started_at', '>=', $since);
                })
                ->get(['s.student_id', 's.grade_subject_id', 'o.attempts', 'o.correct_attempts',
                    'o.revision_attempts', 'o.revision_correct', 'o.felt', 'o.status']);

            foreach ($rows as $r) {
                $entry = &$out[(int) $r->student_id][(int) $r->grade_subject_id];
                $entry ??= ['struggling' => 0, 'hard' => 0];

                $attempts = (int) $r->attempts;
                $revision = (int) $r->revision_attempts;
                if (($attempts >= 3 && (int) $r->correct_attempts * 2 < $attempts && strtolower((string) $r->status) !== 'completed')
                    || ($revision >= 2 && (int) $r->revision_correct * 2 < $revision)) {
                    $entry['struggling']++;
                }
                if ($r->felt === 'hard') {
                    $entry['hard']++;
                }
                unset($entry);
            }
        }

        return $out;
    }
}
