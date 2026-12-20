<?php

namespace App\Features\Classes\Controllers;

use App\Features\Students\Services\PeoplePresenter;
use App\Http\Controllers\Controller;
use App\Support\ListQuery;
use App\Models\Subject;
use App\Models\Teacher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Admin subjects. A subject optionally belongs to a class and a
 * teacher. Delete is guarded (422) while results reference it or a
 * teacher lists it as their primary subject.
 */
class SubjectController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Subject::with(['class', 'teacher.user'])->orderBy('name');

        if ($request->filled('class_id')) {
            $query->where('class_id', (int) $request->query('class_id'));
        }
        if ($request->filled('teacher_id')) {
            $query->where('teacher_id', (int) $request->query('teacher_id'));
        }
        if ($request->filled('search')) {
            $term = '%' . trim((string) $request->query('search')) . '%';
            $query->where(fn ($q) => $q->where('name', 'like', $term)->orWhere('code', 'like', $term));
        }

        $subjects = ListQuery::run($query, $request, 1000,
            fn (Subject $s) => PeoplePresenter::subject($s));

        return response()->json(['success' => true, 'data' => $subjects]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate($this->rules());
        $subject = Subject::create($validated);
        $subject->load(['class', 'teacher.user']);

        return response()->json([
            'success' => true,
            'data' => PeoplePresenter::subject($subject),
        ], 201);
    }

    public function show(int $id): JsonResponse
    {
        $subject = Subject::with(['class', 'teacher.user'])->find($id);
        if (!$subject) {
            return $this->notFound();
        }

        return response()->json([
            'success' => true,
            'data' => PeoplePresenter::subject($subject),
        ]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $subject = Subject::find($id);
        if (!$subject) {
            return $this->notFound();
        }

        $subject->update($request->validate($this->rules(partial: true)));
        $subject->load(['class', 'teacher.user']);

        return response()->json([
            'success' => true,
            'data' => PeoplePresenter::subject($subject->fresh()),
        ]);
    }

    public function destroy(int $id): JsonResponse
    {
        $subject = Subject::find($id);
        if (!$subject) {
            return $this->notFound();
        }

        $dependents = [];
        if ($subject->results()->exists()) {
            $dependents[] = 'results';
        }
        if (Teacher::where('subject_id', $subject->id)->exists()) {
            $dependents[] = 'teachers (primary subject)';
        }
        if ($dependents) {
            return response()->json([
                'success' => false,
                'message' => 'This subject cannot be deleted because '
                    . implode(' and ', $dependents) . ' reference it.',
            ], 422);
        }

        $subject->delete();

        return response()->json(['success' => true, 'message' => 'Subject deleted.']);
    }

    private function rules(bool $partial = false): array
    {
        $required = $partial ? 'sometimes' : 'required';

        return [
            'name' => "{$required}|string|max:150",
            'code' => 'nullable|string|max:50',
            'class_id' => 'nullable|integer|exists:classes,id',
            'teacher_id' => 'nullable|integer|exists:teachers,id',
        ];
    }

    private function notFound(): JsonResponse
    {
        return response()->json(['success' => false, 'message' => 'Subject not found.'], 404);
    }
}
