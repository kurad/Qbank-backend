<?php

namespace App\Support;

use App\Models\StudentAnswer;

/**
 * Rubric for a writing (open-ended) question. The question's marks are the
 * sum of the criteria maxima, so a rubric-marked answer flows through the
 * normal review, Gradebook and publication logic as an ordinary mark.
 */
class WritingRubric
{
    /** @return array{criteria: array, min_words: int, max_words: ?int}|null */
    public static function clean($raw): ?array
    {
        if (is_string($raw)) {
            $raw = json_decode($raw, true);
        }
        if (!is_array($raw) || empty($raw['criteria']) || !is_array($raw['criteria'])) {
            return null;
        }

        $criteria = [];
        foreach (array_values($raw['criteria']) as $i => $c) {
            $label = trim((string) ($c['label'] ?? ''));
            $max = round((float) ($c['max'] ?? 0) * 2) / 2;
            if ($label === '' || $max < 0.5 || $max > 50 || count($criteria) >= 6) {
                continue;
            }
            $criteria[] = ['key' => 'c' . ($i + 1), 'label' => mb_substr($label, 0, 60), 'max' => $max];
        }
        if (!$criteria) {
            return null;
        }

        $min = max(0, min((int) ($raw['min_words'] ?? 0), 5000));
        $max = isset($raw['max_words']) && (int) $raw['max_words'] >= 10 ? min((int) $raw['max_words'], 10000) : null;

        return ['criteria' => $criteria, 'min_words' => $min, 'max_words' => $max];
    }

    public static function total(array $rubric): float
    {
        return (float) array_sum(array_column($rubric['criteria'], 'max'));
    }

    /**
     * Validate per-criterion scores for an answer. Returns [cleanScores, total],
     * or null when the question has no rubric. Aborts with 422 on bad scores.
     *
     * @return array{0: array, 1: float}|null
     */
    public static function resolve(StudentAnswer $answer, ?array $scores): ?array
    {
        $rubric = $answer->loadMissing('question:id,writing_rubric')->question?->writing_rubric;
        if (!$scores || !$rubric || empty($rubric['criteria'])) {
            return null;
        }

        $clean = [];
        $total = 0.0;
        foreach ($rubric['criteria'] as $c) {
            $v = $scores[$c['key']] ?? null;
            abort_unless(is_numeric($v) && $v >= 0 && $v <= $c['max'], 422, "Enter a mark from 0 to {$c['max']} for {$c['label']}.");
            $clean[$c['key']] = round((float) $v * 2) / 2;
            $total += $clean[$c['key']];
        }

        return [$clean, $total];
    }
}
