<?php

namespace App\Http\Controllers;

use App\Models\GradeSubject;
use App\Models\Group;
use App\Models\User;
use App\Models\WritingSubmission;
use App\Models\WritingTask;
use App\Support\LanguageProfiles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/** Teacher side of the Writing Studio: language setting, tasks, marking, class patterns. */
class TeacherWritingController extends Controller
{
    // ---------------------------------------------------------- setup ----

    public function setup(Request $request): JsonResponse
    {
        $user = $this->teacher($request);

        $subjects = $this->subjectQuery($user)->with(['subject:id,name', 'gradeLevel:id,grade_name'])->get()
            ->map(fn ($g) => [
                'id' => $g->id,
                'name' => trim(($g->subject?->name ?? 'Subject') . ' - ' . ($g->gradeLevel?->grade_name ?? '')),
                'language_profile' => $g->language_profile,
                'detected' => $g->language_profile ? null : (LanguageProfiles::forGradeSubject($g)['key'] ?? null),
            ])->values();

        $groups = $this->groupQuery($user)->get(['id', 'group_name', 'grade_subject_id'])
            ->map(fn ($g) => ['id' => $g->id, 'name' => $g->group_name, 'grade_subject_id' => $g->grade_subject_id])->values();

        return response()->json([
            'languages' => LanguageProfiles::options(),
            'subjects' => $subjects,
            'groups' => $groups,
        ]);
    }

    public function setLanguage(Request $request, int $gradeSubject): JsonResponse
    {
        $user = $this->teacher($request);
        $subject = $this->subjectQuery($user)->whereKey($gradeSubject)->firstOrFail();
        $data = $request->validate(['language_profile' => ['nullable', 'in:' . implode(',', LanguageProfiles::keys())]]);
        $subject->update(['language_profile' => $data['language_profile'] ?? null]);

        return response()->json(['data' => ['id' => $subject->id, 'language_profile' => $subject->language_profile]]);
    }

    // ---------------------------------------------------------- tasks ----

    public function tasks(Request $request): JsonResponse
    {
        $user = $this->teacher($request);
        $tasks = $this->taskQuery($user)->with(['group:id,group_name', 'gradeSubject.subject:id,name'])->orderByDesc('id')->get();

        $counts = WritingSubmission::whereIn('writing_task_id', $tasks->pluck('id'))
            ->selectRaw("writing_task_id, count(*) as started, sum(status = 'submitted') as to_mark, sum(status = 'marked') as marked")
            ->groupBy('writing_task_id')->get()->keyBy('writing_task_id');
        $sizes = DB::table('group_students')->whereIn('group_id', $tasks->pluck('group_id')->unique())
            ->selectRaw('group_id, count(*) as n')->groupBy('group_id')->pluck('n', 'group_id');

        return response()->json(['data' => $tasks->map(fn ($t) => [
            'id' => $t->id, 'title' => $t->title, 'class' => $t->group?->group_name, 'grade_subject_id' => $t->grade_subject_id,
            'subject' => $t->gradeSubject?->subject?->name, 'language_key' => $t->language_profile,
            'language' => LanguageProfiles::get($t->language_profile)['label'] ?? $t->language_profile,
            'due_at' => $t->due_at?->toIso8601String(), 'status' => $t->status,
            'students' => (int) ($sizes[$t->group_id] ?? 0),
            'started' => (int) ($counts[$t->id]->started ?? 0),
            'to_mark' => (int) ($counts[$t->id]->to_mark ?? 0),
            'marked' => (int) ($counts[$t->id]->marked ?? 0),
        ])->values()]);
    }

    public function storeTask(Request $request): JsonResponse
    {
        $user = $this->teacher($request);
        $data = $this->validateTask($request);
        $group = $this->groupQuery($user)->whereKey($data['group_id'])->firstOrFail();
        $profile = LanguageProfiles::forGradeSubject($group->gradeSubject?->loadMissing('subject'));
        abort_unless($profile, 422, 'Set a language for this subject first.');

        $task = WritingTask::create([
            'grade_subject_id' => $group->grade_subject_id, 'group_id' => $group->id, 'created_by' => $user->id,
            'title' => $data['title'], 'instructions' => $data['instructions'], 'language_profile' => $profile['key'],
            'min_words' => $data['min_words'] ?? 0, 'max_words' => $data['max_words'] ?? null, 'due_at' => $data['due_at'] ?? null,
            'rubric' => [], 'max_marks' => 0, 'feedback_limit' => $data['feedback_limit'] ?? 5, 'status' => 'open',
        ]);

        return response()->json(['data' => ['id' => $task->id]], 201);
    }

    public function updateTask(Request $request, WritingTask $task): JsonResponse
    {
        $this->ownTask($request, $task);
        $data = $request->validate([
            'title' => ['sometimes', 'string', 'max:160'],
            'instructions' => ['sometimes', 'string', 'max:4000'],
            'due_at' => ['sometimes', 'nullable', 'date'],
            'min_words' => ['sometimes', 'integer', 'min:0', 'max:5000'],
            'max_words' => ['sometimes', 'nullable', 'integer', 'min:10', 'max:10000'],
            'feedback_limit' => ['sometimes', 'integer', 'min:0', 'max:20'],
            'status' => ['sometimes', 'in:open,closed'],
        ]);
        $task->update($data);

        return response()->json(['data' => ['id' => $task->id, 'status' => $task->status]]);
    }

    // ---------------------------------------------------- submissions ----

    public function submissions(Request $request, WritingTask $task): JsonResponse
    {
        $this->ownTask($request, $task);
        $students = User::whereIn('id', DB::table('group_students')->where('group_id', $task->group_id)->pluck('student_id'))
            ->where('role', 'student')->orderBy('name')->get(['id', 'name']);
        $subs = WritingSubmission::where('writing_task_id', $task->id)->get()->keyBy('student_id');

        return response()->json([
            'task' => ['id' => $task->id, 'title' => $task->title,
                'instructions' => $task->instructions, 'status' => $task->status, 'due_at' => $task->due_at?->toIso8601String()],
            'rows' => $students->map(function ($s) use ($subs, $task) {
                $sub = $subs->get($s->id);
                return [
                    'student_id' => $s->id, 'name' => $s->name, 'submission_id' => $sub?->id,
                    'status' => $sub?->status ?? 'not_started', 'word_count' => (int) ($sub->word_count ?? 0),
                    'feedback_used' => (int) ($sub->feedback_used ?? 0), 'submitted_at' => $sub?->submitted_at?->toIso8601String(),
                    'late' => $sub?->submitted_at && $task->due_at ? $sub->submitted_at->gt($task->due_at) : false,
                ];
            })->values(),
        ]);
    }

    public function submission(Request $request, WritingSubmission $submission): JsonResponse
    {
        $this->ownSubmission($request, $submission);
        $submission->load('student:id,name');

        return response()->json(['data' => [
            'id' => $submission->id, 'student' => $submission->student?->name, 'status' => $submission->status,
            'title' => $submission->title, 'body' => $submission->body, 'word_count' => (int) $submission->word_count,
            'submitted_at' => $submission->submitted_at?->toIso8601String(),
            'teacher_comment' => $submission->teacher_comment,
            'revisions' => $submission->revisions()->orderBy('revision_number')->get(['revision_number', 'kind', 'body', 'word_count', 'feedback', 'created_at']),
        ]]);
    }

    /** Practice work is never graded: the teacher sends a comment, or returns it for revision. */
    public function mark(Request $request, WritingSubmission $submission): JsonResponse
    {
        $this->ownSubmission($request, $submission);
        $data = $request->validate([
            'comment' => ['required', 'string', 'min:3', 'max:6000'],
            'action' => ['sometimes', 'in:review,return'],
        ]);
        abort_unless(in_array($submission->status, ['submitted', 'marked'], true), 422, 'This work has not been handed in.');

        if (($data['action'] ?? 'review') === 'return') {
            $submission->update(['status' => 'draft', 'return_note' => $data['comment'], 'submitted_at' => null]);
            return response()->json(['data' => ['status' => 'draft']]);
        }

        $submission->update([
            'status' => 'marked', 'teacher_comment' => $data['comment'],
            'marked_by' => $request->user()->id, 'marked_at' => now(), 'released_at' => now(),
        ]);

        return response()->json(['data' => ['status' => 'marked']]);
    }

    // ---------------------------------------------------------- insight ----

    /** What this class most needs: common error types and weakest criteria. */
    public function patterns(Request $request, WritingTask $task): JsonResponse
    {
        $this->ownTask($request, $task);
        $subs = WritingSubmission::where('writing_task_id', $task->id)->whereIn('status', ['submitted', 'marked'])->get();

        $latest = DB::table('writing_revisions')
            ->whereIn('writing_submission_id', $subs->pluck('id'))->where('kind', 'feedback')
            ->orderBy('revision_number')->get(['writing_submission_id', 'feedback'])->keyBy('writing_submission_id');

        $cats = [];
        foreach ($latest as $row) {
            $seen = [];
            foreach ((json_decode($row->feedback, true)['issues'] ?? []) as $issue) {
                $seen[$issue['category']] = true;
            }
            foreach (array_keys($seen) as $c) {
                $cats[$c] = ($cats[$c] ?? 0) + 1;
            }
        }
        arsort($cats);

        return response()->json([
            'students_with_feedback' => $latest->count(),
            'error_types' => collect($cats)->map(fn ($n, $k) => ['category' => $k, 'students' => $n])->values(),
        ]);
    }

    public function export(Request $request, WritingTask $task): StreamedResponse
    {
        $this->ownTask($request, $task);
        $students = User::whereIn('id', DB::table('group_students')->where('group_id', $task->group_id)->pluck('student_id'))
            ->where('role', 'student')->orderBy('name')->get(['id', 'name']);
        $subs = WritingSubmission::where('writing_task_id', $task->id)->get()->keyBy('student_id');

        return response()->streamDownload(function () use ($students, $subs) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Student', 'Status', 'Words', 'Hints used', 'Submitted', 'Teacher comment']);
            foreach ($students as $s) {
                $sub = $subs->get($s->id);
                fputcsv($out, [$s->name, $sub?->status === 'marked' ? 'reviewed' : ($sub?->status ?? 'not started'), $sub->word_count ?? '',
                    $sub->feedback_used ?? '', $sub?->submitted_at?->format('Y-m-d H:i'), $sub?->teacher_comment ?? '']);
            }
            fclose($out);
        }, 'revisionhub-writing-practice-' . now()->format('Y-m-d') . '.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    // ------------------------------------------------------- helpers ----

    private function teacher(Request $request): User
    {
        $u = $request->user();
        abort_unless($u && in_array($u->role, ['teacher', 'admin'], true), 403);
        return $u;
    }

    private function subjectQuery(User $u)
    {
        return GradeSubject::query()->active()->when(
            $u->role === 'admin',
            fn ($q) => $q->where('school_id', $u->school_id),
            fn ($q) => $q->where('teacher_id', $u->id)
        );
    }

    private function groupQuery(User $u)
    {
        return Group::query()->with('gradeSubject.subject')->whereNotNull('grade_subject_id')->when(
            $u->role === 'admin',
            fn ($q) => $q->whereHas('creator', fn ($c) => $c->where('school_id', $u->school_id)),
            fn ($q) => $q->where('created_by', $u->id)
        );
    }

    private function taskQuery(User $u)
    {
        return WritingTask::query()->when(
            $u->role === 'admin',
            fn ($q) => $q->whereHas('creator', fn ($c) => $c->where('school_id', $u->school_id)),
            fn ($q) => $q->where('created_by', $u->id)
        );
    }

    private function ownTask(Request $request, WritingTask $task): void
    {
        abort_unless($this->taskQuery($this->teacher($request))->whereKey($task->id)->exists(), 403);
    }

    private function ownSubmission(Request $request, WritingSubmission $submission): WritingTask
    {
        $task = $submission->task;
        $this->ownTask($request, $task);
        return $task;
    }

    private function validateTask(Request $request): array
    {
        return $request->validate([
            'group_id' => ['required', 'integer'],
            'title' => ['required', 'string', 'max:160'],
            'instructions' => ['required', 'string', 'max:4000'],
            'min_words' => ['nullable', 'integer', 'min:0', 'max:5000'],
            'max_words' => ['nullable', 'integer', 'min:10', 'max:10000'],
            'due_at' => ['nullable', 'date'],
            'feedback_limit' => ['nullable', 'integer', 'min:0', 'max:20'],
        ]);
    }
}
