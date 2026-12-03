<?php

namespace App\Http\Controllers;

use App\Models\Assessment;
use App\Models\GradeSubject;
use App\Models\LearningObjective;
use App\Models\Question;
use App\Models\Unit;
use App\Services\ModernAssessmentBuilderService;
use Illuminate\Http\Request;

class ModernAssessmentBuilderController extends Controller
{
    public function __construct(
        private ModernAssessmentBuilderService $service
    ) {
    }
    public function store(Request $request)
    {
        $validated = $request->validate([
            'title' => [
                'required',
                'string',
                'max:255',
            ],

            'type' => [
                'nullable',
                'in:quiz,exam,homework,practice',
            ],

            'delivery_mode' => [
                'nullable',
                'in:online,offline',
            ],

            'is_timed' => [
                'nullable',
                'boolean',
            ],

            'time_limit' => [
                'nullable',
                'integer',
                'min:1',
            ],

            'instructions' => [
                'nullable',
                'string',
            ],
            'shuffle_questions' => ['sometimes', 'boolean'],
            'shuffle_options' => ['sometimes', 'boolean'],
        ]);

        $assessment = $this->service->createDraft(
            $request->user()->id,
            $validated
        );

        return response()->json([
            'message' =>
                'Assessment draft created successfully.',

            'data' =>
                $this->service->getForBuilder(
                    $assessment
                ),
        ], 201);
    }

    public function show(
        Assessment $assessment,
        Request $request
    ) {
        abort_unless(
            (int) $assessment->creator_id ===
                (int) $request->user()->id,
            403
        );

        return response()->json([
            'data' => $this->service->getForBuilder($assessment),
        ]);
    }
    public function update(
        Assessment $assessment,
        Request $request
    ) {
        $validated = $request->validate([
            'title' => [
                'required',
                'string',
                'max:255',
            ],

            'type' => [
                'nullable',
                'in:quiz,exam,homework,practice',
            ],

            'delivery_mode' => [
                'nullable',
                'in:online,offline',
            ],

            'is_timed' => [
                'nullable',
                'boolean',
            ],

            'time_limit' => [
                'nullable',
                'integer',
                'min:1',
            ],

            'instructions' => [
                'nullable',
                'string',
            ],
            'shuffle_questions' => ['sometimes', 'boolean'],
            'shuffle_options' => ['sometimes', 'boolean'],
        ]);

        $assessment = $this->service->updateAssessment(
            $assessment,
            $request->user()->id,
            $validated
        );

        return response()->json([
            'message' =>
                'Assessment updated successfully.',

            'data' => $assessment,
        ]);
    }

    public function updateScope(
        Assessment $assessment,
        Request $request
    ) {
        $validated = $request->validate([
            'unit_ids' => [
                'required',
                'array',
                'min:1',
            ],

            'unit_ids.*' => [
                'integer',
                'distinct',
                'exists:units,id',
            ],

            'topic_ids' => [
                'required',
                'array',
                'min:1',
            ],

            'topic_ids.*' => [
                'integer',
                'distinct',
                'exists:topics,id',
            ],

            'learning_objective_ids' => [
                'nullable',
                'array',
            ],

            'learning_objective_ids.*' => [
                'integer',
                'distinct',
                'exists:learning_objectives,id',
            ],
        ]);

        $assessment = $this->service->setScope(
            $assessment,
            $request->user()->id,
            $validated['unit_ids'],
            $validated['topic_ids'],
            $validated['learning_objective_ids'] ?? []
        );

        return response()->json([
            'message' =>
                'Assessment curriculum scope updated successfully.',

            'data' => $assessment,
        ]);
    }

    public function updateBlueprint(
        Assessment $assessment,
        Request $request
    ) {
        $validated = $request->validate([
            'mode' => [
                'required',
                'in:manual,blueprint',
            ],

            'total_questions' => [
                'required',
                'integer',
                'min:1',
            ],

            'bloom_distribution' => [
                'nullable',
                'array',
            ],

            'bloom_distribution.remembering' => [
                'nullable',
                'integer',
                'min:0',
            ],

            'bloom_distribution.understanding' => [
                'nullable',
                'integer',
                'min:0',
            ],

            'bloom_distribution.applying' => [
                'nullable',
                'integer',
                'min:0',
            ],

            'bloom_distribution.analyzing' => [
                'nullable',
                'integer',
                'min:0',
            ],

            'bloom_distribution.evaluating' => [
                'nullable',
                'integer',
                'min:0',
            ],

            'bloom_distribution.creating' => [
                'nullable',
                'integer',
                'min:0',
            ],

            'type_distribution' => [
                'nullable',
                'array',
            ],

            'type_distribution.mcq' => [
                'nullable',
                'integer',
                'min:0',
            ],

            'type_distribution.true_false' => [
                'nullable',
                'integer',
                'min:0',
            ],

            'type_distribution.matching' => [
                'nullable',
                'integer',
                'min:0',
            ],

            'type_distribution.short_answer' => [
                'nullable',
                'integer',
                'min:0',
            ],

            'type_distribution.open_ended' => [
                'nullable',
                'integer',
                'min:0',
            ],
        ]);

        $assessment = $this->service->updateBlueprint(
            $assessment,
            $request->user()->id,
            $validated
        );

        return response()->json([
            'message' =>
                'Assessment blueprint updated successfully.',

            'data' => $assessment,
        ]);
    }

    /**
     * Publish a completed assessment from the teacher builder.
     */
    public function publish(
        Assessment $assessment,
        Request $request
    ) {
        $assessment = $this->service->publishAssessment(
            $assessment,
            $request->user()->id
        );

        return response()->json([
            'message' =>
                'Assessment published successfully.',

            'data' =>
                $assessment,
        ]);
    }

    /**
     * The whole curriculum of one teaching area in a single request:
     * units, each with its topics, each with its learning objectives.
     *
     * The scope picker used to fetch topics once per unit and objectives once
     * per topic (dozens of requests) and could not show what a unit holds.
     * Access matches the single-level endpoints: an admin of the school, or the
     * teacher the teaching area is assigned to.
     */
    public function curriculumTree(Request $request)
    {
        $validated = $request->validate([
            'grade_subject_id' => ['required', 'integer', 'exists:grade_subjects,id'],
        ]);

        $user = $request->user();
        $gradeSubject = GradeSubject::findOrFail($validated['grade_subject_id']);

        abort_unless($user->school_id && (int) $gradeSubject->school_id === (int) $user->school_id, 403, 'Unauthorized.');
        abort_unless(
            $user->role === 'admin'
                || ($gradeSubject->teacher_id !== null && (int) $gradeSubject->teacher_id === (int) $user->id),
            403,
            'Unauthorized.'
        );

        $units = Unit::query()
            ->where('grade_subject_id', $gradeSubject->id)
            ->where('status', '!=', 'inactive')
            ->with(['topics' => function ($query) {
                $query->where('status', 'active')
                    ->where(function ($q) {
                        $q->where('topic_name', '!=', 'Imported Questions')
                            ->orWhereNotNull('created_by');
                    })
                    ->withCount(['questions' => fn ($q) => $q->whereNull('parent_question_id')])
                    ->with(['learningObjectives' => fn ($q) => $q
                        ->where('status', '!=', 'archived')
                        ->orderBy('order')->orderBy('id')])
                    ->orderBy('order')->orderBy('id');
            }])
            ->orderBy('order')->orderBy('id')
            ->get();

        // Questions per objective, counting a multi-part question once for every
        // objective any of its parts covers.
        $objectiveIds = $units->flatMap(fn ($u) => $u->topics->flatMap(fn ($t) => $t->learningObjectives->pluck('id')))->all();
        $perObjective = [];
        if ($objectiveIds) {
            $rows = Question::query()
                ->whereIn('learning_objective_id', $objectiveIds)
                ->get(['id', 'parent_question_id', 'learning_objective_id']);
            foreach ($rows as $row) {
                $top = $row->parent_question_id ?: $row->id;
                $perObjective[$row->learning_objective_id][$top] = true;
            }
        }

        return response()->json([
            'data' => $units->map(fn ($unit) => [
                'id' => $unit->id,
                'name' => $unit->name,
                'description' => $unit->description,
                'topics' => $unit->topics->map(fn ($topic) => [
                    'id' => $topic->id,
                    'name' => $topic->topic_name,
                    'description' => $topic->description ?? null,
                    'question_count' => (int) $topic->questions_count,
                    'objectives' => $topic->learningObjectives->map(fn (LearningObjective $o) => [
                        'id' => $o->id,
                        'code' => $o->code,
                        'objective' => $o->objective,
                        'question_count' => isset($perObjective[$o->id]) ? count($perObjective[$o->id]) : 0,
                    ])->values(),
                ])->values(),
            ])->values(),
        ]);
    }

    /**
     * Questions that satisfy the question plan for this draft. Not saved:
     * the builder adds the ones the teacher accepts.
     */
    public function planSuggestions(Assessment $assessment, Request $request)
    {
        $validated = $request->validate([
            'seed' => ['nullable', 'integer'],
        ]);

        $result = $this->service->suggestForPlan(
            $assessment,
            $request->user()->id,
            $validated['seed'] ?? null
        );

        return response()->json([
            'questions' => $result['questions'],
            'report' => $result['report'],
        ]);
    }

    public function questionPool(Request $request)
    {
        $validated = $request->validate([
            'assessment_id' => [
                'nullable',
                'integer',
                'exists:assessments,id',
            ],

            'unit_ids' => [
                'nullable',
                'array',
            ],

            'unit_ids.*' => [
                'integer',
                'distinct',
                'exists:units,id',
            ],

            'topic_ids' => [
                'nullable',
                'array',
            ],

            'topic_ids.*' => [
                'integer',
                'distinct',
                'exists:topics,id',
            ],
            'learning_objective_ids' => [
                'nullable',
                'array',
            ],

            'learning_objective_ids.*' => [
                'integer',
                'distinct',
                'exists:learning_objectives,id',
            ],

            'objective_filter' => [
                'nullable',
                'in:all,assigned,none',
            ],

            'learning_objective_id' => [
                'nullable',
                'integer',
                'exists:learning_objectives,id',
            ],

            'question_type' => [
                'nullable',
                'in:mcq,true_false,short_answer,fill_blank,matching,parent,open_ended',
            ],

            'difficulty_level' => [
                'nullable',
                'in:remembering,understanding,applying,analyzing,evaluating,creating',
            ],

            'source' => [
                'nullable',
                'in:teacher,ai,import',
            ],

            'search' => [
                'nullable',
                'string',
                'max:255',
            ],

            'min_marks' => [
                'nullable',
                'numeric',
                'min:0',
            ],

            'max_marks' => [
                'nullable',
                'numeric',
                'min:0',
            ],

            'per_page' => [
                'nullable',
                'integer',
                'min:1',
                'max:100',
            ],
        ]);

        $questions = $this->service->questionPool(
            $request->user()->id,
            $validated
        );

        return response()->json($questions);
    }

    public function addQuestions(
        Assessment $assessment,
        Request $request
    ) {
        $validated = $request->validate([
            'question_ids' => [
                'required',
                'array',
                'min:1',
            ],

            'question_ids.*' => [
                'integer',
                'distinct',
                'exists:questions,id',
            ],
        ]);

        return response()->json([
            'message' =>
                'Questions added successfully.',

            'data' =>
                $this->service->addQuestions(
                    $assessment,
                    $request->user()->id,
                    $validated['question_ids']
                ),
        ]);
    }

    /**
     * Remove question from assessment.
     */
    public function removeQuestion(
        Assessment $assessment,
        int $question,
        Request $request
    ) {
        return response()->json([
            'message' =>
                'Question removed successfully.',

            'data' =>
                $this->service->removeQuestion(
                    $assessment,
                    $request->user()->id,
                    $question
                ),
        ]);
    }

    /**
     * Reorder assessment questions.
     */
    public function reorderQuestions(
        Assessment $assessment,
        Request $request
    ) {
        $validated = $request->validate([
            'question_ids' => [
                'required',
                'array',
                'min:1',
            ],

            'question_ids.*' => [
                'integer',
                'distinct',
            ],
        ]);

        return response()->json([
            'message' =>
                'Assessment question order updated successfully.',

            'data' =>
                $this->service->reorderQuestions(
                    $assessment,
                    $request->user()->id,
                    $validated['question_ids']
                ),
        ]);
    }
}