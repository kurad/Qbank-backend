<?php

namespace App\Services;

use App\Models\TutorMessage;
use App\Models\TutorSession;
use App\Models\TutorSessionObjective;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Revision mode: the Tutor explains, gives examples and offers optional
 * practice. Nothing is gated and nothing counts toward mastery. Practice is
 * kept as revision evidence on each learning goal:
 *
 *   covered   - gone through, no evidence of understanding
 *   practised - some exercises answered, not yet convincing
 *   secure    - exercises answered well
 *
 * A skipped or unanswered exercise is "not shown", never "secure".
 */
class RevisionTutorService
{
    /** Exercises needed, and the share that must be right, to call a goal secure. */
    public const SECURE_MIN_CORRECT = 2;
    public const SECURE_MIN_ACCURACY = 0.75;

    public function __construct(
        protected TutorCheckpointService $checkpoints,
        protected TutorSessionService $sessions
    ) {}

    public function isRevision(TutorSession $session): bool
    {
        return ($session->session_mode ?? 'learning') === 'revision';
    }

    public function ensureRevision(TutorSession $session): void
    {
        if (!$this->isRevision($session)) {
            throw ValidationException::withMessages([
                'session' => 'This is not a revision session.',
            ]);
        }
    }

    /** covered | practised | secure, from the counts alone. */
    public static function stateFor(int $attempts, int $correct): string
    {
        if ($attempts <= 0) {
            return 'covered';
        }

        $accuracy = $correct / $attempts;

        return ($correct >= self::SECURE_MIN_CORRECT && $accuracy >= self::SECURE_MIN_ACCURACY)
            ? 'secure'
            : 'practised';
    }

    /** True when the student is getting a goal wrong more than right. */
    public static function isStruggling(int $attempts, int $correct): bool
    {
        return $attempts >= 2 && ($correct / $attempts) < 0.5;
    }

    public function practice(TutorSession $session): TutorMessage
    {
        $this->ensureRevision($session);

        return $this->checkpoints->generatePractice($session);
    }

    /**
     * @return array{checkpoint_message: TutorMessage, student_message: TutorMessage, feedback_message: TutorMessage, objective: TutorSessionObjective, correct: bool}
     */
    public function answer(
        TutorSession $session,
        TutorMessage $message,
        mixed $studentAnswer,
        int $studentId,
        array $aiAttachments = [],
        array $storedAttachments = []
    ): array {
        $this->ensureRevision($session);

        if ($session->status !== 'active') {
            throw ValidationException::withMessages([
                'session' => 'This Tutor session is no longer active.',
            ]);
        }

        $checkpoint = $message->metadata['checkpoint'] ?? null;

        if (!is_array($checkpoint) || empty($checkpoint['practice'])) {
            throw ValidationException::withMessages([
                'checkpoint' => 'This is not a revision exercise.',
            ]);
        }

        if (($checkpoint['status'] ?? 'pending') !== 'pending') {
            throw ValidationException::withMessages([
                'checkpoint' => 'This exercise has already been answered.',
            ]);
        }

        $current = $this->sessions->currentObjective($session);

        if (!$current || (int) $current->learning_objective_id !== (int) ($checkpoint['objective_id'] ?? 0)) {
            throw ValidationException::withMessages([
                'checkpoint' => 'This exercise belongs to an earlier learning goal.',
            ]);
        }

        // AI marking (short answers) happens before any database lock.
        $evaluation = $this->checkpoints->evaluatePractice(
            $session,
            $checkpoint,
            $studentAnswer,
            $aiAttachments
        );

        $correct = (bool) ($evaluation['correct'] ?? false);
        $misconception = trim((string) ($evaluation['misconception'] ?? ''));
        $answerText = $this->checkpoints->practiceAnswerText($checkpoint, $studentAnswer);

        if ($answerText === '' && !empty($storedAttachments)) {
            $answerText = 'Submitted an image answer.';
        }

        return DB::transaction(function () use (
            $session, $message, $checkpoint, $current, $evaluation, $correct,
            $misconception, $studentAnswer, $answerText, $storedAttachments
        ) {
            $locked = TutorMessage::query()->whereKey($message->id)->lockForUpdate()->firstOrFail();
            $metadata = $locked->metadata ?? [];

            if (($metadata['checkpoint']['status'] ?? 'pending') !== 'pending') {
                throw ValidationException::withMessages([
                    'checkpoint' => 'This exercise has already been answered.',
                ]);
            }

            $studentMessage = $session->messages()->create([
                'role' => 'user',
                'message_type' => 'checkpoint_answer',
                'content' => $answerText,
                'metadata' => [
                    'checkpoint_answer' => [
                        'checkpoint_message_id' => $locked->id,
                        'type' => $checkpoint['type'] ?? null,
                        'answer' => $studentAnswer,
                        'practice' => true,
                    ],
                    'attachments' => $storedAttachments,
                ],
            ]);

            $metadata['checkpoint']['status'] = 'answered';
            $metadata['checkpoint']['answered_at'] = now()->toISOString();
            $metadata['checkpoint']['student_answer'] = $studentAnswer;
            $metadata['checkpoint']['result'] = [
                'classification' => $evaluation['classification'] ?? 'unclear',
                'correct' => $correct,
                'understanding_score' => (int) ($evaluation['understanding_score'] ?? 0),
            ];
            $locked->update(['metadata' => $metadata]);

            /** @var TutorSessionObjective $objective */
            $objective = TutorSessionObjective::query()->whereKey($current->id)->lockForUpdate()->firstOrFail();

            $attempts = (int) $objective->revision_attempts + 1;
            $right = (int) $objective->revision_correct + ($correct ? 1 : 0);

            $objective->revision_attempts = $attempts;
            $objective->revision_correct = $right;
            $objective->revision_state = self::stateFor($attempts, $right);
            $objective->revision_misconceptions = $this->mergeMisconception(
                $objective->revision_misconceptions ?? [],
                (!$correct && $misconception !== '') ? $misconception : null
            );
            $objective->save();

            $feedback = $this->feedbackText($evaluation, $correct, $attempts, $right, $checkpoint);

            $feedbackMessage = $session->messages()->create([
                'role' => 'assistant',
                'message_type' => 'feedback',
                'content' => $feedback,
                'metadata' => [
                    'revision_practice' => [
                        'correct' => $correct,
                        'state' => $objective->revision_state,
                        'attempts' => $attempts,
                        'correct_count' => $right,
                        'struggling' => self::isStruggling($attempts, $right),
                    ],
                ],
            ]);

            $session->update(['last_activity_at' => now()]);

            return [
                'checkpoint_message' => $locked->fresh(),
                'student_message' => $studentMessage,
                'feedback_message' => $feedbackMessage,
                'objective' => $objective->fresh()->load('learningObjective'),
                'correct' => $correct,
            ];
        });
    }

    /**
     * Finish the current goal and move on. Free for the student at any time.
     * Returns the next goal (now in progress), or null when none is left.
     */
    public function advance(TutorSession $session): ?TutorSessionObjective
    {
        $this->ensureRevision($session);

        $current = $this->sessions->currentObjective($session);

        if (!$current) {
            return null;
        }

        return DB::transaction(function () use ($session, $current) {
            $objective = TutorSessionObjective::query()->whereKey($current->id)->lockForUpdate()->firstOrFail();

            $objective->revision_state = self::stateFor(
                (int) $objective->revision_attempts,
                (int) $objective->revision_correct
            );
            $objective->status = 'completed';
            $objective->completed_at = now();
            $objective->save();

            $session->unsetRelation('objectives');
            $next = $this->sessions->nextObjective($session->fresh(), $objective);

            if ($next) {
                $next->status = 'in_progress';
                $next->started_at = $next->started_at ?? now();
                $next->save();
            }

            $session->update(['last_activity_at' => now()]);

            return $next;
        });
    }

    /** Close a revision session once every goal has been gone through. */
    public function finish(TutorSession $session): TutorMessage
    {
        $this->ensureRevision($session);

        $session->update([
            'status' => 'completed',
            'ended_at' => $session->ended_at ?? now(),
            'last_activity_at' => now(),
        ]);

        $summary = $this->summary($session->fresh());

        $text = 'You have been through every learning goal in this topic.';
        if ($summary['secure'] > 0) {
            $text .= " {$summary['secure']} of {$summary['total']} are secure.";
        }
        if ($summary['covered'] > 0) {
            $text .= " {$summary['covered']} you only read through, so try the practice exercises on those next time to see what you really know.";
        }
        if ($summary['practised'] > 0) {
            $text .= " {$summary['practised']} need a little more practice.";
        }
        $text .= ' This was revision, so it does not count as a mastery check.';

        return $session->messages()->create([
            'role' => 'assistant',
            'message_type' => 'topic_completion',
            'content' => $text,
            'metadata' => ['revision_summary' => $summary],
        ]);
    }

    /** @return array{total:int, covered:int, practised:int, secure:int} */
    public function summary(TutorSession $session): array
    {
        $objectives = $session->objectives()->get();

        $counts = ['covered' => 0, 'practised' => 0, 'secure' => 0];

        foreach ($objectives as $objective) {
            $state = $objective->revision_state
                ?: self::stateFor((int) $objective->revision_attempts, (int) $objective->revision_correct);
            $counts[$state] = ($counts[$state] ?? 0) + 1;
        }

        return ['total' => $objectives->count(), ...$counts];
    }

    protected function mergeMisconception(array $existing, ?string $text): array
    {
        if ($text === null || $text === '') {
            return $existing;
        }

        $key = mb_strtolower(trim($text));

        foreach ($existing as $index => $row) {
            if (mb_strtolower(trim((string) ($row['text'] ?? ''))) === $key) {
                $existing[$index]['count'] = (int) ($row['count'] ?? 1) + 1;

                return array_values($existing);
            }
        }

        $existing[] = ['text' => mb_substr($text, 0, 240), 'count' => 1];

        return array_values($existing);
    }

    protected function feedbackText(array $evaluation, bool $correct, int $attempts, int $right, array $checkpoint): string
    {
        $feedback = trim((string) ($evaluation['feedback'] ?? ''));
        $explanation = trim((string) ($checkpoint['explanation'] ?? ''));

        if ($correct) {
            $text = 'Correct.' . ($feedback !== '' ? ' ' . $feedback : '');
            if ($attempts >= self::SECURE_MIN_CORRECT
                && self::stateFor($attempts, $right) === 'secure') {
                $text .= "\n\nYou have now answered enough on this goal to show you have it secure. Move on when you are ready.";
            }

            return $text;
        }

        $text = ($evaluation['classification'] ?? '') === 'partially_correct'
            ? 'You have part of the idea, but not all of it yet.'
            : 'Not quite.';

        if ($feedback !== '') {
            $text .= ' ' . $feedback;
        } elseif ($explanation !== '') {
            $text .= ' ' . $explanation;
        }

        if (self::isStruggling($attempts, $right)) {
            $text .= "\n\nThis idea is still giving you trouble, so ask me to explain it a different way or show another example before you try again.";
        } else {
            $text .= "\n\nAsk me to explain it another way, or try another exercise when you are ready.";
        }

        return $text;
    }
}
