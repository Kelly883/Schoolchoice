<?php

namespace App\Features\Students\Controllers;

use App\Features\Admissions\Services\AdmissionsException;
use App\Features\Auth\Services\AuthService;
use App\Features\Students\Services\PeoplePresenter;
use App\Features\Students\Services\StudentAccountService;
use App\Models\AuditLog;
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
        $query = Student::with(['class', 'parent.user', 'user'])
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
        $student->load(['class', 'parent.user', 'user']);

        return response()->json([
            'success' => true,
            'data' => PeoplePresenter::student($student),
        ], 201);
    }

    public function show(int $id): JsonResponse
    {
        $student = Student::with(['class.teacher.user', 'parent.user', 'user'])->find($id);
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
        $old = $student->only(array_keys($validated));
        $student->update($validated);
        $this->audit($request, 'student.updated', $student, $old, $validated);
        $student->load(['class', 'parent.user', 'user']);

        return response()->json([
            'success' => true,
            'data' => PeoplePresenter::student($student->fresh()),
        ]);
    }

    /**
     * Provision/link the student's login account (students.user_id).
     * Creates an unverified student-role account + setup emails when
     * the email is new; links an existing unlinked student account.
     */
    public function provisionAccount(Request $request, int $id, StudentAccountService $accounts): JsonResponse
    {
        $student = Student::find($id);
        if (!$student) {
            return $this->notFound();
        }
        $validated = $request->validate([
            'email' => 'required|email|max:255',
            'name' => 'nullable|string|max:255',
        ]);

        try {
            $result = $accounts->provision($student, $validated['email'], $validated['name'] ?? null);
        } catch (AdmissionsException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], $e->status);
        }

        $user = $result['user'];
        $setupSent = false;
        if ($result['created'] || !$user->email_verified_at) {
            app(AuthService::class)->sendAccountSetupEmails($user);
            $setupSent = true;
        }
        $this->audit($request, 'student.account_linked', $student, null, [
            'user_id' => $user->id,
            'email' => $user->email,
            'created' => $result['created'],
        ]);

        return response()->json([
            'success' => true,
            'message' => $result['created']
                ? 'Student login created and linked; setup emails sent.'
                : 'Student login linked.',
            'data' => [
                'student' => PeoplePresenter::student($student->fresh()->load(['class', 'parent.user', 'user'])),
                'user' => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'role' => $user->role],
                'created' => $result['created'],
                'setup_email_sent' => $setupSent,
            ],
        ], $result['created'] ? 201 : 200);
    }

    /** Unlink the student's login (the user account itself is kept). */
    public function unlinkAccount(Request $request, int $id): JsonResponse
    {
        $student = Student::find($id);
        if (!$student) {
            return $this->notFound();
        }
        $oldUserId = $student->user_id;
        $student->update(['user_id' => null]);
        $this->audit($request, 'student.account_unlinked', $student, ['user_id' => $oldUserId], ['user_id' => null]);

        return response()->json([
            'success' => true,
            'message' => 'Student login unlinked.',
            'data' => PeoplePresenter::student($student->fresh()->load(['class', 'parent.user', 'user'])),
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

        $snapshot = $student->only(['admission_number', 'first_name', 'last_name', 'status']);
        $student->delete();
        $this->audit(request(), 'student.deleted', $student, $snapshot, null);

        return response()->json(['success' => true, 'message' => 'Student deleted.']);
    }

    private function audit(Request $request, string $action, Student $student, ?array $old, ?array $new): void
    {
        try {
            AuditLog::create([
                'user_id' => $request->user()?->id,
                'action' => $action,
                'model_type' => Student::class,
                'model_id' => $student->id,
                'old_values' => $old,
                'new_values' => $new,
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        } catch (\Throwable) {
        }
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
