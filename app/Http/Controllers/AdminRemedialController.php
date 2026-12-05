<?php

namespace App\Http\Controllers;

use App\Services\RemedialSupportService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Remedial support list for the school administrator: who may need it, why,
 * and the decision taken (approve, dismiss, mark complete) with a note.
 */
class AdminRemedialController extends Controller
{
    public function __construct(protected RemedialSupportService $remedial)
    {
    }

    public function index(Request $request)
    {
        $admin = $this->admin($request);

        return response()->json($this->report($request, $admin));
    }

    public function decide(Request $request, int $student, int $group)
    {
        $admin = $this->admin($request);

        $data = $request->validate([
            'status' => ['required', 'in:approved,dismissed,completed,reopen'],
            'note' => ['nullable', 'string', 'max:1000'],
            'days' => ['nullable', 'integer'],
            'pass_mark' => ['nullable', 'integer'],
        ]);

        $report = $this->report($request, $admin);
        $row = collect($report['rows'])->first(
            fn ($r) => $r['student_id'] === $student && $r['group_id'] === $group
        );

        abort_unless($row, 422, 'This student is not on the support list for that class.');

        if ($data['status'] === 'reopen') {
            DB::table('remedial_referrals')
                ->where('school_id', $admin->school_id)
                ->where('student_id', $student)
                ->where('group_id', $group)
                ->delete();
        } else {
            $existing = DB::table('remedial_referrals')
                ->where('student_id', $student)->where('group_id', $group)->first();

            DB::table('remedial_referrals')->updateOrInsert(
                ['student_id' => $student, 'group_id' => $group],
                [
                    'school_id' => $admin->school_id,
                    'status' => $data['status'],
                    'note' => $data['note'] ?? null,
                    // Keep the first baseline so "did it help" stays honest.
                    'baseline_average' => $existing->baseline_average ?? $row['average'],
                    'decided_by' => $admin->id,
                    'decided_at' => now(),
                    'updated_at' => now(),
                    'created_at' => $existing->created_at ?? now(),
                ]
            );
        }

        return response()->json($this->report($request, $admin));
    }

    public function export(Request $request): StreamedResponse
    {
        $admin = $this->admin($request);
        $report = $this->report($request, $admin);

        $levels = ['remedial' => 'Remedial recommended', 'monitor' => 'Monitor', 'none' => 'Decided earlier'];

        return response()->streamDownload(function () use ($report, $levels) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Rule', $report['rules']['text']]);
            fputcsv($out, []);
            fputcsv($out, ['Student', 'Class', 'Subject', 'Teacher', 'Level', 'Average %', 'Marked results',
                'Overdue not handed in', 'Tutor goals not secured', 'Last active', 'Warning signs',
                'Decision', 'Note', 'Average when decided %', 'Change since decision']);

            foreach ($report['rows'] as $r) {
                fputcsv($out, [
                    $r['name'], $r['class'], $r['subject'], $r['teacher'],
                    $levels[$r['level']] ?? $r['level'],
                    $r['average'], $r['results'], $r['overdue'], $r['struggling_goals'], $r['last_active'],
                    implode('; ', array_column($r['signals'], 'text')),
                    $r['decision']['status'] ?? 'Awaiting decision',
                    $r['decision']['note'] ?? '',
                    $r['decision']['baseline_average'] ?? '',
                    $r['decision']['change'] ?? '',
                ]);
            }
            fclose($out);
        }, 'revisionhub-remedial-support-' . now()->format('Y-m-d') . '.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    private function report(Request $request, $admin): array
    {
        return $this->remedial->forSchool(
            (int) $admin->school_id,
            (int) $request->input('days', 90),
            (int) $request->input('pass_mark', 50)
        );
    }

    private function admin(Request $request)
    {
        $admin = $request->user();

        abort_unless($admin && $admin->role === 'admin', 403, 'Administrator access is required.');
        abort_unless(
            ($admin->admin_scope ?? null) === 'school' && $admin->school_id,
            403,
            'The remedial list is available to school administrators.'
        );

        return $admin;
    }
}
