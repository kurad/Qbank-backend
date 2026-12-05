<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WritingTask extends Model
{
    protected $fillable = [
        'grade_subject_id', 'group_id', 'created_by', 'title', 'instructions', 'language_profile',
        'min_words', 'max_words', 'due_at', 'rubric', 'max_marks', 'feedback_limit', 'status',
    ];

    protected $casts = ['rubric' => 'array', 'due_at' => 'datetime', 'max_marks' => 'float'];

    public function group() { return $this->belongsTo(Group::class); }
    public function gradeSubject() { return $this->belongsTo(GradeSubject::class); }
    public function creator() { return $this->belongsTo(User::class, 'created_by'); }
    public function submissions() { return $this->hasMany(WritingSubmission::class); }

    public static function defaultRubric(): array
    {
        return [
            ['key' => 'content', 'label' => 'Content and ideas', 'max' => 5],
            ['key' => 'organisation', 'label' => 'Organisation', 'max' => 5],
            ['key' => 'language', 'label' => 'Grammar and vocabulary', 'max' => 5],
            ['key' => 'mechanics', 'label' => 'Spelling and punctuation', 'max' => 5],
        ];
    }
}
