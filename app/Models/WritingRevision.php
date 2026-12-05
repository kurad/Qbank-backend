<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WritingRevision extends Model
{
    protected $fillable = ['writing_submission_id', 'revision_number', 'kind', 'body', 'word_count', 'feedback'];
    protected $casts = ['feedback' => 'array'];

    public function submission() { return $this->belongsTo(WritingSubmission::class, 'writing_submission_id'); }
}
