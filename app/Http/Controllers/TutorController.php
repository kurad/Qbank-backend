<?php

namespace App\Http\Controllers;

use App\Models\CourseMaterial;
use App\Models\GradeSubject;
use App\Models\Group;
use App\Models\LearningPeriod;
use App\Models\TutorMessage;
use App\Models\TutorSession;
use App\Models\Unit;
use App\Models\Topic;
use App\Services\GroqAIService;
use App\Services\TutorAIService;
use App\Services\TutorCheckpointService;
use App\Services\TutorContextService;
use App\Services\TutorDifficultyService;
use App\Services\TutorSessionService;
use App\Services\StudentTopicLearningService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class TutorController extends Controller

{

    public function __construct(
        protected TutorContextService $context,
        protected TutorSessionService $sessionsService,
        protected TutorAIService $ai,
        protected TutorCheckpointService $checkpoints,
        protected TutorDifficultyService $difficulty,
        protected StudentTopicLearningService $topicLearning

    ) {}

    public function groups(Request $request)

    {

        return response()->json([

            'data' => $this->context->studentGroups($request->user()),

        ]);
    }
    public function subjects(
        Request $request,
        Group $group
    ) {

        $user = $request->user();
        abort_unless($user, 401, 'Unauthenticated.');
        abort_unless($user->role === 'teacher', 403, 'Only teachers can access class subjects.');
        $subjects = GradeSubject::query()
            ->where('teacher_id', $user->id)
            ->where('school_id', $user->school_id)
            ->with([
                'subject:id,name',
                'gradeLevel:id,grade_name',

            ])
            ->orderBy('id')
            ->get();

        return response()->json(['data' => $subjects,]);
    }

    public function currentLearningPeriods(
        Request $request,
        Group $group
    ) {
        return response()->json([
            'data' => $this->context->currentLearningPeriods(
                $request->user(),
                $group
            ),

        ]);
    }

    public function learningPeriods(
        Request $request,
        Group $group
    ) {
        /*
         * A final checkpoint can resolve every objective before the learner
         * returns to the period overview. Reconcile those sessions first so
         * topic-learning state and period coverage are authoritative here.
         */
        $this->sessionsService->reconcileCompletedSessionsForStudent(
            $request->user()
        );

        $today = now()->toDateString();

        $periods = $this->context
            ->learningPeriodsForStudent($request->user(), $group, false)
            ->filter(
                fn(LearningPeriod $period) =>
                $period->start_date->toDateString() <= $today
            )
            ->map(function (LearningPeriod $period) use ($today, $request) {
                $period->setAttribute(
                    'learning_state',
                    $period->end_date->toDateString() < $today
                        ? 'previous'
                        : 'current'
                );

                $states = $this->topicLearning
                    ->periodStates($request->user(), $period);

                $period->topics->each(function ($item) use ($states) {
                    $state = $states->get($item->topic_id);
                    $item->setAttribute('student_state', $state ? [
                        'progression_status' => $state->progression_status,
                        'mastery_status' => $state->mastery_status,
                        'attempt_count' => (int) $state->attempt_count,
                        'best_score' => $state->best_score,
                        'last_score' => $state->last_score,
                        'move_on_chosen' => (bool) $state->move_on_chosen,
                        'move_on_reason' => $state->move_on_reason,
                    ] : null);
                });

                $period->setAttribute(
                    'student_summary',
                    $this->topicLearning->periodSummary($request->user(), $period)
                );

                return $period;
            })
            ->values();

        return response()->json([
            'data' => $periods,
        ]);
    }

    public function learningPeriodTopics(

        Request $request,

        Group $group,

        LearningPeriod $learningPeriod

    ) {

        return response()->json([

            'data' =>

            $this->context->learningPeriodTopics(

                $request->user(),

                $group,

                $learningPeriod

            ),

        ]);
    }

    public function units(

        Request $request,

        Group $group,

        GradeSubject $gradeSubject

    ) {

        return response()->json([

            'data' => $this->context->units(

                $request->user(),

                $group,

                $gradeSubject

            ),

        ]);
    }

    public function topics(

        Request $request,

        Group $group,

        GradeSubject $gradeSubject,

        $unit

    ) {

        $unit = Unit::findOrFail($unit);

        return response()->json([

            'data' => $this->context->topics(

                $request->user(),

                $group,

                $gradeSubject,

                $unit

            ),

        ]);
    }

    public function objectives(

        Request $request,

        Group $group,

        GradeSubject $gradeSubject,

        $unit,

        $topic

    ) {

        $unit = Unit::findOrFail($unit);

        $topic = Topic::findOrFail($topic);

        return response()->json([

            'data' => $this->context->objectives(

                $request->user(),

                $group,

                $gradeSubject,

                $unit,

                $topic

            ),

        ]);
    }

    /** Cached revision notes do not create a new Tutor session. */
    public function revisionNotes(Request $request, int $learningPeriod, int $topic, \App\Services\TutorRevisionNotesService $notes)
    {
        $saved = $notes->existing($request->user(), $learningPeriod, $topic);
        return response()->json(['data' => $saved ? [
            'content' => $saved->content,
            'updated_at' => $saved->updated_at,
        ] : null]);
    }

    public function prepareRevisionNotes(Request $request, int $learningPeriod, int $topic, \App\Services\TutorRevisionNotesService $notes)
    {
        $saved = $notes->generate($request->user(), $learningPeriod, $topic);
        return response()->json(['data' => [
            'content' => $saved->content,
            'updated_at' => $saved->updated_at,
        ]]);
    }

    public function createSession(Request $request)

    {

        $data = $request->validate([

            'group_id' => [

                'required',

                'integer',

                'exists:groups,id',

            ],

            'learning_period_id' => [

                'required',

                'integer',

                'exists:learning_periods,id',

            ],

            'grade_subject_id' => [

                'required',

                'integer',

                'exists:grade_subjects,id',

            ],

            'session_mode' => [

                'nullable',

                'in:learning,review,remediation',

            ],

            'topic_id' => [

                'required',

                'integer',

                'exists:topics,id',

            ],

            'learning_objective_id' => [

                'nullable',

                'integer',

                'exists:learning_objectives,id',

            ],

        ]);

        $session = $this->sessionsService->create(

            $request->user(),

            $data

        );

        return response()->json([

            'message' => 'Tutor session started successfully.',

            'data' => $session,

        ], 201);
    }

    public function message(

        Request $request,

        TutorSession $tutorSession

    ) {

        $this->authorizeStudentSession(
            $request,
            $tutorSession
        );

        $this->ensureActiveSession($tutorSession);

        $data = $request->validate([
            'message' => [
                'nullable',
                'string',
                'max:4000',
            ],
            'attachments' => [
                'nullable',
                'array',
                'max:4',
            ],
            'attachments.*' => [
                'file',
                'max:6144',
                'mimetypes:image/jpeg,image/png,image/webp,application/pdf,text/plain,text/markdown',
            ],
        ]);

        $uploadedFiles = $request->file('attachments', []);
        if (!is_array($uploadedFiles)) {
            $uploadedFiles = [$uploadedFiles];
        }

        $studentText = trim((string) ($data['message'] ?? ''));

        if ($studentText === '' && count($uploadedFiles) === 0) {
            throw ValidationException::withMessages([
                'message' => ['Write a message or attach a file.'],
            ]);
        }

        if ($studentText === '' && count($uploadedFiles)) {
            $studentText = 'Please help me understand the attached material.';
        }

        $currentObjective =
            $this->sessionsService->currentObjective(
                $tutorSession
            );

        abort_unless($currentObjective, 422, 'There is no supported learning goal available in this session.');

        $knowledge =
            $this->ai->conversationalTeachingContext(
                $tutorSession,
                $studentText,
                count($uploadedFiles) > 0
            );

        $aiAttachments = [];
        $totalBytes = 0;

        foreach ($uploadedFiles as $file) {
            if (!$file || !$file->isValid()) {
                continue;
            }

            $bytes = (int) $file->getSize();
            $totalBytes += $bytes;

            abort_if(
                $totalBytes > 10 * 1024 * 1024,
                422,
                'The combined Tutor attachments must be 10 MB or less.'
            );

            $contents = file_get_contents($file->getRealPath());
            abort_if($contents === false, 422, 'One of the attached files could not be read.');

            $aiAttachments[] = [
                'name' => $file->getClientOriginalName(),
                'mime_type' => $file->getMimeType() ?: $file->getClientMimeType(),
                'data' => base64_encode($contents),
            ];
        }

        $answer =
            $this->ai->respondToStudentMessage(
                $tutorSession,
                $studentText,
                $knowledge,
                $aiAttachments
            );

        $storedAttachments = [];

        foreach ($uploadedFiles as $file) {
            if (!$file || !$file->isValid()) {
                continue;
            }

            $extension = strtolower((string) $file->getClientOriginalExtension());
            $filename = (string) Str::uuid() . ($extension !== '' ? ".{$extension}" : '');
            $path = $file->storeAs(
                "tutor-chat/{$request->user()->id}/{$tutorSession->id}",
                $filename,
                'local'
            );

            $storedAttachments[] = [
                'original_name' => $file->getClientOriginalName(),
                'mime_type' => $file->getMimeType() ?: $file->getClientMimeType(),
                'size' => (int) $file->getSize(),
                'path' => $path,
            ];
        }

        $userMessage =
            $tutorSession
            ->messages()
            ->create([
                'role' => 'user',
                'message_type' => 'text',
                'content' => trim((string) ($data['message'] ?? '')) ?: 'Shared an attachment with the Tutor.',
                'metadata' => count($storedAttachments)
                    ? ['attachments' => $storedAttachments]
                    : null,
            ]);

        $chemistryVisual =
            $this->ai->chemistryVisual(
                $tutorSession,
                $answer
            );

        $assistantMessage =
            $tutorSession
            ->messages()
            ->create([
                'role' => 'assistant',
                'message_type' => 'text',
                'content' => $answer,
                'metadata' => $chemistryVisual
                    ? [
                        'chemistry_visual' =>
                            $chemistryVisual,
                    ]
                    : null,
            ]);

        $tutorSession->update(['last_activity_at' => now(),]);

        $pendingCheckpoint =
            $this->checkpoints
            ->pendingCheckpoint(
                $tutorSession
            );

        $freshSession =
            $this->sessionsService
            ->freshSession(
                $tutorSession
            );

        return response()->json([
            'data' => [
                'session_id' => $tutorSession->id,
                'answer' => $answer,
                'message' => $this->publicMessage($assistantMessage),
                'assistant_message' => $this->publicMessage($assistantMessage),
                'student_message' => $this->publicMessage($userMessage),
                'user_message' => $this->publicMessage($userMessage),
                'pending_checkpoint' =>
                $pendingCheckpoint
                    ? $this->checkpoints
                    ->publicCheckpoint(
                        $pendingCheckpoint
                    )
                    : null,
                'progress' => [
                    'objective_completed' => false,
                    'session_completed' => false,
                    'current_objective' =>
                    $this->publicObjective(
                        $currentObjective
                    ),
                    ...$this->difficulty->profile(
                        $tutorSession,
                        $currentObjective
                    ),
                ],
                'session' => $freshSession,
            ],
        ]);
    }

    public function messageAttachment(
        Request $request,
        TutorMessage $tutorMessage,
        int $index
    ) {
        $tutorMessage->loadMissing('session');
        abort_unless($tutorMessage->session, 404);

        $this->authorizeStudentSession(
            $request,
            $tutorMessage->session
        );

        $attachments = $tutorMessage->metadata['attachments'] ?? [];
        abort_unless(isset($attachments[$index]), 404, 'Attachment not found.');

        $attachment = $attachments[$index];
        $path = $attachment['path'] ?? null;

        abort_unless($path && Storage::disk('local')->exists($path), 404, 'Attachment file not found.');

        $absolutePath = Storage::disk('local')->path($path);
        $mime = $attachment['mime_type'] ?? 'application/octet-stream';
        $name = $attachment['original_name'] ?? basename($path);

        return response()->file($absolutePath, [
            'Content-Type' => $mime,
            'Content-Disposition' => 'inline; filename="' . addslashes($name) . '"',
        ]);
    }

    public function continueLearning(

        Request $request,

        TutorSession $tutorSession

    ) {

        $this->authorizeStudentSession(

            $request,

            $tutorSession

        );

        $this->ensureActiveSession($tutorSession);

        // Revision sessions have no learning checks; practice replaces them.
        abort_if(
            ($tutorSession->session_mode ?? 'learning') === 'revision',
            422,
            'Revision does not use learning checks. Use the practice exercises instead.'
        );

        // A checkpoint must never trigger material discovery or skip goals.
        // Only the objective introduction flow prepares and verifies sources.
        $currentObjective = $this->sessionsService->currentObjective(
            $tutorSession->fresh()->load('objectives.learningObjective')
        );
        abort_unless(
            $currentObjective
                && $currentObjective->status === 'in_progress'
                && in_array((string) $currentObjective->support_status, ['supported', 'supporting_source'], true),
            409,
            'The next learning objective has not been introduced yet. Please continue to the next objective before checking understanding.'
        );

        $difficulty = $this->difficulty->profile(

            $tutorSession,

            $currentObjective

        );

        abort_unless(

            $difficulty['checkpoint_ready'] ?? true,

            422,

            'Spend a little more time working through the explanation with your Tutor before trying another learning check.'

        );

        $checkpointMessage =

            $this->checkpoints->generate(

                $tutorSession

            );

        $tutorSession->update(['last_activity_at' => now(),]);

        return response()->json([

            'data' => [

                'session_id' => $tutorSession->id,

                'checkpoint' =>

                $this->checkpoints

                    ->publicCheckpoint(

                        $checkpointMessage

                    ),

                'current_objective' =>

                $this->publicObjective(

                    $currentObjective

                ),

                'learning_state' => 'checking_understanding',

            ],

        ]);
    }

    public function answerCheckpoint(

        Request $request,

        TutorSession $tutorSession,

        TutorMessage $checkpointMessage

    ) {

        $this->authorizeStudentSession(

            $request,

            $tutorSession

        );

        $this->ensureActiveSession(

            $tutorSession

        );

        abort_unless(

            (int) $checkpointMessage

                ->tutor_session_id === (int) $tutorSession->id,

            404

        );

        abort_unless($checkpointMessage->role === 'assistant' && $checkpointMessage->message_type === 'checkpoint', 404);

        $checkpoint =

            $checkpointMessage

                ->metadata['checkpoint']

            ?? null;

        abort_unless(

            is_array($checkpoint),

            422,

            'Checkpoint information is missing.'

        );

        abort_if(
            !empty($checkpoint['practice']),
            422,
            'Answer revision exercises from the revision practice screen.'
        );

        $type =

            $checkpoint['type']

            ?? null;

        $uploadedImages = $request->file(
            'attachments',
            []
        );

        if (!is_array($uploadedImages)) {
            $uploadedImages = [$uploadedImages];
        }

        if ($type === 'matching') {

            $data = $request->validate([

                'answer' => [

                    'required',

                    'array',

                    'min:1',

                ],

                'answer.*' => [

                    'required',

                    'string',

                    'max:200',

                ],

            ]);
        } else {

            $responseDepth =

                $checkpoint['response_depth']

                ?? 'short';

            $maxLength = match ($responseDepth) {

                'extended' => 12000,

                'medium' => 8000,

                default => 4000,
            };

            $rules = [
                'answer' => [
                    $type === 'short_answer'
                        ? 'nullable'
                        : 'required',
                    'string',
                    'max:' . $maxLength,
                ],
            ];

            if ($type === 'short_answer') {
                $rules['attachments'] = [
                    'nullable',
                    'array',
                    'max:2',
                ];

                $rules['attachments.*'] = [
                    'file',
                    'max:6144',
                    'mimetypes:image/jpeg,image/png,image/webp',
                ];
            }

            $data = $request->validate($rules);
        }

        $answerValue =
            $data['answer']
            ?? (
                $type === 'short_answer'
                    ? ''
                    : null
            );

        if (
            $type === 'short_answer'
            && trim((string) $answerValue) === ''
            && count($uploadedImages) === 0
        ) {
            throw ValidationException::withMessages([
                'answer' => [
                    'Write an answer or attach an image of your work.',
                ],
            ]);
        }

        $aiAttachments = [];
        $storedAttachments = [];
        $totalBytes = 0;

        if ($type === 'short_answer') {
            foreach ($uploadedImages as $file) {
                if (!$file || !$file->isValid()) {
                    continue;
                }

                $bytes = (int) $file->getSize();
                $totalBytes += $bytes;

                abort_if(
                    $totalBytes > 10 * 1024 * 1024,
                    422,
                    'The combined image answers must be 10 MB or less.'
                );

                $contents = file_get_contents(
                    $file->getRealPath()
                );

                abort_if(
                    $contents === false,
                    422,
                    'One of the image answers could not be read.'
                );

                $mime =
                    $file->getMimeType()
                    ?: $file->getClientMimeType();

                $aiAttachments[] = [
                    'name' =>
                        $file->getClientOriginalName(),
                    'mime_type' => $mime,
                    'data' => base64_encode($contents),
                ];

                $extension = strtolower(
                    (string)
                    $file->getClientOriginalExtension()
                );

                $filename =
                    (string) Str::uuid()
                    . (
                        $extension !== ''
                            ? ".{$extension}"
                            : ''
                    );

                $path = $file->storeAs(
                    "tutor-checkpoints/{$request->user()->id}/{$tutorSession->id}",
                    $filename,
                    'local'
                );

                $storedAttachments[] = [
                    'original_name' =>
                        $file->getClientOriginalName(),
                    'mime_type' => $mime,
                    'size' => $bytes,
                    'path' => $path,
                ];
            }
        }

        $result =

            $this->checkpoints->answer(

                $tutorSession,

                $checkpointMessage,

                $answerValue,

                $request->user()->id,

                $aiAttachments,

                $storedAttachments

            );

        $answeredCheckpoint = $checkpointMessage->fresh();

        $progress = $result['progress'];

        $freshSession =

            $this->sessionsService

            ->freshSession(

                $tutorSession

            );

        $currentObjective =

            $this->sessionsService

            ->currentObjective(

                $tutorSession->fresh()

            );

        /*
         * Keep an unsuccessful check on the SAME question so the learner can
         * receive feedback, ask questions, and retry in their own words. New
         * formal checks remain learner-triggered instead of being generated
         * automatically after every answer.
         */
        $nextCheckpoint = null;

        return response()->json([

            'data' => [

                'session_id' =>

                $tutorSession->id,

                'checkpoint' =>

                $this->checkpoints

                    ->publicCheckpoint(

                        $answeredCheckpoint

                    ),

                'answer_message' =>

                $this->publicMessage(

                    $result['student_message']

                ),

                'feedback' => $result['feedback_message']->content,

                'feedback_message' =>

                $this->publicMessage(

                    $result['feedback_message']

                ),

                'result' => [

                    'correct' =>

                        (bool) (

                            $result['evaluation']['correct']

                            ?? false

                        ),

                    'classification' =>

                        $result['evaluation']['classification']

                            ?? null,

                    'understanding_score' =>

                        $result['evaluation']['understanding_score']

                            ?? null,

                    'retry_allowed' =>

                        (bool) ($result['retry_allowed'] ?? false),

                    'checkpoint_attempt_number' =>

                        $result['checkpoint_attempt_number']

                            ?? null,

                    'max_checkpoint_attempts' =>

                        $result['max_checkpoint_attempts']

                            ?? null,

                ],

                'progress' => [

                    'objective_completed' =>

                    (bool) (

                        $progress['objective_completed']

                        ?? false

                    ),

                    'objective_resolved' =>

                    (bool) (

                        $progress['objective_resolved']

                        ?? $progress['objective_completed']

                        ?? false

                    ),

                    'objective_status' =>

                    $progress['objective_status']

                        ?? null,

                    'session_completed' =>

                    (bool) (

                        $progress['session_completed']

                        ?? false

                    ),

                    'attempt_number' =>

                    $progress['attempt_number']

                        ?? null,

                    'correct_attempts' =>

                    $progress['correct_attempts']

                        ?? null,

                    'teaching_action' =>

                    $progress['teaching_action']

                        ?? null,

                    'learning_state' =>

                    $progress['learning_state']

                        ?? null,

                    'checkpoint_ready' =>

                    $progress['checkpoint_ready']

                        ?? true,

                    'struggle_level' =>

                    $progress['struggle_level']

                        ?? 0,

                    'consecutive_unsuccessful' =>

                    $progress['consecutive_unsuccessful']

                        ?? 0,

                    'teacher_attention' =>

                    (bool) ($progress['teacher_attention'] ?? false),

                    'teacher_attention_reason' =>

                    $progress['teacher_attention_reason']

                        ?? null,

                    'repeated_misconception' =>

                    $progress['repeated_misconception']

                        ?? null,

                    'support_turns_since_check' =>

                    $progress['support_turns_since_check']

                        ?? 0,

                    'required_support_turns' =>

                    $progress['required_support_turns']

                        ?? 0,

                    'max_persistence_reached' =>

                    (bool) ($progress['max_persistence_reached'] ?? false),

                    'move_on_available' =>

                    (bool) ($progress['move_on_available'] ?? false),

                    'current_objective' =>

                    $currentObjective

                        ? $this->publicObjective(

                            $currentObjective

                        )

                        : null,

                ],

                'next_checkpoint' =>
                    $nextCheckpoint,

                'outstanding_checks' =>

                $this->checkpoints->outstandingCount($tutorSession),

                'session' => $freshSession,

            ],

        ]);
    }

    public function moveOnTopic(
        Request $request,
        TutorSession $tutorSession
    ) {
        $this->authorizeStudentSession($request, $tutorSession);

        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:80'],
        ]);

        $session = $this->sessionsService->moveOnWithReview(
            $request->user(),
            $tutorSession,
            $data['reason'] ?? null
        );

        return response()->json([
            'message' => 'You can continue to another topic. This topic remains marked for review.',
            'data' => [
                'session' => $session,
                'topic_state' => [
                    'progression_status' => 'covered',
                    'mastery_status' => 'needs_review',
                    'move_on_chosen' => true,
                    'move_on_reason' => $data['reason'] ?? null,
                ],
            ],
        ]);
    }

    public function nextObjective(
        Request $request,
        TutorSession $tutorSession
    ) {
        /*
         * Use the same introduction flow as introduceCurrentObjective().
         *
         * The older implementation returned:
         *
         *   { message, session }
         *
         * while the Vue client expects:
         *
         *   { data: { assistant_message, progress, session, ... } }
         *
         * Because of that mismatch, the new objective introduction was never
         * added to the conversation and the UI kept the previous learning
         * support state, making "Check understanding" appear immediately.
         */
        $this->authorizeStudentSession(
            $request,
            $tutorSession
        );

        $this->ensureActiveSession(
            $tutorSession
        );

        $currentObjective =
            $this->sessionsService->prepareCurrentObjectiveForLearning(
                $tutorSession,
                true // Explicit Continue action retries remaining material gaps.
            );

        if (!$currentObjective) {
            /*
             * An objective can be resolved while the next one turns out to be
             * unsupported by the approved material. prepareCurrentObjectiveForLearning()
             * records such gaps and may legitimately exhaust the remaining goals.
             * Complete the session instead of leaving the learner on a dead-end 422.
             */
            $remaining = $tutorSession->objectives()
                ->whereNotIn('status', [
                    'completed', 'mastered', 'needs_review', 'material_gap',
                ])->exists();

            abort_if(
                $remaining || !$tutorSession->objectives()->exists(),
                422,
                'The next learning goal could not be prepared. Please ask your teacher to review the learning material.'
            );

            // Gaps are NOT completed objectives. Do not close or mark this
            // topic covered even if every other objective is complete.
            if ($this->sessionsService->hasMaterialGaps($tutorSession)) {
                // All currently teachable objectives have been addressed. The
                // topic is NOT finished; preserve the session for future source
                // updates. The student may work on a different topic meanwhile.
                $answer = 'You have finished the parts of this lesson that are ready. Your progress is saved. Your teacher is preparing the remaining part, and you can return to it later.';
                $last = $tutorSession->messages()->latest('id')->first();
                $message = $last && $last->message_type === 'material_gap_waiting'
                    ? $last
                    : $tutorSession->messages()->create([
                        'role' => 'assistant',
                        'message_type' => 'material_gap_waiting',
                        'content' => $answer,
                    ]);
                return response()->json(['data' => [
                    'session_id' => $tutorSession->id,
                    'answer' => $answer,
                    'assistant_message' => $this->publicMessage($message),
                    'progress' => [
                        'objective_completed' => false,
                        'session_completed' => false,
                        'learning_state' => 'awaiting_teacher_material',
                        'checkpoint_ready' => false,
                        'current_objective' => null,
                        'next_objective' => null,
                    ],
                    'pending_checkpoint' => null,
                    'session' => $this->sessionsService->freshSession($tutorSession),
                ]]);
            }

            $hasEvidence = $tutorSession->objectives()
                    ->where('attempts', '>', 0)->exists()
                || $tutorSession->messages()->where('role', 'user')->exists();

            abort_unless(
                $hasEvidence,
                422,
                'This learning session has no student activity to complete.'
            );

            $hasReview = $tutorSession->objectives()
                ->whereIn('status', ['needs_review', 'material_gap'])
                ->exists();

            $tutorSession->update([
                'status' => 'completed',
                'ended_at' => $tutorSession->ended_at ?? now(),
                'last_activity_at' => now(),
            ]);

            $session = $this->sessionsService->synchronizeCompletedTopicState(
                $request->user(),
                $tutorSession->fresh()
            );

            $answer = $hasReview
                ? 'You have finished the available learning material. Some learning goals need your teacher’s review before this topic can be marked mastered.'
                : 'You have finished all the learning goals for this topic. Well done!';

            // Preserve the final guidance in the student's chat history too.
            $completionMessage = $tutorSession->messages()->create([
                'role' => 'assistant',
                'message_type' => 'topic_completion',
                'content' => $answer,
                'metadata' => [
                    'needs_review' => $hasReview,
                ],
            ]);

            return response()->json([
                'data' => [
                    'session_id' => $tutorSession->id,
                    'answer' => $answer,
                    'assistant_message' => $this->publicMessage($completionMessage),
                    'progress' => [
                        'objective_completed' => false,
                        'objective_resolved' => true,
                        'session_completed' => true,
                        'learning_state' => $hasReview
                            ? 'completed_with_review'
                            : 'completed',
                        'checkpoint_ready' => false,
                        'current_objective' => null,
                        'next_objective' => null,
                    ],
                    'pending_checkpoint' => null,
                    'session' => $session,
                ],
            ]);
        }

        /*
         * Generate a proper teaching introduction for the newly activated
         * objective. TutorAIService is explicitly instructed not to create a
         * formal checkpoint here.
         */
        $answer =
            $this->ai->introduceCurrentObjective(
                $tutorSession
            );

        /*
         * Persist the introduction in the Tutor conversation. This is
         * important both for the learner UI and for later AI context.
         */
        $assistantMessage =
            $tutorSession
            ->messages()
            ->create([
                'role' => 'assistant',
                'message_type' => 'objective_intro',
                'content' => $answer,
                'metadata' => [
                    'objective_id' =>
                        $currentObjective->id,
                ],
            ]);

        $tutorSession->update([
            'last_activity_at' => now(),
        ]);

        $freshSession =
            $this->sessionsService->freshSession(
                $tutorSession
            );

        return response()->json([
            'data' => [
                'session_id' =>
                    $tutorSession->id,

                'answer' =>
                    $answer,

                'assistant_message' =>
                    $this->publicMessage(
                        $assistantMessage
                    ),

                'current_objective' =>
                    $this->publicObjective(
                        $currentObjective
                    ),

                /*
                 * Refresh the adaptive state for the NEW objective.
                 * This prevents stale checkpoint_ready / learning_state
                 * values from the completed objective leaking into the UI.
                 */
                'progress' => [
                    'objective_completed' =>
                        false,

                    'objective_resolved' =>
                        false,

                    'session_completed' =>
                        false,

                    'learning_state' =>
                        'teaching',

                    'current_objective' =>
                        $this->publicObjective(
                            $currentObjective
                        ),

                    ...$this->difficulty->profile(
                        $tutorSession,
                        $currentObjective
                    ),
                ],

                'pending_checkpoint' =>
                    null,

                'session' =>
                    $freshSession,
            ],
        ]);
    }

    public function skipCheckpoint(

        Request $request,

        TutorSession $tutorSession,

        TutorMessage $checkpointMessage

    ) {

        $this->authorizeStudentSession($request, $tutorSession);

        $this->ensureActiveSession($tutorSession);

        abort_unless(

            (int) $checkpointMessage->tutor_session_id

                === (int) $tutorSession->id,

            404

        );

        $skipped = $this->checkpoints->skip(

            $tutorSession,

            $checkpointMessage

        );

        $freshSession = $this->sessionsService->freshSession(

            $tutorSession

        );

        return response()->json([

            'data' => [

                'session_id' => $tutorSession->id,

                'checkpoint' =>

                $this->checkpoints->publicCheckpoint($skipped),

                'pending_checkpoint' => null,

                'outstanding_checks' =>

                $this->checkpoints->outstandingCount($tutorSession),

                'session' => $freshSession,

            ],

        ]);
    }

    public function reopenCheckpoint(
        Request $request,
        TutorSession $tutorSession
    ) {
        $this->authorizeStudentSession($request, $tutorSession);
        $this->ensureActiveSession($tutorSession);

        // A check that is already open must be answered first.
        abort_if(
            $this->checkpoints->pendingCheckpoint($tutorSession),
            409,
            'You already have an open learning check.'
        );

        $message = $this->checkpoints->reopenSkippedForCurrentObjective($tutorSession);

        abort_unless($message, 404, 'There is no skipped check to return to.');

        return response()->json([
            'data' => [
                'session_id' => $tutorSession->id,
                'checkpoint' => $this->checkpoints->publicCheckpoint($message),
                'pending_checkpoint' => $this->checkpoints->publicCheckpoint($message),
                'outstanding_checks' => $this->checkpoints->outstandingCount($tutorSession),
                'session' => $this->sessionsService->freshSession($tutorSession),
            ],
        ]);
    }

    /** Offer one revision exercise for the current learning goal. */
    public function revisionPractice(
        Request $request,
        TutorSession $tutorSession
    ) {
        $this->authorizeStudentSession($request, $tutorSession);
        $this->ensureActiveSession($tutorSession);

        $message = app(\App\Services\RevisionTutorService::class)->practice($tutorSession);

        $public = $this->checkpoints->publicCheckpoint($message);

        return response()->json([
            'data' => [
                'session_id' => $tutorSession->id,
                'checkpoint' => $public,
                'pending_checkpoint' => $public,
                'session' => $this->sessionsService->freshSession($tutorSession),
            ],
        ]);
    }

    /**
     * One-tap "how did that go?" for a learning goal: easy | ok | hard.
     * Adapts the Tutor's next start and feeds a class-level view for the
     * teacher. It never affects mastery or progress.
     */
    public function objectiveCheckin(Request $request, TutorSession $tutorSession, int $objective)
    {
        $this->authorizeStudentSession($request, $tutorSession);

        $data = $request->validate([
            'felt' => ['required', 'in:easy,ok,hard'],
        ]);

        $sessionObjective = $tutorSession->objectives()->whereKey($objective)->firstOrFail();
        $sessionObjective->update(['felt' => $data['felt']]);

        return response()->json(['data' => ['id' => $sessionObjective->id, 'felt' => $sessionObjective->felt]]);
    }

    /**
     * A short optional icebreaker after a finished goal. The teacher's class
     * setting decides whether and how often. Never marked, never evidence.
     */
    public function objectiveIcebreaker(Request $request, TutorSession $tutorSession, int $objective)
    {
        $this->authorizeStudentSession($request, $tutorSession);

        $sessionObjective = $tutorSession->objectives()->whereKey($objective)->firstOrFail();
        $tutorSession->loadMissing('learningPeriod');
        $setting = $tutorSession->learningPeriod?->tutor_icebreakers ?? 'occasional';

        $none = fn () => response()->json(['data' => ['eligible' => false]]);

        if ($setting === 'off'
            || $sessionObjective->icebreaker_state !== null
            || !in_array(strtolower((string) $sessionObjective->status), ['completed', 'mastered'], true)) {
            return $none();
        }

        $others = $tutorSession->objectives()
            ->where('id', '!=', $sessionObjective->id)
            ->whereNotNull('icebreaker_state')
            ->orderBy('objective_order')
            ->get(['objective_order', 'icebreaker_state']);

        // Learners who keep skipping them get fewer.
        $lastTwo = $others->take(-2)->pluck('icebreaker_state');
        if ($lastTwo->count() === 2 && $lastTwo->every(fn ($state) => $state === 'skipped')) {
            return $none();
        }

        if ($setting === 'occasional') {
            $previous = $others->firstWhere('objective_order', (int) $sessionObjective->objective_order - 1);
            if ($previous || $others->last()?->icebreaker_state === 'skipped') {
                return $none();
            }
        }

        $icebreaker = $this->ai->icebreaker($tutorSession, $sessionObjective->load('learningObjective'));
        if (!$icebreaker) {
            return $none();
        }

        $sessionObjective->update(['icebreaker_state' => 'shown']);

        return response()->json(['data' => ['eligible' => true] + $icebreaker]);
    }

    public function objectiveIcebreakerRespond(Request $request, TutorSession $tutorSession, int $objective)
    {
        $this->authorizeStudentSession($request, $tutorSession);

        $data = $request->validate([
            'action' => ['required', 'in:tried,skipped'],
        ]);

        $sessionObjective = $tutorSession->objectives()->whereKey($objective)->firstOrFail();
        if ($sessionObjective->icebreaker_state === 'shown') {
            $sessionObjective->update(['icebreaker_state' => $data['action']]);
        }

        return response()->json(['data' => ['icebreaker_state' => $sessionObjective->icebreaker_state]]);
    }

    /** Mark a revision exercise. Never changes mastery or blocks progress. */
    public function revisionAnswer(
        Request $request,
        TutorSession $tutorSession,
        TutorMessage $checkpointMessage
    ) {
        $this->authorizeStudentSession($request, $tutorSession);
        $this->ensureActiveSession($tutorSession);

        abort_unless(
            (int) $checkpointMessage->tutor_session_id === (int) $tutorSession->id
                && $checkpointMessage->role === 'assistant'
                && $checkpointMessage->message_type === 'checkpoint',
            404
        );

        $checkpoint = $checkpointMessage->metadata['checkpoint'] ?? null;
        abort_unless(is_array($checkpoint), 422, 'Exercise information is missing.');

        if (($checkpoint['type'] ?? null) === 'matching') {
            $data = $request->validate([
                'answer' => ['required', 'array', 'min:1'],
                'answer.*' => ['required', 'string', 'max:200'],
            ]);
        } else {
            $data = $request->validate([
                'answer' => ['required', 'string', 'max:8000'],
            ]);
        }

        $result = app(\App\Services\RevisionTutorService::class)->answer(
            $tutorSession,
            $checkpointMessage,
            $data['answer'],
            (int) $request->user()->id
        );

        $objective = $result['objective'];

        return response()->json([
            'data' => [
                'session_id' => $tutorSession->id,
                'checkpoint' => $this->checkpoints->publicCheckpoint($result['checkpoint_message']),
                'student_message' => $this->publicMessage($result['student_message']),
                'assistant_message' => $this->publicMessage($result['feedback_message']),
                'pending_checkpoint' => null,
                'revision' => [
                    'correct' => $result['correct'],
                    'objective_id' => $objective->id,
                    'state' => $objective->revision_state,
                    'attempts' => (int) $objective->revision_attempts,
                    'correct_count' => (int) $objective->revision_correct,
                    'struggling' => \App\Services\RevisionTutorService::isStruggling(
                        (int) $objective->revision_attempts,
                        (int) $objective->revision_correct
                    ),
                ],
                'session' => $this->sessionsService->freshSession($tutorSession),
            ],
        ]);
    }

    /** Move on to the next learning goal. Always allowed in revision. */
    public function revisionAdvance(
        Request $request,
        TutorSession $tutorSession
    ) {
        $this->authorizeStudentSession($request, $tutorSession);
        $this->ensureActiveSession($tutorSession);

        $revision = app(\App\Services\RevisionTutorService::class);
        $revision->ensureRevision($tutorSession);

        $next = $revision->advance($tutorSession);

        if ($next) {
            // Same introduction flow the learning mode uses for a new goal.
            return $this->nextObjective($request, $tutorSession->fresh());
        }

        $message = $revision->finish($tutorSession);

        return response()->json([
            'data' => [
                'session_id' => $tutorSession->id,
                'answer' => $message->content,
                'assistant_message' => $this->publicMessage($message),
                'progress' => [
                    'objective_completed' => true,
                    'objective_resolved' => true,
                    'session_completed' => true,
                    'learning_state' => 'completed',
                    'checkpoint_ready' => false,
                    'current_objective' => null,
                    'next_objective' => null,
                ],
                'revision_summary' => $revision->summary($tutorSession->fresh()),
                'pending_checkpoint' => null,
                'session' => $this->sessionsService->freshSession($tutorSession),
            ],
        ]);
    }

    public function sessions(Request $request)

    {

        /*
         * Older sessions could remain marked active even after every learning
         * objective had been resolved. Reconcile them before returning the
         * session list so the frontend receives the real learning state.
         */
        $this->sessionsService
            ->reconcileCompletedSessionsForStudent(
                $request->user()
            );

        $data = $request->validate([

            'status' => [

                'nullable',

                'in:active,completed,abandoned',

            ],

            'group_id' => [

                'nullable',

                'integer',

            ],

            'learning_period_id' => [

                'nullable',

                'integer',

            ],

            'topic_id' => [

                'nullable',

                'integer',

            ],

            'per_page' => [

                'nullable',

                'integer',

                'min:1',

                'max:100',

            ],

        ]);

        $sessions =

            TutorSession::query()

            ->where(

                'student_id',

                $request->user()->id

            )

            ->when(

                $data['status'] ?? null,

                fn($query, $status) =>

                $query->where(

                    'status',

                    $status

                )

            )

            ->when(

                $data['group_id'] ?? null,

                fn($query, $id) =>

                $query->where(

                    'group_id',

                    $id

                )

            )

            ->when(

                $data['learning_period_id'] ?? null,

                fn($query, $id) =>

                $query->where(

                    'learning_period_id',

                    $id

                )

            )

            ->when(

                $data['topic_id'] ?? null,

                fn($query, $id) =>

                $query->where(

                    'topic_id',

                    $id

                )

            )

            ->with([

                'group:id,group_name,class_code',

                'learningPeriod:id,group_id,grade_subject_id,title,start_date,end_date,status',

                'gradeSubject.subject:id,name',

                'unit:id,name',

                'topic:id,topic_name',

            ])

            ->withCount('messages')

            ->latest('last_activity_at')

            ->paginate(

                (int) (

                    $data['per_page']

                    ?? 15

                )

            );

        return response()->json([

            'data' => $sessions,

        ]);
    }

    public function showSession(

        Request $request,

        TutorSession $tutorSession

    ) {

        $this->authorizeStudentSession(

            $request,

            $tutorSession

        );

        $tutorSession =
            $this->sessionsService
                ->reconcileCompletionState(
                    $request->user(),
                    $tutorSession
                );

        $session =

            $tutorSession->load([

                'group:id,group_name,class_code',

                'learningPeriod:id,group_id,grade_subject_id,title,description,start_date,end_date,status,tutor_mode,tutor_tone,tutor_icebreakers',

                'gradeSubject.subject:id,name',

                'gradeSubject.gradeLevel:id,grade_name',

                'unit:id,name',

                'topic:id,topic_name',

                'objectives.learningObjective:id,topic_id,code,objective,description,order,status',

                'messages:id,tutor_session_id,role,message_type,content,metadata,created_at',

            ]);

        $messages = $session->messages

            ->map(function (

                TutorMessage $message

            ) {

                if ($message->role === 'assistant' && $message->message_type === 'checkpoint') {

                    return [

                        'id' => $message->id,

                        'tutor_session_id' => $message->tutor_session_id,

                        'role' => $message->role,

                        'message_type' => 'checkpoint',

                        'content' => $message->content,

                        'checkpoint' => $this->checkpoints->publicCheckpoint($message),

                        'created_at' => $message->created_at,

                    ];
                }

                return $this->publicMessage($message);
            })

            ->values();

        $pendingCheckpoint =

            $session->status === 'active'

            ? $this->checkpoints

            ->pendingCheckpoint(

                $session

            )

            : null;

        /*

         * Remove loaded raw messages before returning the

         * session object.

         */

        $session->unsetRelation(

            'messages'

        );

        $sessionData =

            $session->toArray();

        $sessionData['messages'] =

            $messages;

        $sessionData['pending_checkpoint'] =

            $pendingCheckpoint

            ? $this->checkpoints

            ->publicCheckpoint(

                $pendingCheckpoint

            )

            : null;

        $currentObjective = $this->sessionsService->currentObjective($session);

        $sessionData['learning_support'] = $currentObjective

            ? $this->difficulty->profile($session, $currentObjective)

            : [

                'learning_state' => 'completed',

                'checkpoint_ready' => false,

                'teacher_attention' => false,

                'struggle_level' => 0,

            ];

        return response()->json([

            'data' => $sessionData,

        ]);
    }

    /**

     * ---------------------------------------------------------

     * End Tutor session.

     * ---------------------------------------------------------

     */

    public function endSession(

        Request $request,

        TutorSession $tutorSession

    ) {

        $this->authorizeStudentSession(

            $request,

            $tutorSession

        );

        $data = $request->validate([

            'status' => [

                'nullable',

                'in:completed,abandoned',

            ],

        ]);

        return response()->json([

            'data' =>

            $this->sessionsService->finish(

                $request->user(),

                $tutorSession,

                $data['status']

                    ?? 'abandoned'

            ),

        ]);
    }

    /**

     * ---------------------------------------------------------

     * Legacy Tutor endpoint.

     * ---------------------------------------------------------

     *

     * Retained temporarily for old clients.

     */

    public function ask(

        Request $request,

        GroqAIService $groqAI

    ) {

        $data = $request->validate([

            'course_material_id' => [

                'required',

                'integer',

                'exists:course_materials,id',

            ],

            'session_id' => [

                'nullable',

                'integer',

                'exists:tutor_sessions,id',

            ],

            'message' => [

                'required',

                'string',

                'max:4000',

            ],

            'conversation' => [

                'nullable',

                'array',

                'max:20',

            ],

            'conversation.*.role' => [

                'required',

                'in:user,assistant',

            ],

            'conversation.*.content' => [

                'required',

                'string',

                'max:4000',

            ],

        ]);

        $material =

            CourseMaterial::query()

            ->whereKey(

                $data['course_material_id']

            )

            ->where(

                'status',

                'approved'

            )

            ->where(

                'extraction_status',

                'ready'

            )

            ->whereNotNull(

                'extracted_text'

            )

            ->firstOrFail();

        $session = null;

        if (!empty($data['session_id'])) {

            $session =

                TutorSession::whereKey(

                    $data['session_id']

                )

                ->where(

                    'student_id',

                    $request->user()->id

                )

                ->firstOrFail();
        }

        if (!$session) {

            $session =

                TutorSession::create([

                    'student_id' =>

                    $request->user()->id,

                    'course_material_id' =>

                    $material->id,

                    'title' =>

                    $material->title,

                    'status' =>

                    'active',

                    'started_at' =>

                    now(),

                    'last_activity_at' =>

                    now(),

                ]);
        }

        $messages =

            $session

            ->messages()

            ->latest()

            ->limit(20)

            ->get()

            ->reverse()

            ->values()

            ->map(

                fn(

                    TutorMessage $message

                ) => [

                    'role' =>

                    $message->role,

                    'content' =>

                    $message->content,

                ]

            )

            ->all();

        if (empty($messages)) {

            $messages =

                collect(

                    $data['conversation'] ?? []

                )

                ->map(

                    fn(array $message) => [

                        'role' =>

                        $message['role'],

                        'content' =>

                        $message['content'],

                    ]

                )

                ->all();
        }

        $messages[] = [

            'role' => 'user',

            'content' =>

            $data['message'],

        ];

        $answer =

            $groqAI->askTutor(

                $material->title,

                $material->extracted_text,

                $messages

            );

        $session->messages()->createMany([

            [

                'role' => 'user',

                'message_type' => 'text',

                'content' => $data['message'],

            ],

            [

                'role' => 'assistant',

                'message_type' => 'text',

                'content' => $answer,

            ],

        ]);

        $session->update(['last_activity_at' => now(),]);

        return response()->json([

            'data' => [

                'session_id' => $session->id,

                'answer' => $answer,

                'course_material' => [

                    'id' => $material->id,

                    'title' => $material->title,

                    'subject_id' => $material->subject_id,

                    'topic_id' => $material->topic_id,

                ],

            ],

        ]);
    }

    protected function authorizeStudentSession(

        Request $request,

        TutorSession $session

    ): void {

        abort_unless((int) $session->student_id === (int) $request->user()->id, 403);
    }

    protected function ensureActiveSession(

        TutorSession $session

    ): void {

        abort_if($session->status !== 'active', 422, 'This Tutor session is no longer active.');
    }

    protected function publicMessage(

        TutorMessage $message

    ): array {

        return [

            'id' => $message->id,

            'tutor_session_id' => $message->tutor_session_id,

            'role' => $message->role,

            'message_type' => $message->message_type,

            'content' => $message->content,

            'metadata' => $this->publicMessageMetadata($message),

            'created_at' => $message->created_at,

        ];
    }

    protected function publicMessageMetadata(TutorMessage $message): ?array
    {
        $metadata = is_array($message->metadata) ? $message->metadata : [];

        if (isset($metadata['attachments']) && is_array($metadata['attachments'])) {
            $metadata['attachments'] = collect($metadata['attachments'])
                ->values()
                ->map(function ($attachment, $index) use ($message) {
                    return [
                        'index' => $index,
                        'original_name' => $attachment['original_name'] ?? 'Attachment',
                        'mime_type' => $attachment['mime_type'] ?? 'application/octet-stream',
                        'size' => (int) ($attachment['size'] ?? 0),
                        'url' => "/api/tutor/messages/{$message->id}/attachments/{$index}",
                    ];
                })
                ->all();
        }

        return $metadata ?: null;
    }

    protected function publicObjective(

        $sessionObjective

    ): ?array {

        if (!$sessionObjective) {

            return null;
        }

        $objective = $sessionObjective->learningObjective;

        return [

            'id' => $sessionObjective->id,

            'learning_objective_id' => $sessionObjective->learning_objective_id,

            'objective_order' => $sessionObjective->objective_order,

            'status' => $sessionObjective->status,

            'support_status' => $sessionObjective->support_status ?? 'unknown',

            'support_reason' => $sessionObjective->support_reason,

            'objective' => $objective ? [

                'id' => $objective->id,

                'code' => $objective->code,

                'objective' => $objective->objective,

                'description' => $objective->description,

            ] : null,

        ];
    }
}
