<?php

namespace App\Features\Students\Services;

use App\Models\AcademicSession;
use App\Models\Attendance;
use App\Models\ParentModel;
use App\Models\Result;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\Term;

/**
 * Response shapes for the people/structure, attendance and results
 * portal domain, following the {success, data} envelope used by
 * Fees/Payments. Decimal columns are returned as strings by Eloquent;
 * score fields are cast to float here so clients get numbers.
 */
class PeoplePresenter
{
    public static function student(Student $s): array
    {
        $data = [
            'id' => $s->id,
            'admission_number' => $s->admission_number,
            'first_name' => $s->first_name,
            'last_name' => $s->last_name,
            'name' => trim($s->first_name . ' ' . $s->last_name),
            'date_of_birth' => $s->date_of_birth?->toDateString(),
            'gender' => $s->gender,
            'class_id' => $s->class_id,
            'parent_id' => $s->parent_id,
            'admission_date' => $s->admission_date?->toDateString(),
            'status' => $s->status,
            'photo_url' => $s->photo_url,
            'academic_session_id' => $s->academic_session_id,
            // Linked student login (students.user_id), null when the
            // student has no portal account yet.
            'user_id' => $s->user_id,
            'user' => $s->relationLoaded('user') && $s->user ? [
                'id' => $s->user->id,
                'name' => $s->user->name,
                'email' => $s->user->email,
                'status' => $s->user->status,
            ] : null,
        ];

        if ($s->relationLoaded('class')) {
            $data['class'] = $s->class ? self::schoolClass($s->class) : null;
        }
        if ($s->relationLoaded('parent')) {
            $data['parent'] = $s->parent ? [
                'id' => $s->parent->id,
                // Account id/status for admin disable/enable; `id` above
                // is the parent profile id and must not be used there.
                'user_id' => $s->parent->user_id,
                'user_status' => $s->parent->user?->status,
                'name' => $s->parent->user?->name,
                'email' => $s->parent->user?->email,
                'phone' => $s->parent->phone,
            ] : null;
        }

        return $data;
    }

    public static function teacher(Teacher $t): array
    {
        $data = [
            'id' => $t->id,
            'user_id' => $t->user_id,
            'name' => $t->user?->name,
            'email' => $t->user?->email,
            'phone' => $t->phone,
            'qualification' => $t->qualification,
            'subject_id' => $t->subject_id,
            'employment_date' => $t->employment_date?->toDateString(),
            'status' => $t->status,
            // Linked account status (active|disabled), distinct from
            // the teacher profile status above.
            'user_status' => $t->user?->status,
        ];

        if ($t->relationLoaded('subject')) {
            $data['subject'] = $t->subject ? self::subject($t->subject) : null;
        }
        if ($t->relationLoaded('classes')) {
            $data['classes'] = $t->classes->map(fn (SchoolClass $c) => self::schoolClass($c))->values();
        }

        return $data;
    }

    public static function schoolClass(SchoolClass $c): array
    {
        $data = [
            'id' => $c->id,
            'name' => $c->name,
            'section' => $c->section,
            'teacher_id' => $c->teacher_id,
            'academic_session_id' => $c->academic_session_id,
            'capacity' => $c->capacity !== null ? (int) $c->capacity : null,
        ];

        if ($c->students_count !== null) {
            $data['students_count'] = (int) $c->students_count;
        }
        if ($c->relationLoaded('teacher')) {
            $data['teacher'] = $c->teacher ? [
                'id' => $c->teacher->id,
                'name' => $c->teacher->user?->name,
                'email' => $c->teacher->user?->email,
            ] : null;
        }
        if ($c->relationLoaded('academicSession')) {
            $data['academic_session'] = $c->academicSession
                ? self::academicSession($c->academicSession) : null;
        }

        return $data;
    }

    public static function subject(Subject $s): array
    {
        $data = [
            'id' => $s->id,
            'name' => $s->name,
            'code' => $s->code,
            'class_id' => $s->class_id,
            'teacher_id' => $s->teacher_id,
        ];

        if ($s->relationLoaded('class')) {
            $data['class'] = $s->class ? self::schoolClass($s->class) : null;
        }
        if ($s->relationLoaded('teacher')) {
            $data['teacher'] = $s->teacher ? [
                'id' => $s->teacher->id,
                'name' => $s->teacher->user?->name,
            ] : null;
        }

        return $data;
    }

    public static function academicSession(AcademicSession $s): array
    {
        $data = [
            'id' => $s->id,
            'name' => $s->name,
            'start_date' => $s->start_date?->toDateString(),
            'end_date' => $s->end_date?->toDateString(),
            'is_current' => (bool) $s->is_current,
        ];

        if ($s->relationLoaded('terms')) {
            $data['terms'] = $s->terms->map(fn (Term $t) => self::term($t))->values();
        }

        return $data;
    }

    public static function term(Term $t): array
    {
        return [
            'id' => $t->id,
            'academic_session_id' => $t->academic_session_id,
            'name' => $t->name,
            'start_date' => $t->start_date?->toDateString(),
            'end_date' => $t->end_date?->toDateString(),
            'is_current' => (bool) $t->is_current,
        ];
    }

    public static function attendance(Attendance $a): array
    {
        $data = [
            'id' => $a->id,
            'student_id' => $a->student_id,
            'class_id' => $a->class_id,
            'date' => $a->date?->toDateString(),
            'status' => $a->status,
            'term_id' => $a->term_id,
            'recorded_by' => $a->recorded_by,
            'recorded_at' => $a->recorded_at?->toIso8601String(),
        ];

        if ($a->relationLoaded('student') && $a->student) {
            $data['student'] = [
                'id' => $a->student->id,
                'name' => trim($a->student->first_name . ' ' . $a->student->last_name),
                'admission_number' => $a->student->admission_number,
            ];
        }

        return $data;
    }

    public static function result(Result $r): array
    {
        $data = [
            'id' => $r->id,
            'student_id' => $r->student_id,
            'subject_id' => $r->subject_id,
            'term_id' => $r->term_id,
            'academic_session_id' => $r->academic_session_id,
            'score' => $r->score !== null ? (float) $r->score : null,
            'max_score' => (float) ($r->max_score ?? 100),
            'percentage' => $r->percentage(),
            'grade' => $r->grade,
            'remarks' => $r->remarks,
            'published' => $r->published_at !== null,
            'published_at' => $r->published_at?->toIso8601String(),
        ];

        if ($r->relationLoaded('student') && $r->student) {
            $data['student'] = [
                'id' => $r->student->id,
                'name' => trim($r->student->first_name . ' ' . $r->student->last_name),
                'admission_number' => $r->student->admission_number,
                'class_id' => $r->student->class_id,
            ];
        }
        if ($r->relationLoaded('subject') && $r->subject) {
            $data['subject'] = [
                'id' => $r->subject->id,
                'name' => $r->subject->name,
                'code' => $r->subject->code,
            ];
        }
        if ($r->relationLoaded('term') && $r->term) {
            $data['term'] = self::term($r->term);
        }

        return $data;
    }

    /**
     * Admin parent directory row. `id` is the parent PROFILE id;
     * `user_id` / `user_status` are the login account (disable/enable
     * target), mirroring the student payload's parent block.
     */
    public static function parentProfile(ParentModel $p): array
    {
        return [
            'id' => $p->id,
            'user_id' => $p->user_id,
            'name' => $p->user?->name,
            'email' => $p->user?->email,
            'phone' => $p->phone,
            'address' => $p->address,
            'occupation' => $p->occupation,
            'user_status' => $p->user?->status,
            'email_verified' => $p->user?->email_verified_at !== null,
            'children_count' => $p->children_count !== null
                ? (int) $p->children_count : null,
            'created_at' => $p->created_at?->toIso8601String(),
        ];
    }
}
