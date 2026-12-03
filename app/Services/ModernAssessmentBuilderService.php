<?php

namespace App\Services;

use App\Models\Assessment;
use App\Models\LearningObjective;
use App\Models\Question;
use App\Models\Topic;
use App\Models\Unit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ModernAssessmentBuilderService
{
    /**
     * Create a new assessment draft.
     */
    public function createDraft(
        int $creatorId,
        array $data
    ): Assessment {
        return Assessment::create([
            'title' => $data['title'],

            'type' =>
            $data['type'] ??
                'quiz',

            'creator_id' =>
            $creatorId,

            'question_count' =>
            0,

            'delivery_mode' =>
            $data['delivery_mode'] ??
                'online',

            'due_date' =>
            null,

            'is_timed' =>
            (bool) (
                $data['is_timed'] ??
                false
            ),

            'time_limit' =>
            $data['time_limit'] ??
                null,

            'instructions' =>
            $data['instructions'] ??
                null,

            'shuffle_questions' => (bool) ($data['shuffle_questions'] ?? false),
            'shuffle_options' => (bool) ($data['shuffle_options'] ?? false),
            'status' =>
            'draft',
        ]);
    }

    /**
     * Return everything required by the builder.
     */
    public function getForBuilder(
        Assessment $assessment
    ): Assessment {
        return $assessment->load([
            'units.gradeSubject.gradeLevel',
            'units.gradeSubject.subject',

            'topics.unit',
            'topics.learningObjectives',

            'learningObjectives.topic.unit',

            'assessmentQuestions.question.topic.unit',
            'assessmentQuestions.question.learningObjective',
            'assessmentQuestions.question.subQuestions',
        ]);
    }

    /**
     * Update basic assessment information.
     */
    public function updateAssessment(
        Assessment $assessment,
        int $userId,
        array $data
    ): Assessment {
        $this->ensureDraftOwner(
            $assessment,
            $userId
        );

        $isTimed =
            (bool) (
                $data['is_timed'] ??
                false
            );

        // An existing started attempt must retain its published presentation policy.
        $hasStarted = $assessment->studentAssessments()
            ->whereIn('status', ['in_progress', 'completed', 'graded', 'under_review'])
            ->exists();
        foreach (['shuffle_questions', 'shuffle_options'] as $key) {
            if ($hasStarted && array_key_exists($key, $data)
                && (bool) $assessment->{$key} !== (bool) $data[$key]) {
                throw ValidationException::withMessages([$key => 'Cannot change shuffling after an attempt has started.']);
            }
        }

        $assessment->update([
            'title' =>
            $data['title'],

            'type' =>
            $data['type'] ??
                'quiz',

            'delivery_mode' =>
            $data['delivery_mode'] ??
                'online',

            'is_timed' =>
            $isTimed,

            'time_limit' =>
            $isTimed
                ? (
                    $data['time_limit'] ??
                    null
                )
                : null,

            'instructions' =>
            $data['instructions'] ??
                null,
            'shuffle_questions' => (bool) ($data['shuffle_questions'] ?? $assessment->shuffle_questions),
            'shuffle_options' => (bool) ($data['shuffle_options'] ?? $assessment->shuffle_options),
        ]);

        return $this->getForBuilder(
            $assessment->fresh()
        );
    }

    /**
     * Update assessment blueprint.
     */
    public function updateBlueprint(
        Assessment $assessment,
        int $userId,
        array $data
    ): Assessment {
        $this->ensureDraftOwner(
            $assessment,
            $userId
        );

        $mode =
            $data['mode'] ??
            'manual';

        $totalQuestions =
            (int) (
                $data['total_questions'] ??
                0
            );

        if ($totalQuestions < 1) {
            throw ValidationException::withMessages([
                'total_questions' =>
                'The assessment must contain at least one question.',
            ]);
        }

        $bloomDistribution = [
            'remembering' =>
            (int) (
                $data['bloom_distribution']['remembering'] ??
                0
            ),

            'understanding' =>
            (int) (
                $data['bloom_distribution']['understanding'] ??
                0
            ),

            'applying' =>
            (int) (
                $data['bloom_distribution']['applying'] ??
                0
            ),

            'analyzing' =>
            (int) (
                $data['bloom_distribution']['analyzing'] ??
                0
            ),

            'evaluating' =>
            (int) (
                $data['bloom_distribution']['evaluating'] ??
                0
            ),

            'creating' =>
            (int) (
                $data['bloom_distribution']['creating'] ??
                0
            ),
        ];

        if ($mode === 'blueprint') {
            $bloomTotal =
                array_sum(
                    $bloomDistribution
                );

            if (
                $bloomTotal !==
                $totalQuestions
            ) {
                throw ValidationException::withMessages([
                    'bloom_distribution' =>
                    "Bloom's distribution must total {$totalQuestions} questions. Current total: {$bloomTotal}.",
                ]);
            }
        }

        $typeDistribution = null;

        if (
            isset(
                $data['type_distribution']
            )
        ) {
            $candidate = [
                'mcq' =>
                (int) (
                    $data['type_distribution']['mcq'] ??
                    0
                ),

                'true_false' =>
                (int) (
                    $data['type_distribution']['true_false'] ??
                    0
                ),

                'matching' =>
                (int) (
                    $data['type_distribution']['matching'] ??
                    0
                ),

                'short_answer' =>
                (int) (
                    $data['type_distribution']['short_answer'] ??
                    0
                ),

                'open_ended' =>
                (int) (
                    $data['type_distribution']['open_ended'] ??
                    0
                ),
            ];

            $typeTotal =
                array_sum(
                    $candidate
                );

            if ($typeTotal > 0) {
                if (
                    $typeTotal !==
                    $totalQuestions
                ) {
                    throw ValidationException::withMessages([
                        'type_distribution' =>
                        "Question type distribution must total {$totalQuestions} questions. Current total: {$typeTotal}.",
                    ]);
                }

                $typeDistribution =
                    $candidate;
            }
        }

        $assessment->update([
            'question_blueprint' => [
                'mode' =>
                $mode,

                'total_questions' =>
                $totalQuestions,

                'bloom_distribution' =>
                $bloomDistribution,

                'type_distribution' =>
                $typeDistribution,
            ],
        ]);

        return $this->getForBuilder(
            $assessment->fresh()
        );
    }

    /**
     * Save assessment curriculum scope.
     *
     * Objectives are optional.
     *
     * Topics are the minimum meaningful scope.
     */
    public function setScope(
        Assessment $assessment,
        int $userId,
        array $unitIds,
        array $topicIds,
        array $objectiveIds
    ): Assessment {
        $this->ensureDraftOwner(
            $assessment,
            $userId
        );

        $unitIds =
            collect($unitIds)
            ->map(fn($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        $topicIds =
            collect($topicIds)
            ->map(fn($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        $objectiveIds =
            collect($objectiveIds)
            ->map(fn($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        if (!count($unitIds)) {
            throw ValidationException::withMessages([
                'unit_ids' =>
                'At least one unit must be selected.',
            ]);
        }

        if (!count($topicIds)) {
            throw ValidationException::withMessages([
                'topic_ids' =>
                'At least one topic must be selected.',
            ]);
        }

        $units = Unit::query()
            ->with('gradeSubject')
            ->whereIn('id', $unitIds)
            ->get();

        $topics = Topic::query()
            ->with([
                'unit',
                'gradeSubject',
            ])
            ->whereIn('id', $topicIds)
            ->get();

        $objectives =
            count($objectiveIds)
            ? LearningObjective::query()
            ->with(
                'topic.gradeSubject'
            )
            ->whereIn(
                'id',
                $objectiveIds
            )
            ->get()
            : collect();

        $this->ensureCompleteIds(
            $unitIds,
            $units
                ->pluck('id')
                ->all(),
            'unit_ids'
        );

        $this->ensureCompleteIds(
            $topicIds,
            $topics
                ->pluck('id')
                ->all(),
            'topic_ids'
        );

        if (count($objectiveIds)) {
            $this->ensureCompleteIds(
                $objectiveIds,
                $objectives
                    ->pluck('id')
                    ->all(),
                'learning_objective_ids'
            );
        }

        $this->ensureCurriculumAccess(
            $units,
            $topics,
            $objectives,
            $userId
        );

        /*
         * One assessment = one Grade Subject / Teaching Area.
         */
        $gradeSubjectIds =
            $units
            ->map(
                fn($unit) =>
                $unit
                    ->gradeSubject
                    ?->id
            )
            ->filter()
            ->map(
                fn($id) =>
                (int) $id
            )
            ->unique()
            ->values();

        if (
            $gradeSubjectIds->count() !==
            1
        ) {
            throw ValidationException::withMessages([
                'unit_ids' =>
                'All selected units must belong to the same teaching area / grade subject.',
            ]);
        }

        $gradeSubjectId =
            (int) $gradeSubjectIds->first();

        /*
         * Topics must belong to selected units.
         */
        $unitIdSet =
            array_fill_keys(
                array_map(
                    'intval',
                    $unitIds
                ),
                true
            );

        foreach ($topics as $topic) {
            if (
                !$topic->unit_id ||
                !isset(
                    $unitIdSet[(int) $topic->unit_id]
                )
            ) {
                throw ValidationException::withMessages([
                    'topic_ids' =>
                    "Topic {$topic->id} must belong to one of the selected units.",
                ]);
            }

            if (
                !$topic->grade_subject_id ||
                (int) $topic->grade_subject_id !==
                $gradeSubjectId
            ) {
                throw ValidationException::withMessages([
                    'topic_ids' =>
                    "Topic {$topic->id} does not belong to the selected teaching area.",
                ]);
            }
        }

        /*
         * Objectives are optional.
         *
         * When supplied, each objective must belong to one
         * of the selected topics.
         */
        if (count($objectiveIds)) {
            $topicIdSet =
                array_fill_keys(
                    array_map(
                        'intval',
                        $topicIds
                    ),
                    true
                );

            foreach ($objectives as $objective) {
                if (
                    !$objective->topic_id ||
                    !isset(
                        $topicIdSet[(int) $objective->topic_id]
                    )
                ) {
                    throw ValidationException::withMessages([
                        'learning_objective_ids' =>
                        "Learning objective {$objective->id} must belong to one of the selected topics.",
                    ]);
                }

                $objectiveGradeSubjectId =
                    $objective
                    ->topic
                    ?->grade_subject_id;

                if (
                    !$objectiveGradeSubjectId ||
                    (int) $objectiveGradeSubjectId !==
                    $gradeSubjectId
                ) {
                    throw ValidationException::withMessages([
                        'learning_objective_ids' =>
                        "Learning objective {$objective->id} does not belong to the selected teaching area.",
                    ]);
                }
            }
        }

        DB::transaction(
            function () use (
                $assessment,
                $unitIds,
                $topicIds,
                $objectiveIds
            ) {
                $assessment
                    ->units()
                    ->sync($unitIds);

                $assessment
                    ->topics()
                    ->sync($topicIds);

                $assessment
                    ->learningObjectives()
                    ->sync($objectiveIds);
            }
        );

        return $this->getForBuilder(
            $assessment->fresh()
        );
    }

    public function questionPool(
        int $userId,
        array $filters
    ) {
        $uniqueQuestions = $this->poolCandidates($userId, $filters);

        // Deduplicate only after all access and filter constraints have been applied.
        $perPage = max(1, min((int) ($filters['per_page'] ?? 25), 100));

        $page = max(1, (int) request()->input('page', 1));
        $total = $uniqueQuestions->count();
        $items = $uniqueQuestions->slice(($page - 1) * $perPage, $perPage)->values();

        return new LengthAwarePaginator(
            $items,
            $total,
            $perPage,
            $page,
            [
                'path' => request()->url(),
                'query' => request()->query(),
            ]
        );
    }

    /**
     * Every eligible question for the given filters (deduplicated, unpaged).
     * Shared by the paged pool and the plan-driven suggestion.
     */
    public function poolCandidates(
        int $userId,
        array $filters
    ): \Illuminate\Support\Collection {
        $user = auth()->user();

        $query = Question::query()
            ->assessmentEligible()
            ->whereNull('parent_question_id')
            ->where(function (Builder $q) use (
                $userId,
                $user
            ) {
                $q->whereHas('topic.gradeSubject',function (
                        Builder $gradeSubject
                    ) use ($userId, $user) {
                        $gradeSubject->where('school_id', $user->school_id);

                        if ($user->role !== 'admin') {
                            $gradeSubject->where('teacher_id', $userId);
                        }
                    }
                );
                if ($user->role !== 'admin') {
                    $q->orWhere(function (Builder $createdQuestion) use (
                        $userId,
                        $user
                    ) {
                        $createdQuestion
                            ->where('created_by', $userId)
                            ->whereHas('topic.gradeSubject', function (
                                    Builder $gradeSubject
                                ) use ($user) {
                                    $gradeSubject->where('school_id', $user->school_id);
                                }
                            );
                    });
                }
            })

            ->with([
                'topic.unit',
                'topic.gradeSubject.gradeLevel',
                'topic.gradeSubject.subject',
                'learningObjective',
                'subQuestions.learningObjective',
            ]);

        if (!empty($filters['unit_ids'])) {
            $unitIds = collect($filters['unit_ids'])
                ->map(fn($id) => (int) $id)
                ->unique()
                ->values()
                ->all();

            $query->whereHas('topic',function (Builder $q) use ($unitIds) {
                    $q->whereIn('unit_id',$unitIds);
                }
            );
        }

        if (!empty($filters['topic_ids'])) {
            $topicIds = collect($filters['topic_ids'])
                ->map(fn($id) => (int) $id)
                ->unique()
                ->values()
                ->all();

            $query->whereIn('topic_id', $topicIds);
        }

        $objectiveFilter = $filters['objective_filter']?? 'all';
        $specificObjectiveId =$filters['learning_objective_id']?? null;

        // A question belongs to an objective when it, or any of its sub-questions,
        // is tagged with it, so one question can serve several objectives.
        $coversObjectives = fn (array $ids) => function (Builder $q) use ($ids) {
            $q->whereIn('learning_objective_id', $ids)
                ->orWhereHas('subQuestions', fn (Builder $s) => $s->whereIn('learning_objective_id', $ids));
        };

        if ($specificObjectiveId !== null && $specificObjectiveId !== '') {
            $query->where($coversObjectives([(int) $specificObjectiveId]));
        } elseif (!empty($filters['learning_objective_ids'])) {
            // The assessment's chosen objectives. Questions not tagged to any
            // objective stay visible (inside the selected topics) so they can
            // still be picked; those tagged only to other objectives do not.
            $ids = collect($filters['learning_objective_ids'])->map(fn ($id) => (int) $id)->unique()->values()->all();
            $query->where(function (Builder $q) use ($ids, $coversObjectives) {
                $q->where($coversObjectives($ids))
                    ->orWhere(function (Builder $u) {
                        $u->whereNull('learning_objective_id')
                            ->whereDoesntHave('subQuestions', fn (Builder $s) => $s->whereNotNull('learning_objective_id'));
                    });
            });
        } elseif (
            $objectiveFilter === 'none'
        ) {
            $query->whereNull('learning_objective_id');
        } elseif ($objectiveFilter === 'assigned') {
            $query->whereNotNull('learning_objective_id');
        }

        if (!empty($filters['question_type'])) {
            $query->where('question_type',$filters['question_type']);
        }

        if (!empty($filters['difficulty_level'])) {
            $query->where('difficulty_level',$filters['difficulty_level']);
        }

        if (!empty($filters['source'])) {
            $query->where('source', $filters['source']);
        }

        if (!empty($filters['search'])) {
            $search = trim($filters['search']);
            $query->where(function (Builder $q) use ($search) {
                    $q->where('question_text', 'like', "%{$search}%")
                        ->orWhere('question', 'like', "%{$search}%");
                }
            );
        }

        if (isset($filters['min_marks'])) {
            $query->where('marks', '>=', $filters['min_marks']);
        }

        if (isset($filters['max_marks'])) {
            $query->where('marks', '<=', $filters['max_marks']);
        }

        $questions = $query
            ->orderBy('topic_id')
            ->orderByRaw('learning_objective_id IS NULL DESC')
            ->orderBy('learning_objective_id')
            ->orderBy('id')
            ->get();

        return $questions
            ->unique(function (Question $question) {
                return $question->question_fingerprint
                    ?: 'legacy-' . $question->id;
            })
            ->values();
    }

    /**
     * Choose questions that satisfy the assessment's question plan.
     *
     * Nothing is saved. The plan is two sets of totals (thinking skills and,
     * optionally, question types) that must both add up to the same number, so
     * choosing is a small flow problem: the most questions that meet both sets
     * of totals at once. Questions already in the assessment count towards the
     * plan, so this only fills what is left. Within each slot it spreads the
     * picks over the selected objectives (least covered first) and prefers
     * questions this teacher has used least.
     *
     * Returns the questions to add plus a report of what could not be met.
     */
    public function suggestForPlan(
        Assessment $assessment,
        int $userId,
        ?int $seed = null
    ): array {
        $this->ensureDraftOwner($assessment, $userId);

        $blueprint = $assessment->question_blueprint;
        $total = (int) ($blueprint['total_questions'] ?? 0);

        if (!is_array($blueprint) || $total < 1) {
            throw ValidationException::withMessages([
                'question_blueprint' => 'Set the question plan before filling it.',
            ]);
        }

        $levels = ['remembering', 'understanding', 'applying', 'analyzing', 'evaluating', 'creating'];
        $typeKeys = ['mcq', 'true_false', 'matching', 'short_answer', 'open_ended'];

        $bloomPlan = ($blueprint['mode'] ?? '') === 'blueprint'
            ? array_filter(array_map('intval', $blueprint['bloom_distribution'] ?? []), fn ($n) => $n > 0)
            : [];
        $typePlan = array_filter(array_map('intval', $blueprint['type_distribution'] ?? []), fn ($n) => $n > 0);

        $useBloom = !empty($bloomPlan);
        $useType = !empty($typePlan);
        $bloomDemand = $useBloom ? $bloomPlan : ['any' => $total];
        $typeDemand = $useType ? $typePlan : ['any' => $total];

        $bloomOf = fn (Question $q) => $useBloom ? ($q->difficulty_level ?: 'understanding') : 'any';
        $typeOf = fn (Question $q) => $useType ? $q->question_type : 'any';

        // What the assessment already holds.
        $selected = $assessment->assessmentQuestions()->with('question.subQuestions')->get()
            ->pluck('question')->filter()->values();
        $selectedIds = $selected->pluck('id')->map(fn ($id) => (int) $id)->all();

        $scopeObjectiveIds = $assessment->learningObjectives()->pluck('learning_objectives.id')
            ->map(fn ($id) => (int) $id)->all();

        $covered = function (Question $q) use ($scopeObjectiveIds): array {
            return collect([$q->learning_objective_id])
                ->merge($q->relationLoaded('subQuestions') ? $q->subQuestions->pluck('learning_objective_id') : [])
                ->filter()->map(fn ($id) => (int) $id)->unique()
                ->filter(fn ($id) => !$scopeObjectiveIds || in_array($id, $scopeObjectiveIds, true))
                ->values()->all();
        };

        $haveBloom = [];
        $haveType = [];
        $objectiveCount = array_fill_keys($scopeObjectiveIds, 0);
        foreach ($selected as $q) {
            $haveBloom[$bloomOf($q)] = ($haveBloom[$bloomOf($q)] ?? 0) + 1;
            $haveType[$typeOf($q)] = ($haveType[$typeOf($q)] ?? 0) + 1;
            foreach ($covered($q) as $oid) {
                $objectiveCount[$oid] = ($objectiveCount[$oid] ?? 0) + 1;
            }
        }

        $needBloom = [];
        foreach ($bloomDemand as $key => $n) {
            $needBloom[$key] = max(0, (int) $n - ($haveBloom[$key] ?? 0));
        }
        $needType = [];
        foreach ($typeDemand as $key => $n) {
            $needType[$key] = max(0, (int) $n - ($haveType[$key] ?? 0));
        }
        $target = max(0, $total - count($selectedIds));

        // Candidates inside the assessment's scope, not already chosen.
        $filters = [
            'unit_ids' => $assessment->units()->pluck('units.id')->all(),
            'topic_ids' => $assessment->topics()->pluck('topics.id')->all(),
            'learning_objective_ids' => $scopeObjectiveIds,
        ];
        $pool = $this->poolCandidates($userId, $filters)
            ->reject(fn (Question $q) => in_array((int) $q->id, $selectedIds, true))
            ->values();

        $usage = DB::table('question_usages')
            ->join('assessments', 'assessments.id', '=', 'question_usages.assessment_id')
            ->where('assessments.creator_id', $userId)
            ->whereIn('question_usages.question_id', $pool->pluck('id'))
            ->groupBy('question_usages.question_id')
            ->selectRaw('question_usages.question_id as qid, count(*) as uses')
            ->get()
            ->pluck('uses', 'qid');

        // Candidates grouped by (thinking skill, type); ignore what the plan cannot use.
        $cells = [];
        $availableBloom = [];
        $availableType = [];
        foreach ($pool as $q) {
            $b = $bloomOf($q);
            $t = $typeOf($q);
            if (!array_key_exists($b, $needBloom) && !array_key_exists($b, $bloomDemand)) {
                continue;
            }
            if (!array_key_exists($t, $typeDemand)) {
                continue;
            }
            $cells[$b][$t][] = $q;
            $availableBloom[$b] = ($availableBloom[$b] ?? 0) + 1;
            $availableType[$t] = ($availableType[$t] ?? 0) + 1;
        }

        // Maximum number of questions meeting both sets of totals.
        $allocation = $this->planAllocation($needBloom, $needType, $cells, $target);

        if ($seed !== null) {
            mt_srand($seed);
        }

        $chosen = [];
        $remaining = $allocation;
        $guard = 0;
        while (array_sum(array_map('array_sum', $remaining)) > 0 && $guard++ < 5000) {
            foreach ($remaining as $b => $row) {
                foreach ($row as $t => $count) {
                    if ($count < 1 || empty($cells[$b][$t])) {
                        $remaining[$b][$t] = 0;
                        continue;
                    }

                    $bestKey = null;
                    $bestScore = null;
                    foreach ($cells[$b][$t] as $key => $q) {
                        $ids = $covered($q);
                        $coverage = $ids ? min(array_map(fn ($id) => $objectiveCount[$id] ?? 0, $ids)) : 1000000;
                        $score = [$coverage, (int) ($usage[$q->id] ?? 0), mt_rand()];
                        if ($bestScore === null || $score < $bestScore) {
                            $bestScore = $score;
                            $bestKey = $key;
                        }
                    }

                    $q = $cells[$b][$t][$bestKey];
                    unset($cells[$b][$t][$bestKey]);
                    foreach ($covered($q) as $oid) {
                        $objectiveCount[$oid] = ($objectiveCount[$oid] ?? 0) + 1;
                    }
                    $chosen[] = $q;
                    $remaining[$b][$t] = $count - 1;
                }
            }
        }

        $chosenBloom = [];
        $chosenType = [];
        foreach ($chosen as $q) {
            $chosenBloom[$bloomOf($q)] = ($chosenBloom[$bloomOf($q)] ?? 0) + 1;
            $chosenType[$typeOf($q)] = ($chosenType[$typeOf($q)] ?? 0) + 1;
        }

        $rows = function (array $demand, array $have, array $added, array $available) {
            $out = [];
            foreach ($demand as $key => $planned) {
                $already = $have[$key] ?? 0;
                $new = $added[$key] ?? 0;
                $out[] = [
                    'key' => $key,
                    'planned' => (int) $planned,
                    'already' => $already,
                    'added' => $new,
                    'missing' => max(0, (int) $planned - $already - $new),
                    'available' => (int) ($available[$key] ?? 0),
                ];
            }
            return $out;
        };

        $uncovered = collect($scopeObjectiveIds)
            ->filter(fn ($id) => ($objectiveCount[$id] ?? 0) === 0)
            ->values();
        $uncoveredNames = $uncovered->isEmpty()
            ? []
            : LearningObjective::whereIn('id', $uncovered->take(10))->get(['id', 'objective', 'code'])
                ->map(fn ($o) => ['id' => $o->id, 'objective' => $o->objective, 'code' => $o->code])->all();

        return [
            'questions' => collect($chosen)->values(),
            'report' => [
                'total_planned' => $total,
                'already_selected' => count($selectedIds),
                'added' => count($chosen),
                'missing' => max(0, $target - count($chosen)),
                'thinking_skills' => $useBloom ? $rows($bloomDemand, $haveBloom, $chosenBloom, $availableBloom) : [],
                'question_types' => $useType ? $rows($typeDemand, $haveType, $chosenType, $availableType) : [],
                'uncovered_objective_count' => $uncovered->count(),
                'uncovered_objectives' => $uncoveredNames,
            ],
        ];
    }

    /**
     * Largest allocation of questions to (thinking skill, type) slots so that
     * no skill or type exceeds what is still needed and no slot exceeds what
     * the bank has. Plain augmenting-path max-flow; the graph has a few dozen
     * nodes.
     *
     * @return array<string, array<string, int>> allocation[skill][type]
     */
    protected function planAllocation(array $needBloom, array $needType, array $cells, int $target): array
    {
        $bKeys = array_keys($needBloom);
        $tKeys = array_keys($needType);
        $nB = count($bKeys);
        $nT = count($tKeys);

        // Nodes: 0 source, 1..nB skills, nB+1..nB+nT types, last sink.
        $sink = $nB + $nT + 1;
        $cap = array_fill(0, $sink + 1, array_fill(0, $sink + 1, 0));

        $flowCap = $target;
        foreach ($bKeys as $i => $b) {
            $cap[0][$i + 1] = min($needBloom[$b], $flowCap);
            foreach ($tKeys as $j => $t) {
                $cap[$i + 1][$nB + 1 + $j] = count($cells[$b][$t] ?? []);
            }
        }
        foreach ($tKeys as $j => $t) {
            $cap[$nB + 1 + $j][$sink] = min($needType[$t], $flowCap);
        }

        $original = $cap;
        $sent = 0;
        while ($sent < $target) {
            $parent = array_fill(0, $sink + 1, -1);
            $parent[0] = 0;
            $queue = [0];
            while ($queue && $parent[$sink] === -1) {
                $u = array_shift($queue);
                for ($v = 0; $v <= $sink; $v++) {
                    if ($parent[$v] === -1 && $cap[$u][$v] > 0) {
                        $parent[$v] = $u;
                        $queue[] = $v;
                    }
                }
            }
            if ($parent[$sink] === -1) {
                break;
            }
            $push = PHP_INT_MAX;
            for ($v = $sink; $v !== 0; $v = $parent[$v]) {
                $push = min($push, $cap[$parent[$v]][$v]);
            }
            $push = min($push, $target - $sent);
            for ($v = $sink; $v !== 0; $v = $parent[$v]) {
                $cap[$parent[$v]][$v] -= $push;
                $cap[$v][$parent[$v]] += $push;
            }
            $sent += $push;
        }

        $allocation = [];
        foreach ($bKeys as $i => $b) {
            foreach ($tKeys as $j => $t) {
                $u = $i + 1;
                $v = $nB + 1 + $j;
                $allocation[$b][$t] = max(0, $original[$u][$v] - $cap[$u][$v]);
            }
        }

        return $allocation;
    }

    public function addQuestions(
        Assessment $assessment,
        int $userId,
        array $questionIds
    ): Assessment {
        $this->ensureDraftOwner($assessment, $userId);

        $questionIds = collect($questionIds)
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        $questions = Question::query()
            ->assessmentEligible()
            ->whereNull('parent_question_id')
            ->whereIn('id', $questionIds)
            ->get();

        $this->ensureCompleteIds(
            $questionIds,
            $questions
                ->pluck('id')
                ->all(),
            'question_ids'
        );

        $topicIds = $assessment->topics()
            ->pluck('topics.id')
            ->map(fn($id) => (int) $id)
            ->all();

        $objectiveIds = $assessment
            ->learningObjectives()
            ->pluck('learning_objectives.id')
            ->map(fn($id) => (int) $id)
            ->all();

        $fingerprintsInRequest = [];
        foreach ($questions as $question) {
            $fingerprint = $question->question_fingerprint
                ?: Question::buildQuestionFingerprint(
                    $question->topic_id,
                    $question->learning_objective_id,
                    $question->question_type,
                    $question->question
                );

            if (isset($fingerprintsInRequest[$fingerprint])) {
                throw ValidationException::withMessages([
                    'question_ids' => "Questions {$fingerprintsInRequest[$fingerprint]} and {$question->id} are duplicates. Only one can be added.",
                ]);
            }

            $fingerprintsInRequest[$fingerprint] = $question->id;
        }

        $existingAssessmentQuestions = $assessment->assessmentQuestions()
            ->with('question:id,topic_id,learning_objective_id,question_type,question,question_fingerprint')
            ->get();

        $existingQuestionIds = $existingAssessmentQuestions
            ->pluck('question_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $existingFingerprints = [];
        foreach ($existingAssessmentQuestions as $pivot) {
            $existingQuestion = $pivot->question;
            if (!$existingQuestion) {
                continue;
            }

            $fingerprint = $existingQuestion->question_fingerprint
                ?: Question::buildQuestionFingerprint(
                    $existingQuestion->topic_id,
                    $existingQuestion->learning_objective_id,
                    $existingQuestion->question_type,
                    $existingQuestion->question
                );

            $existingFingerprints[$fingerprint] = $existingQuestion->id;
        }

        foreach ($questions as $question) {
            if (in_array((int) $question->id, $existingQuestionIds, true)) {
                continue;
            }

            $fingerprint = $question->question_fingerprint
                ?: Question::buildQuestionFingerprint(
                    $question->topic_id,
                    $question->learning_objective_id,
                    $question->question_type,
                    $question->question
                );

            if (isset($existingFingerprints[$fingerprint])) {
                throw ValidationException::withMessages([
                    'question_ids' => "Question {$question->id} duplicates question {$existingFingerprints[$fingerprint]} already in this assessment.",
                ]);
            }
        }

        foreach (
            $questions as $question
        ) {
            if (!in_array((int) $question->topic_id, $topicIds, true)) {
                throw ValidationException::withMessages([
                    'question_ids' =>
                    "Question {$question->id} is outside the selected assessment topics.",
                ]);
            }

            $question->loadMissing('subQuestions:id,parent_question_id,learning_objective_id');
            $covered = collect([$question->learning_objective_id])
                ->merge($question->subQuestions->pluck('learning_objective_id'))
                ->filter()
                ->map(fn ($id) => (int) $id);

            if ($covered->isNotEmpty() && $covered->intersect($objectiveIds)->isEmpty()) {
                throw ValidationException::withMessages([
                    'question_ids' => "Question {$question->id} is linked to an objective not selected for this assessment.",
                ]);
            }
        }

        DB::transaction(
            function () use (
                $assessment,
                $questions
            ) {
                $nextOrder =
                    (
                        (int)
                        $assessment
                            ->assessmentQuestions()
                            ->max('order')
                    ) + 1;

                foreach (
                    $questions as $question
                ) {
                    if (
                        $assessment
                        ->assessmentQuestions()
                        ->where(
                            'question_id',
                            $question->id
                        )
                        ->exists()
                    ) {
                        continue;
                    }

                    $assessment
                        ->assessmentQuestions()
                        ->create([
                            'question_id' =>
                            $question->id,

                            'order' =>
                            $nextOrder++,
                        ]);
                }

                $assessment->update([
                    'question_count' =>
                    $assessment
                        ->assessmentQuestions()
                        ->count(),
                ]);

                $assessment->refresh();
            }
        );

        return $this->getForBuilder(
            $assessment->fresh()
        );
    }

    /**
     * Publish a completed assessment.
     *
     * Publishing is the author-side completion action for the modern
     * assessment builder. A published assessment is no longer editable
     * through the draft builder workflow.
     */
    public function publishAssessment(
        Assessment $assessment,
        int $userId
    ): Assessment {
        /*
         * Always start from fresh persisted state. This avoids publishing
         * against a stale Assessment instance or a previously loaded
         * relationship collection.
         */
        $assessment->refresh();

        $this->ensureDraftOwner(
            $assessment,
            $userId
        );

        /*
         * The authoritative source for selected questions is the
         * assessment_questions relationship, not Assessment.question_count.
         *
         * First count normal records whose related Question still exists.
         */
        $questionRelation = $assessment->assessmentQuestions();

        $questionCount = $questionRelation
            ->whereHas('question')
            ->count();

        /*
         * If the relationship has a global scope (for example SoftDeletes),
         * also check the underlying records without global scopes. This lets
         * us distinguish "no questions" from "questions hidden by a model
         * scope" instead of incorrectly rejecting a valid assessment.
         */
        if ($questionCount < 1) {
            $unscopedQuestionCount = $assessment
                ->assessmentQuestions()
                ->withoutGlobalScopes()
                ->whereHas('question')
                ->count();

            if ($unscopedQuestionCount > 0) {
                $questionCount = $unscopedQuestionCount;
            }
        }

        if ($questionCount < 1) {
            /*
             * Do not use question_count as a substitute for actual
             * assessment-question records. question_count is a cached
             * summary and may be stale.
             */
            throw ValidationException::withMessages([
                'questions' =>
                'The assessment has no persisted assessment-question records. Please return to Question Selection, confirm the selected questions are saved, and try publishing again.',
            ]);
        }

        $unitCount = $assessment->units()->count();
        $topicCount = $assessment->topics()->count();

        if ($unitCount < 1 || $topicCount < 1) {
            throw ValidationException::withMessages([
                'scope' =>
                'The assessment must have at least one unit and one topic selected before it can be published.',
            ]);
        }

        $blueprint = $assessment->question_blueprint;

        if (!is_array($blueprint) || empty($blueprint['mode'])) {
            throw ValidationException::withMessages([
                'question_blueprint' =>
                'The assessment blueprint must be configured before it can be published.',
            ]);
        }

        /*
         * Re-check the persisted question records inside the transaction
         * immediately before changing the assessment status.
         */
        DB::transaction(function () use ($assessment) {
            $persistedQuestionCount = $assessment
                ->assessmentQuestions()
                ->whereHas('question')
                ->count();

            if ($persistedQuestionCount < 1) {
                $persistedQuestionCount = $assessment
                    ->assessmentQuestions()
                    ->withoutGlobalScopes()
                    ->whereHas('question')
                    ->count();
            }

            if ($persistedQuestionCount < 1) {
                throw ValidationException::withMessages([
                    'questions' =>
                    'The assessment questions could not be confirmed while publishing. Please return to Question Selection and save the questions again.',
                ]);
            }

            $assessment->update([
                'status' => 'published',
                'question_count' => $persistedQuestionCount,
            ]);
        });

        return $this->getForBuilder(
            $assessment->fresh()
        );
    }

    /**
     * Remove question.
     */
    public function removeQuestion(
        Assessment $assessment,
        int $userId,
        int $questionId
    ): Assessment {
        $this->ensureDraftOwner(
            $assessment,
            $userId
        );

        $assessment
            ->assessmentQuestions()
            ->where(
                'question_id',
                $questionId
            )
            ->delete();

        $this->renumberQuestions(
            $assessment
        );

        return $this->getForBuilder(
            $assessment->fresh()
        );
    }

    /**
     * Reorder questions.
     */
    public function reorderQuestions(
        Assessment $assessment,
        int $userId,
        array $questionIds
    ): Assessment {
        $this->ensureDraftOwner(
            $assessment,
            $userId
        );

        $currentIds =
            $assessment
            ->assessmentQuestions()
            ->pluck('question_id')
            ->sort()
            ->values()
            ->all();

        $newIds =
            collect($questionIds)
            ->map(
                fn($id) =>
                (int) $id
            )
            ->sort()
            ->values()
            ->all();

        if (
            $currentIds !==
            $newIds
        ) {
            throw ValidationException::withMessages([
                'question_ids' =>
                'The supplied question order must contain exactly the questions currently in the assessment.',
            ]);
        }

        DB::transaction(
            function () use (
                $assessment,
                $questionIds
            ) {
                foreach (
                    $questionIds as
                    $index => $questionId
                ) {
                    $assessment
                        ->assessmentQuestions()
                        ->where(
                            'question_id',
                            $questionId
                        )
                        ->update([
                            'order' =>
                            $index + 1,
                        ]);
                }
            }
        );

        return $this->getForBuilder(
            $assessment->fresh()
        );
    }

    /**
     * Ensure assessment is editable by its creator.
     */
    protected function ensureDraftOwner(
        Assessment $assessment,
        int $userId
    ): void {
        if (
            (int) $assessment->creator_id !==
            $userId ||
            $assessment->status !==
            'draft'
        ) {
            throw ValidationException::withMessages([
                'assessment' =>
                'Only the teacher who owns a draft assessment can modify it.',
            ]);
        }
    }

    /**
     * Ensure requested IDs were all found.
     */
    protected function ensureCompleteIds(
        array $requested,
        array $found,
        string $field
    ): void {
        $requested =
            collect($requested)
            ->map(
                fn($id) =>
                (int) $id
            )
            ->unique()
            ->sort()
            ->values();

        $found =
            collect($found)
            ->map(
                fn($id) =>
                (int) $id
            )
            ->unique()
            ->sort()
            ->values();

        if (
            $requested->all() !==
            $found->all()
        ) {
            throw ValidationException::withMessages([
                $field =>
                'One or more selected records could not be found.',
            ]);
        }
    }

    /**
     * Verify curriculum access.
     */
    protected function ensureCurriculumAccess(
        $units,
        $topics,
        $objectives,
        int $userId
    ): void {
        $user =
            auth()->user();

        $schoolId =
            $user?->school_id;

        foreach (
            $units as $unit
        ) {
            $area =
                $unit->gradeSubject;

            if (
                !$area ||
                (int) $area->school_id !==
                (int) $schoolId ||
                (
                    $user->role !==
                    'admin' &&
                    (int) $area->teacher_id !==
                    $userId
                )
            ) {
                throw ValidationException::withMessages([
                    'unit_ids' =>
                    'One or more selected units are not available to you.',
                ]);
            }
        }

        foreach (
            $topics as $topic
        ) {
            $area =
                $topic->gradeSubject;

            if (
                !$area ||
                (int) $area->school_id !==
                (int) $schoolId ||
                (
                    $user->role !==
                    'admin' &&
                    (int) $area->teacher_id !==
                    $userId
                )
            ) {
                throw ValidationException::withMessages([
                    'topic_ids' =>
                    'One or more selected topics are not available to you.',
                ]);
            }
        }

        foreach (
            $objectives as $objective
        ) {
            $area =
                $objective
                ->topic
                ?->gradeSubject;

            if (
                !$area ||
                (int) $area->school_id !==
                (int) $schoolId ||
                (
                    $user->role !==
                    'admin' &&
                    (int) $area->teacher_id !==
                    $userId
                )
            ) {
                throw ValidationException::withMessages([
                    'learning_objective_ids' =>
                    'One or more selected learning objectives are not available to you.',
                ]);
            }
        }
    }

    /**
     * Renumber assessment questions.
     */
    protected function renumberQuestions(
        Assessment $assessment
    ): void {
        DB::transaction(
            function () use (
                $assessment
            ) {
                $questions =
                    $assessment
                    ->assessmentQuestions()
                    ->orderBy('order')
                    ->orderBy('id')
                    ->get();

                foreach (
                    $questions as
                    $index => $pivot
                ) {
                    $pivot->update([
                        'order' =>
                        $index + 1,
                    ]);
                }

                $assessment->update([
                    'question_count' =>
                    $questions->count(),
                ]);
            }
        );
    }
}