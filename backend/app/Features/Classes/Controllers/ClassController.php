<?php

namespace App\Features\Classes\Controllers;

use App\Features\Students\Services\PeoplePresenter;
use App\Http\Controllers\Controller;
use App\Models\SchoolClass;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Admin classes. Delete is guarded (422) while students, subjects or
 * attendance records reference the class.
 */
class ClassController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = SchoolClass::with(['teacher.user', 'academicSession'])
            ->withCount('students')
            ->orderBy('name')->orderBy('section');

        if ($request->filled('academic_session_id')) {
            $query->where('academic_session_id', (int) $request->query('academic_session_id'));
        }
        if ($request->filled('search')) {
            $query->where('name', 'like', '%' . trim((string) $request->query('search')) . '%');
        }

        $classes = $query->get()->map(fn (SchoolClass $c) => PeoplePresenter::schoolClass($c));

        return response()->json(['success' => true, 'data' => $classes]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate($this->rules());
        $class = SchoolClass::create($validated);
        $class->load(['teacher.user', 'academicSession'])->loadCount('students');

        return response()->json([
            'success' => true,
            'data' => PeoplePresenter::schoolClass($class),
        ], 201);
    }

    public function show(int $id): JsonResponse
    {
        $class = SchoolClass::with(['teacher.user', 'academicSession'])
            ->withCount('students')->find($id);
        if (!$class) {
            return $this->notFound();
        }

        return response()->json([
            'success' => true,
            'data' => PeoplePresenter::schoolClass($class),
        ]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $class = SchoolClass::find($id);
        if (!$class) {
            return $this->notFound();
        }

        $class->update($request->validate($this->rules(partial: true)));
        $class->load(['teacher.user', 'academicSession'])->loadCount('students');

        return response()->json([
            'success' => true,
            'data' => PeoplePresenter::schoolClass($class->fresh()),
        ]);
    }

    public function destroy(int $id): JsonResponse
    {
        $class = SchoolClass::find($id);
        if (!$class) {
            return $this->notFound();
        }

        $dependents = [];
        if ($class->students()->exists()) {
            $dependents[] = 'students';
        }
        if ($class->subjects()->exists()) {
            $dependents[] = 'subjects';
        }
        if (\App\Models\Attendance::where('class_id', $class->id)->exists()) {
            $dependents[] = 'attendance records';
        }
        if ($dependents) {
            return response()->json([
                'success' => false,
                'message' => 'This class cannot be deleted because '
                    . implode(', ', $dependents) . ' reference it.',
            ], 422);
        }

        $class->delete();

        return response()->json(['success' => true, 'message' => 'Class deleted.']);
    }

    private function rules(bool $partial = false): array
    {
        $required = $partial ? 'sometimes' : 'required';

        return [
            'name' => "{$required}|string|max:100",
            'section' => 'nullable|string|max:50',
            'teacher_id' => 'nullable|integer|exists:teachers,id',
            'academic_session_id' => 'nullable|integer|exists:academic_sessions,id',
        ];
    }

    private function notFound(): JsonResponse
    {
        return response()->json(['success' => false, 'message' => 'Class not found.'], 404);
    }
}
