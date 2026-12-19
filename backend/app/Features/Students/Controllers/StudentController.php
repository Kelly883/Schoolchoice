<?php

namespace App\Features\Students\Controllers;

use App\Features\Students\Services\PeoplePresenter;
use App\Http\Controllers\Controller;
use App\Models\Student;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Admin student records. No soft deletes in this schema, so destroy()
 * is a hard delete guarded by dependents (invoices / attendance /
 * results): a student with history returns 422 and must be withdrawn
 * via status instead of deleted.
 */
class StudentController extends Controller
{
    public const STATUSES = ['active', 'inactive', 'suspended', 'graduated', 'withdrawn'];

    public function index(Request $request): JsonResponse
    {
        $query = Student::with(['class', 'parent.user'])
            ->orderBy('last_name')->orderBy('first_name');

        if ($request->filled('search')) {
            // LOWER(...) LIKE: case-insensitive on PostgreSQL too
            // (plain LIKE is case-sensitive there, unlike SQLite).
            $term = '%' . strtolower(trim((string) $request->query('search'))) . '%';
            $query->where(function ($q) use ($term) {
                $q->whereRaw('LOWER(first_name) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(last_name) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(admission_number) LIKE ?', [$term]);
            });
        }
        if ($request->filled('class_id')) {
            $query->where('class_id', (int) $request->query('class_id'));
        }
        if ($request->filled('parent_id')) {
            $query->where('parent_id', (int) $request->query('parent_id'));
        }
        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }

        $perPage = min(100, max(1, (int) $request->query('per_page', 20)));
        $paginator = $query->paginate($perPage);
        $paginator->getCollection()->transform(fn (Student $s) => PeoplePresenter::student($s));

        return response()->json(['success' => true, 'data' => $paginator]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate($this->rules());
        $validated['admission_number'] = $validated['admission_number']
            ?? $this->generateAdmissionNumber();
        $validated['status'] = $validated['status'] ?? 'active';

        $student = Student::create($validated);
        $student->load(['class', 'parent.user']);

        return response()->json([
            'success' => true,
            'data' => PeoplePresenter::student($student),
        ], 201);
    }

    public function show(int $id): JsonResponse
    {
        $student = Student::with(['class.teacher.user', 'parent.user'])->find($id);
        if (!$student) {
            return $this->notFound();
        }

        return response()->json([
            'success' => true,
            'data' => PeoplePresenter::student($student),
        ]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $student = Student::find($id);
        if (!$student) {
            return $this->notFound();
        }

        $validated = $request->validate($this->rules(partial: true, ignoreId: $id));
        $student->update($validated);
        $student->load(['class', 'parent.user']);

        return response()->json([
            'success' => true,
            'data' => PeoplePresenter::student($student->fresh()),
        ]);
    }

    public function destroy(int $id): JsonResponse
    {
        $student = Student::find($id);
        if (!$student) {
            return $this->notFound();
        }

        $dependents = [];
        if ($student->invoices()->exists()) {
            $dependents[] = 'invoices';
        }
        if ($student->attendance()->exists()) {
            $dependents[] = 'attendance records';
        }
        if ($student->results()->exists()) {
            $dependents[] = 'results';
        }
        if ($dependents) {
            return response()->json([
                'success' => false,
                'message' => 'This student cannot be deleted because '
                    . implode(', ', $dependents)
                    . ' reference them. Set their status to withdrawn or graduated instead.',
            ], 422);
        }

        $student->delete();

        return response()->json(['success' => true, 'message' => 'Student deleted.']);
    }

    private function rules(bool $partial = false, ?int $ignoreId = null): array
    {
        $required = $partial ? 'sometimes' : 'required';

        return [
            'admission_number' => [
                'nullable', 'string', 'max:50',
                Rule::unique('students', 'admission_number')->ignore($ignoreId),
            ],
            'first_name' => "{$required}|string|max:100",
            'last_name' => "{$required}|string|max:100",
            'date_of_birth' => "{$required}|date|before:today",
            'gender' => "{$required}|in:male,female",
            'class_id' => 'nullable|integer|exists:classes,id',
            'parent_id' => 'nullable|integer|exists:parents,id',
            'admission_date' => 'nullable|date',
            'status' => 'nullable|in:' . implode(',', self::STATUSES),
            // http(s) URL or site-relative path only: no javascript:/data: URIs.
            'photo_url' => ['nullable', 'string', 'max:2048', 'regex:/^(https?:\/\/|\/)[^\s]+$/i'],
            'academic_session_id' => 'nullable|integer|exists:academic_sessions,id',
        ];
    }

    private function generateAdmissionNumber(): string
    {
        $prefix = 'ADM-' . now()->format('Y') . '-';
        $next = Student::where('admission_number', 'like', $prefix . '%')->count() + 1;

        do {
            $candidate = $prefix . str_pad((string) $next, 4, '0', STR_PAD_LEFT);
            $next++;
        } while (Student::where('admission_number', $candidate)->exists());

        return $candidate;
    }

    private function notFound(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'Student not found.',
        ], 404);
    }
}
