<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WritingSubmission extends Model
{
    protected $fillable = [
        'writing_task_id', 'student_id', 'status', 'title', 'body', 'word_count', 'feedback_used',
        'last_saved_at', 'submitted_at', 'marks', 'total_marks', 'ai_suggestion', 'teacher_comment',
        'marked_by', 'marked_at', 'released_at', 'return_note',
    ];

    protected $casts = [
        'marks' => 'array', 'ai_suggestion' => 'array', 'total_marks' => 'float',
        'last_saved_at' => 'datetime', 'submitted_at' => 'datetime', 'marked_at' => 'datetime', 'released_at' => 'datetime',
    ];

    public function task() { return $this->belongsTo(WritingTask::class, 'writing_task_id'); }
    public function student() { return $this->belongsTo(User::class, 'student_id'); }
    public function revisions() { return $this->hasMany(WritingRevision::class); }

    public static function countWords(?string $text): int
    {
        return preg_match_all('/[\p{L}\p{N}][\p{L}\p{N}\'’\-]*/u', (string) $text);
    }
}
