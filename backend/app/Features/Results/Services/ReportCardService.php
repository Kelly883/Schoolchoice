<?php

namespace App\Features\Results\Services;

use App\Models\AcademicSession;
use App\Models\Attendance;
use App\Models\Result;
use App\Models\SchoolSetting;
use App\Models\Student;
use App\Models\Term;

/**
 * Printable report-card data for one student + term, shared by the
 * parent (own child) and student (self) endpoints. Published results
 * only — unpublished rows never contribute to subjects, averages or
 * class position. Class position/average are computed from published
 * results of active classmates in the same term; when the student has
 * no class or no published results they are null, not fabricated.
 */
class ReportCardService
{
    public function build(Student $student, ?int $termId = null, ?int $sessionId = null): array
    {
        $student->loadMissing(['class.teacher.user', 'class.academicSession', 'academicSession']);

        $term = $this->resolveTerm($student, $termId, $sessionId);
        $session = $this->resolveSession($student, $term, $sessionId);

        $results = $term
            ? Result::with('subject')
                ->where('student_id', $student->id)
                ->where('term_id', $term->id)
                ->published()
                ->get()
                ->sortBy(fn (Result $r) => $r->subject?->name ?? '')
                ->values()
            : collect();

        $percentages = $results->map(fn (Result $r) => $r->percentage())
            ->filter(fn ($p) => $p !== null);
        $average = $percentages->isNotEmpty() ? round($percentages->avg(), 1) : null;

        [$position, $classSize, $classAverage, $withResults] = $this->classStanding($student, $term, $average);

        return [
            'school_name' => SchoolSetting::current()->school_name,
            'student' => [
                'id' => $student->id,
                'name' => trim($student->first_name . ' ' . $student->last_name),
                'first_name' => $student->first_name,
                'last_name' => $student->last_name,
                'admission_number' => $student->admission_number,
                'gender' => $student->gender,
                'status' => $student->status,
            ],
            'class' => $student->class ? [
                'id' => $student->class->id,
                'name' => $student->class->name,
                'section' => $student->class->section,
                'label' => trim($student->class->name . ' ' . ($student->class->section ?? '')),
                'form_teacher' => $student->class->teacher?->user?->name,
            ] : null,
            'session' => $session ? [
                'id' => $session->id,
                'name' => $session->name,
                'start_date' => $session->start_date?->toDateString(),
                'end_date' => $session->end_date?->toDateString(),
                'is_current' => (bool) $session->is_current,
            ] : null,
            'term' => $term ? [
                'id' => $term->id,
                'name' => $term->name,
                'academic_session_id' => $term->academic_session_id,
                'start_date' => $term->start_date?->toDateString(),
                'end_date' => $term->end_date?->toDateString(),
                'is_current' => (bool) $term->is_current,
            ] : null,
            'subjects' => $results->map(fn (Result $r) => [
                'result_id' => $r->id,
                'subject_id' => $r->subject_id,
                'subject_name' => $r->subject?->name,
                'subject_code' => $r->subject?->code,
                'score' => $r->score !== null ? (float) $r->score : null,
                'max_score' => (float) ($r->max_score ?? 100),
                'percentage' => $r->percentage(),
                'grade' => $r->grade,
                'remarks' => $r->remarks,
            ])->values()->all(),
            'summary' => [
                'subjects_count' => $results->count(),
                'total_score' => round((float) $results->sum(fn (Result $r) => (float) ($r->score ?? 0)), 2),
                'total_max_score' => round((float) $results->sum(fn (Result $r) => (float) ($r->max_score ?? 100)), 2),
                'average_percentage' => $average,
                'overall_grade' => $average !== null ? Result::gradeFor($average, 100) : null,
                'class_position' => $position,
                'class_size' => $classSize,
                'students_with_results' => $withResults,
                'class_average_percentage' => $classAverage,
            ],
            'attendance' => $this->attendanceSummary($student, $term),
            // Terms the frontend selector may offer: current term plus
            // every term with published results for this student.
            'available_terms' => Term::where(function ($q) use ($student) {
                    $q->where('is_current', true)
                        ->orWhereIn('id', Result::where('student_id', $student->id)
                            ->published()->whereNotNull('term_id')->select('term_id'));
                })
                ->orderByDesc('start_date')
                ->get()
                ->map(fn (Term $t) => [
                    'id' => $t->id,
                    'name' => $t->name,
                    'academic_session_id' => $t->academic_session_id,
                    'is_current' => (bool) $t->is_current,
                ])->values()->all(),
            'generated_at' => now()->toIso8601String(),
        ];
    }

    private function resolveTerm(Student $student, ?int $termId, ?int $sessionId): ?Term
    {
        if ($termId) {
            return Term::find($termId);
        }
        $current = Term::where('is_current', true)
            ->when($sessionId, fn ($q) => $q->where('academic_session_id', $sessionId))
            ->first();
        if ($current) {
            return $current;
        }
        // Latest term (by start date) in which the student actually
        // has published results, optionally within the given session.
        $latestTermId = Result::where('student_id', $student->id)->published()
            ->when($sessionId, fn ($q) => $q->where('academic_session_id', $sessionId))
            ->orderByDesc('published_at')
            ->value('term_id');

        return $latestTermId ? Term::find($latestTermId) : Term::orderByDesc('start_date')->first();
    }

    private function resolveSession(Student $student, ?Term $term, ?int $sessionId): ?AcademicSession
    {
        if ($sessionId) {
            return AcademicSession::find($sessionId);
        }
        if ($term?->academic_session_id) {
            return AcademicSession::find($term->academic_session_id);
        }

        return $student->academicSession
            ?? $student->class?->academicSession
            ?? AcademicSession::where('is_current', true)->first();
    }

    /**
     * @return array{0: ?int, 1: ?int, 2: ?float, 3: int}
     *         [position (ties share), class size, class average %, classmates with results]
     */
    private function classStanding(Student $student, ?Term $term, ?float $average): array
    {
        if (!$student->class_id || !$term) {
            return [null, null, null, 0];
        }

        $classmateIds = Student::where('class_id', $student->class_id)
            ->where('status', 'active')
            ->pluck('id');
        $classSize = $classmateIds->count();

        $rows = Result::whereIn('student_id', $classmateIds)
            ->where('term_id', $term->id)
            ->published()
            ->whereNotNull('score')
            ->get(['student_id', 'score', 'max_score']);

        $averages = $rows->groupBy('student_id')->map(function ($group) {
            $pcts = $group->map(fn (Result $r) => $r->percentage())->filter(fn ($p) => $p !== null);

            return $pcts->isNotEmpty() ? round($pcts->avg(), 1) : null;
        })->filter(fn ($a) => $a !== null);

        $classAverage = $averages->isNotEmpty() ? round($averages->avg(), 1) : null;
        $position = ($average !== null && $averages->has($student->id))
            ? 1 + $averages->filter(fn ($a) => $a > $average)->count()
            : null;

        return [$position, $classSize, $classAverage, $averages->count()];
    }

    private function attendanceSummary(Student $student, ?Term $term): array
    {
        $query = Attendance::where('student_id', $student->id);
        if ($term) {
            // Rows stamped with the term, plus unstamped rows inside
            // the term's date range (older registers).
            $query->where(function ($q) use ($term) {
                $q->where('term_id', $term->id);
                if ($term->start_date && $term->end_date) {
                    $q->orWhere(function ($inner) use ($term) {
                        $inner->whereNull('term_id')
                            ->whereDate('date', '>=', $term->start_date->toDateString())
                            ->whereDate('date', '<=', $term->end_date->toDateString());
                    });
                }
            });
        }

        $counts = $query->selectRaw('status, count(*) as total')
            ->groupBy('status')->pluck('total', 'status');
        $byStatus = [
            'present' => (int) ($counts['present'] ?? 0),
            'absent' => (int) ($counts['absent'] ?? 0),
            'late' => (int) ($counts['late'] ?? 0),
            'excused' => (int) ($counts['excused'] ?? 0),
        ];
        $total = array_sum($byStatus);

        return [
            'total_marked' => $total,
            'counts' => $byStatus,
            'attendance_percentage' => $total > 0
                ? round((($byStatus['present'] + $byStatus['late']) / $total) * 100, 1)
                : null,
        ];
    }
}
