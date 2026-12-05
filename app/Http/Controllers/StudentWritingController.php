<?php

namespace App\Http\Controllers;

use App\Models\WritingRevision;
use App\Models\WritingSubmission;
use App\Models\WritingTask;
use App\Services\WritingFeedbackService;
use App\Support\LanguageProfiles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Student Writing Studio: write, get coaching feedback, revise, submit. */
class StudentWritingController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $student = $this->student($request);
        $groupIds = DB::table('group_students')->where('student_id', $student->id)->pluck('group_id');

        $tasks = WritingTask::with(['group:id,group_name', 'gradeSubject.subject:id,name'])
            ->whereIn('group_id', $groupIds)
            ->orderByRaw("status = 'open' desc")->orderBy('due_at')->orderByDesc('id')
            ->get();
        $subs = WritingSubmission::where('student_id', $student->id)
            ->whereIn('writing_task_id', $tasks->pluck('id'))->get()->keyBy('writing_task_id');

        return response()->json(['data' => $tasks->filter(fn ($t) => $t->status === 'open' || $subs->has($t->id))
            ->map(fn ($t) => $this->taskPayload($t) + ['submission' => $this->submissionSummary($subs->get($t->id))])
            ->values()]);
    }

    public function show(Request $request, WritingTask $task): JsonResponse
    {
        $student = $this->student($request);
        $this->authorizeTask($student->id, $task);
        $task->loadMissing(['group:id,group_name', 'gradeSubject.subject:id,name']);
        $sub = WritingSubmission::where(['writing_task_id' => $task->id, 'student_id' => $student->id])->first();

        return response()->json(['data' => $this->taskPayload($task) + [
            'submission' => $sub ? $this->submissionFull($sub, $task) : null,
        ]]);
    }

    /** Autosave. Safe to call often and to retry after a lost connection. */
    public function save(Request $request, WritingTask $task): JsonResponse
    {
        $student = $this->student($request);
        $this->authorizeTask($student->id, $task);
        $data = $request->validate([
            'title' => ['nullable', 'string', 'max:160'],
            'body' => ['present', 'nullable', 'string', 'max:30000'],
            'base_saved_at' => ['nullable', 'string', 'max:40'], // the server timestamp this device last saw
        ]);

        return DB::transaction(function () use ($task, $student, $data) {
            $sub = WritingSubmission::where(['writing_task_id' => $task->id, 'student_id' => $student->id])->lockForUpdate()->first()
                ?? new WritingSubmission(['writing_task_id' => $task->id, 'student_id' => $student->id, 'status' => 'draft']);

            if ($sub->status !== 'draft') {
                return response()->json(['message' => 'This work was already handed in.'], 422);
            }
            abort_unless($task->status === 'open', 422, 'This task is closed.');

            // Another device saved newer text: let the student choose instead of overwriting it.
            $body = (string) ($data['body'] ?? '');
            if ($sub->exists && $sub->last_saved_at && trim((string) $sub->body) !== trim($body)
                && ($data['base_saved_at'] ?? null) !== $sub->last_saved_at->toIso8601String()) {
                return response()->json([
                    'conflict' => true,
                    'message' => 'A newer version was saved from another device.',
                    'server' => ['body' => $sub->body, 'title' => $sub->title, 'last_saved_at' => $sub->last_saved_at->toIso8601String()],
                ], 409);
            }

            $sub->fill([
                'title' => $data['title'] ?? $sub->title,
                'body' => $body,
                'word_count' => WritingSubmission::countWords($body),
                'last_saved_at' => now(),
            ])->save();

            return response()->json(['data' => ['last_saved_at' => $sub->last_saved_at->toIso8601String(), 'word_count' => $sub->word_count]]);
        });
    }

    public function feedback(Request $request, WritingTask $task, WritingFeedbackService $service): JsonResponse
    {
        $student = $this->student($request);
        $this->authorizeTask($student->id, $task);
        $data = $request->validate(['explain_in' => ['nullable', 'in:target,english']]);

        $sub = WritingSubmission::where(['writing_task_id' => $task->id, 'student_id' => $student->id])->first();
        abort_unless($sub && $sub->status === 'draft' && WritingSubmission::countWords($sub->body) >= 15, 422, 'Write at least a few sentences first, then ask for feedback.');
        abort_unless((int) $sub->feedback_used < (int) $task->feedback_limit, 422, 'You have used all your feedback requests for this task.');

        try {
            $feedback = $service->feedback($task, (string) $sub->body, $data['explain_in'] ?? 'target');
        } catch (Throwable $e) {
            Log::warning('Writing feedback failed', ['submission' => $sub->id, 'error' => $e->getMessage()]);
            return response()->json(['message' => 'Feedback is not available right now. Your writing is saved; try again in a moment.'], 503);
        }

        DB::transaction(function () use ($sub, $feedback) {
            $sub->refresh();
            $n = (int) $sub->revisions()->max('revision_number') + 1;
            WritingRevision::create([
                'writing_submission_id' => $sub->id, 'revision_number' => $n, 'kind' => 'feedback',
                'body' => (string) $sub->body, 'word_count' => (int) $sub->word_count, 'feedback' => $feedback,
            ]);
            $sub->increment('feedback_used');
        });

        return response()->json(['data' => $this->submissionFull($sub->fresh(), $task)]);
    }

    public function submit(Request $request, WritingTask $task): JsonResponse
    {
        $student = $this->student($request);
        $this->authorizeTask($student->id, $task);

        $sub = WritingSubmission::where(['writing_task_id' => $task->id, 'student_id' => $student->id])->first();
        abort_unless($sub && $sub->status === 'draft', 422, 'There is no draft to hand in.');
        abort_unless($task->status === 'open', 422, 'This task is closed.');
        $words = WritingSubmission::countWords($sub->body);
        abort_if($words < max(1, (int) $task->min_words), 422, "Write at least {$task->min_words} words before handing in (you have {$words}).");
        abort_if($task->max_words && $words > (int) $task->max_words * 1.2, 422, "This is far above the {$task->max_words}-word limit ({$words} words). Please shorten it.");

        DB::transaction(function () use ($sub, $words) {
            $n = (int) $sub->revisions()->max('revision_number') + 1;
            WritingRevision::create([
                'writing_submission_id' => $sub->id, 'revision_number' => $n, 'kind' => 'submitted',
                'body' => (string) $sub->body, 'word_count' => $words,
            ]);
            $sub->update(['status' => 'submitted', 'submitted_at' => now(), 'word_count' => $words, 'return_note' => null]);
        });

        return response()->json(['data' => $this->submissionFull($sub->fresh(), $task)]);
    }

    // ------------------------------------------------------------------

    private function student(Request $request)
    {
        $user = $request->user();
        abort_unless($user && $user->role === 'student', 403);
        return $user;
    }

    private function authorizeTask(int $studentId, WritingTask $task): void
    {
        abort_unless(DB::table('group_students')->where(['group_id' => $task->group_id, 'student_id' => $studentId])->exists(), 403);
    }

    private function taskPayload(WritingTask $t): array
    {
        $profile = LanguageProfiles::get($t->language_profile);
        return [
            'id' => $t->id,
            'title' => $t->title,
            'instructions' => $t->instructions,
            'language' => $profile['label'] ?? $t->language_profile,
            'language_key' => $t->language_profile,
            'class' => $t->group?->group_name,
            'subject' => $t->gradeSubject?->subject?->name,
            'min_words' => (int) $t->min_words,
            'max_words' => $t->max_words ? (int) $t->max_words : null,
            'due_at' => $t->due_at?->toIso8601String(),
            'feedback_limit' => (int) $t->feedback_limit,
            'status' => $t->status,
        ];
    }

    private function submissionSummary(?WritingSubmission $s): ?array
    {
        if (!$s) {
            return null;
        }
        return [
            'status' => $s->status,
            'word_count' => (int) $s->word_count,
            'returned' => $s->status === 'draft' && filled($s->return_note),
        ];
    }

    private function submissionFull(WritingSubmission $s, WritingTask $task): array
    {
        $released = $s->released_at !== null;
        $revisions = $s->revisions()->orderBy('revision_number')->get(['id', 'revision_number', 'kind', 'word_count', 'feedback', 'created_at']);

        return [
            'status' => $s->status,
            'title' => $s->title,
            'body' => $s->body,
            'word_count' => (int) $s->word_count,
            'last_saved_at' => $s->last_saved_at?->toIso8601String(),
            'feedback_used' => (int) $s->feedback_used,
            'feedback_left' => max(0, (int) $task->feedback_limit - (int) $s->feedback_used),
            'latest_feedback' => $revisions->where('kind', 'feedback')->last()?->feedback,
            'revisions' => $revisions->map(fn ($r) => [
                'revision_number' => $r->revision_number, 'kind' => $r->kind, 'word_count' => $r->word_count,
                'issue_count' => count($r->feedback['issues'] ?? []), 'created_at' => $r->created_at?->toIso8601String(),
            ])->values(),
            'return_note' => $s->status === 'draft' ? $s->return_note : null,
            'result' => $released && filled($s->teacher_comment) ? ['comment' => $s->teacher_comment] : null,
        ];
    }
}
