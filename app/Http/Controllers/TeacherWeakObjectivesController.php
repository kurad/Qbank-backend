<?php

namespace App\Http\Controllers;

use App\Services\WeakObjectivesService;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Weakest learning objectives across a subject teacher's own classes. */
class TeacherWeakObjectivesController extends Controller
{
    public function __construct(protected WeakObjectivesService $weak)
    {
    }

    public function index(Request $request)
    {
        return response()->json($this->report($request));
    }

    public function export(Request $request): StreamedResponse
    {
        $report = $this->report($request);
        $actions = ['reteach' => 'Re-teach to the class', 'small_group' => 'Small-group support'];

        return response()->streamDownload(function () use ($report, $actions) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Rule', $report['rules']['text']]);
            fputcsv($out, []);
            fputcsv($out, ['Unit', 'Topic', 'Code', 'Objective', 'Average %', 'Students weak', 'Students assessed',
                'Rated hard', 'Suggested action', 'Why', 'Students']);
            foreach ($report['objectives'] as $o) {
                fputcsv($out, [$o['unit'], $o['topic'], $o['code'], $o['objective'], $o['average'],
                    $o['students_weak'], $o['students_assessed'], $o['felt_hard'],
                    $actions[$o['action']] ?? $o['action'], implode('; ', $o['reasons']), implode('; ', $o['students'])]);
            }
            fclose($out);
        }, 'revisionhub-weak-objectives-' . now()->format('Y-m-d') . '.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    private function report(Request $request): array
    {
        $teacher = $request->user();
        abort_unless($teacher && in_array($teacher->role, ['teacher', 'admin'], true), 403);

        return $this->weak->forTeacher($teacher, $request->validate([
            'group_id' => ['nullable', 'integer'],
            'grade_subject_id' => ['nullable', 'integer'],
            'days' => ['nullable', 'integer'],
            'pass_mark' => ['nullable', 'integer'],
        ]));
    }
}
