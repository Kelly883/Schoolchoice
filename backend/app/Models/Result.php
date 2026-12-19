<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Result extends Model
{
    use HasFactory;

    protected $fillable = [
        'student_id',
        'subject_id',
        'term_id',
        'score',
        'max_score',
        'grade',
        'remarks',
        'published_at',
        'published_by',
        'academic_session_id',
    ];

    protected $casts = [
        'published_at' => 'datetime',
        'score' => 'float',
        'max_score' => 'float',
    ];

    public function term()
    {
        return $this->belongsTo(Term::class);
    }

    public function academicSession()
    {
        return $this->belongsTo(AcademicSession::class);
    }

    public function scopePublished($query)
    {
        return $query->whereNotNull('published_at');
    }

    public function percentage(): ?float
    {
        if ($this->score === null || !($this->max_score > 0)) {
            return null;
        }

        return round(((float) $this->score / (float) $this->max_score) * 100, 2);
    }

    /**
     * The one server-side grade scale, applied on every write so a
     * client-supplied grade can never disagree with the score.
     * A >= 70, B >= 60, C >= 50, D >= 45, E >= 40, F below 40 (%).
     */
    public static function gradeFor(?float $score, float $maxScore): ?string
    {
        if ($score === null || $maxScore <= 0) {
            return null;
        }

        $pct = ($score / $maxScore) * 100;

        return match (true) {
            $pct >= 70 => 'A',
            $pct >= 60 => 'B',
            $pct >= 50 => 'C',
            $pct >= 45 => 'D',
            $pct >= 40 => 'E',
            default => 'F',
        };
    }

    /**
     * Get the student.
     */
    public function student()
    {
        return $this->belongsTo(Student::class);
    }

    /**
     * Get the subject.
     */
    public function subject()
    {
        return $this->belongsTo(Subject::class);
    }
}
