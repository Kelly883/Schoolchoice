<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Announcement extends Model
{
    use HasFactory;

    /** Audience values: everyone, all parents, all teachers, or one class. */
    public const AUDIENCES = ['all', 'parents', 'teachers', 'class'];

    protected $fillable = [
        'title',
        'content',
        'audience',
        'class_id',
        'published_by',
        'published_at',
        'expires_at',
        'is_pinned',
        'is_published',
    ];

    protected $casts = [
        'published_at' => 'datetime',
        'expires_at' => 'datetime',
        'is_pinned' => 'boolean',
        'is_published' => 'boolean',
    ];

    public function publisher()
    {
        return $this->belongsTo(User::class, 'published_by');
    }

    /** Target class when audience = 'class' (plain column, no FK). */
    public function schoolClass()
    {
        return $this->belongsTo(SchoolClass::class, 'class_id');
    }
}
