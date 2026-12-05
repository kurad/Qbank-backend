<?php

namespace App\Support;

use App\Models\GradeSubject;

/**
 * Languages the platform can coach. A subject opts in through
 * grade_subjects.language_profile; The language is recognised automatically from the subject name
 * (English, Kinyarwanda, French, Kiswahili); a teacher can override it.
 */
class LanguageProfiles
{
    public const PROFILES = [
        'english' => [
            'label' => 'English',
            'name' => 'English',
            'notes' => 'Watch tense, subject-verb agreement, articles, prepositions, sentence boundaries and punctuation. Accept valid British and American variants.',
        ],
        'kinyarwanda' => [
            'label' => 'Kinyarwanda',
            'name' => 'Kinyarwanda',
            'notes' => 'Watch noun-class (ikinyazina) agreement, verb prefixes and tense markers, tone-related spelling conventions, and the official orthography. Accept regional variation that is still standard.',
        ],
        'french' => [
            'label' => 'French',
            'name' => 'French',
            'notes' => 'Watch noun gender and agreement, verb conjugation and tense choice, accents, articles, prepositions and punctuation conventions.',
        ],
        'kiswahili' => [
            'label' => 'Kiswahili',
            'name' => 'Kiswahili (Swahili)',
            'notes' => 'Watch noun-class agreement, verb prefix and tense markers, correct word order, and standard spelling. Accept regional variation that is still standard.',
        ],
    ];

    public static function keys(): array
    {
        return array_keys(self::PROFILES);
    }

    public static function options(): array
    {
        $out = [];
        foreach (self::PROFILES as $key => $p) {
            $out[] = ['key' => $key, 'label' => $p['label']];
        }
        return $out;
    }

    public static function get(?string $key): ?array
    {
        return $key && isset(self::PROFILES[$key]) ? self::PROFILES[$key] + ['key' => $key] : null;
    }

    /** The profile for a subject, or null when it is not a language subject. */
    public static function forGradeSubject(?GradeSubject $gradeSubject): ?array
    {
        if (!$gradeSubject) {
            return null;
        }
        if ($gradeSubject->language_profile) {
            return self::get($gradeSubject->language_profile);
        }
        return self::detect((string) ($gradeSubject->subject?->name ?? ''));
    }

    /** Recognise a language subject from its name, e.g. "Kinyarwanda", "Français", "Kiswahili". */
    public static function detect(string $subjectName): ?array
    {
        $name = mb_strtolower($subjectName);
        $patterns = [
            'kinyarwanda' => '/kinyarwanda|ikinyarwanda/u',
            'kiswahili' => '/kiswahili|swahili/u',
            'french' => '/\b(french|fran[cç]ais|fran[cç]aise)\b/u',
            'english' => '/\benglish\b/u',
        ];
        foreach ($patterns as $key => $pattern) {
            if (preg_match($pattern, $name) === 1) {
                return self::get($key);
            }
        }
        return null;
    }
}
