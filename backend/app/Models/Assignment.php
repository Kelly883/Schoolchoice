<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Assignment extends Model
{
    public const STATUSES = ['draft', 'published'];

    protected $fillable = [
        'class_id',
        'subject_id',
        'teacher_id',
        'title',
        'instructions',
        'due_at',
        'max_score',
        'attachment_path',
        'attachment_name',
        'attachment_size',
        'status',
        'published_at',
    ];

    /** Stored path is never exposed: downloads go through the API. */
    protected $hidden = ['attachment_path'];

    protected $casts = [
        'due_at' => 'datetime',
        'published_at' => 'datetime',
        'max_score' => 'float',
    ];

    public function schoolClass()
    {
        return $this->belongsTo(SchoolClass::class, 'class_id');
    }

    public function subject()
    {
        return $this->belongsTo(Subject::class);
    }

    public function teacher()
    {
        return $this->belongsTo(Teacher::class);
    }

    public function submissions()
    {
        return $this->hasMany(Submission::class);
    }

    public function scopePublished($query)
    {
        return $query->where('status', 'published');
    }

    public function isPublished(): bool
    {
        return $this->status === 'published';
    }
}
