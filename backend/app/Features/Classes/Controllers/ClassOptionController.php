<?php

namespace App\Features\Classes\Controllers;

use App\Http\Controllers\Controller;
use App\Models\SchoolClass;
use Illuminate\Http\JsonResponse;

/**
 * Scoped class list for pickers/filters (admissions class filter and
 * conversion picker). Admissions officers may read this minimal shape
 * (id/name/section/headcount) without the full admin class record
 * (teacher contact details stay admin-only on GET admin/classes).
 */
class ClassOptionController extends Controller
{
    public function index(): JsonResponse
    {
        $classes = SchoolClass::withCount('students')
            ->orderBy('name')->orderBy('section')
            ->get()
            ->map(fn (SchoolClass $c) => [
                'id' => $c->id,
                'name' => $c->name,
                'section' => $c->section,
                'academic_session_id' => $c->academic_session_id,
                'students_count' => (int) $c->students_count,
            ]);

        return response()->json(['success' => true, 'data' => $classes]);
    }
}
