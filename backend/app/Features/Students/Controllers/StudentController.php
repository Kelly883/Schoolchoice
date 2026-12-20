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

    /**
     * POST admin/students/import (multipart: file=csv, dry_run?, class_id?)
     *
     * CSV with a header row. Required columns: first_name, last_name,
     * date_of_birth (YYYY-MM-DD or DD/MM/YYYY), gender (male|female|m|f).
     * Optional: admission_number (generated when blank), class_id or
     * class_name (else the class_id form field, else unassigned),
     * admission_date, status, academic_session_id, parent_email +
     * parent_name/parent_phone (links an existing parent account by
     * email, or creates one with setup emails when the email is new;
     * an email belonging to a non-parent account is a row error).
     *
     * All-or-nothing: every row is validated first; if any row has
     * errors nothing is imported and the response is 422 with the
     * full row-error report (never a silent partial import).
     * dry_run=true validates and reports without writing anything.
     * Max 1000 data rows.
     */
    public function import(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'file' => 'required|file|max:5120',
            'dry_run' => 'sometimes|boolean',
            'class_id' => 'nullable|integer|exists:classes,id',
        ]);
        $dryRun = $request->boolean('dry_run');

        $handle = fopen($request->file('file')->getRealPath(), 'r');
        if ($handle === false) {
            return response()->json(['success' => false, 'message' => 'Could not read the uploaded file.'], 422);
        }
        $header = fgetcsv($handle);
        if ($header === false) {
            fclose($handle);

            return response()->json(['success' => false, 'message' => 'The CSV file is empty.'], 422);
        }
        $header = array_map(
            fn ($h) => strtolower(trim(str_replace([' ', '-'], '_', (string) $h))),
            $header,
        );
        $required = ['first_name', 'last_name', 'date_of_birth', 'gender'];
        $missing = array_diff($required, $header);
        if ($missing !== []) {
            fclose($handle);

            return response()->json([
                'success' => false,
                'message' => 'Missing required CSV column(s): ' . implode(', ', $missing) . '.',
                'data' => ['dry_run' => $dryRun, 'errors' => []],
            ], 422);
        }

        $rows = [];
        $line = 1;
        while (($cells = fgetcsv($handle)) !== false) {
            $line++;
            if ($cells === [null] || collect($cells)->every(fn ($c) => trim((string) $c) === '')) {
                continue; // blank line
            }
            $row = ['_line' => $line];
            foreach ($header as $i => $column) {
                $row[$column] = isset($cells[$i]) ? trim((string) $cells[$i]) : '';
            }
            $rows[] = $row;
        }
        fclose($handle);

        if (count($rows) > 1000) {
            return response()->json([
                'success' => false,
                'message' => 'Too many rows: import at most 1000 students per file.',
            ], 422);
        }

        $classesByName = \App\Models\SchoolClass::all()
            ->keyBy(fn ($c) => strtolower(trim($c->name . ' ' . ($c->section ?? ''))));
        $classesById = \App\Models\SchoolClass::all()->keyBy('id');
        $seenAdmissionNumbers = [];
        $errors = [];
        $prepared = [];

        foreach ($rows as $row) {
            $rowErrors = [];
            $firstName = $row['first_name'] ?? '';
            $lastName = $row['last_name'] ?? '';
            if ($firstName === '' || strlen($firstName) > 100) {
                $rowErrors[] = 'first_name is required (max 100 chars).';
            }
            if ($lastName === '' || strlen($lastName) > 100) {
                $rowErrors[] = 'last_name is required (max 100 chars).';
            }

            $dob = $this->parseCsvDate($row['date_of_birth'] ?? '');
            if (!$dob) {
                $rowErrors[] = 'date_of_birth must be a valid date (YYYY-MM-DD or DD/MM/YYYY).';
            } elseif ($dob->isFuture() || $dob->isToday()) {
                $rowErrors[] = 'date_of_birth must be in the past.';
            }

            $gender = strtolower($row['gender'] ?? '');
            $gender = ['m' => 'male', 'f' => 'female'][$gender] ?? $gender;
            if (!in_array($gender, ['male', 'female'], true)) {
                $rowErrors[] = 'gender must be male or female.';
            }

            $admissionNumber = ($row['admission_number'] ?? '') !== '' ? $row['admission_number'] : null;
            if ($admissionNumber !== null) {
                if (isset($seenAdmissionNumbers[strtolower($admissionNumber)])) {
                    $rowErrors[] = 'admission_number is duplicated within the file.';
                } elseif (Student::where('admission_number', $admissionNumber)->exists()) {
                    $rowErrors[] = 'admission_number already exists.';
                }
                $seenAdmissionNumbers[strtolower($admissionNumber)] = true;
            }

            $classId = null;
            if (($row['class_id'] ?? '') !== '') {
                $classId = (int) $row['class_id'];
                if (!$classesById->has($classId)) {
                    $rowErrors[] = 'class_id does not exist.';
                    $classId = null;
                }
            } elseif (($row['class_name'] ?? '') !== '') {
                $class = $classesByName->get(strtolower(trim($row['class_name'])))
                    ?? $classesByName->first(fn ($c) => strtolower($c->name) === strtolower(trim($row['class_name'])));
                if (!$class) {
                    $rowErrors[] = 'class_name does not match an existing class.';
                } else {
                    $classId = $class->id;
                }
            } else {
                $classId = $validated['class_id'] ?? null;
            }

            $status = ($row['status'] ?? '') !== '' ? strtolower($row['status']) : 'active';
            if (!in_array($status, self::STATUSES, true)) {
                $rowErrors[] = 'status must be one of: ' . implode(', ', self::STATUSES) . '.';
            }

            $admissionDate = null;
            if (($row['admission_date'] ?? '') !== '') {
                $admissionDate = $this->parseCsvDate($row['admission_date']);
                if (!$admissionDate) {
                    $rowErrors[] = 'admission_date must be a valid date (YYYY-MM-DD or DD/MM/YYYY).';
                }
            }

            if (($row['academic_session_id'] ?? '') !== ''
                && !\App\Models\AcademicSession::whereKey((int) $row['academic_session_id'])->exists()) {
                $rowErrors[] = 'academic_session_id does not exist.';
            }

            $parentEmail = strtolower(trim($row['parent_email'] ?? ''));
            if ($parentEmail !== '') {
                if (!filter_var($parentEmail, FILTER_VALIDATE_EMAIL)) {
                    $rowErrors[] = 'parent_email is not a valid email address.';
                } else {
                    $existingUser = \App\Models\User::whereRaw('LOWER(email) = ?', [$parentEmail])->first();
                    if ($existingUser && $existingUser->role !== 'parent') {
                        $rowErrors[] = 'parent_email belongs to a ' . $existingUser->role . ' account.';
                    }
                }
            }

            if ($rowErrors !== []) {
                $errors[] = ['row' => $row['_line'], 'errors' => $rowErrors];
                continue;
            }

            $prepared[] = [
                'first_name' => $firstName,
                'last_name' => $lastName,
                'date_of_birth' => $dob->toDateString(),
                'gender' => $gender,
                'admission_number' => $admissionNumber,
                'class_id' => $classId,
                'admission_date' => $admissionDate?->toDateString(),
                'status' => $status,
                'academic_session_id' => ($row['academic_session_id'] ?? '') !== ''
                    ? (int) $row['academic_session_id']
                    : ($classId ? $classesById->get($classId)?->academic_session_id : null),
                'parent_email' => $parentEmail !== '' ? $parentEmail : null,
                'parent_name' => ($row['parent_name'] ?? '') !== '' ? $row['parent_name'] : null,
                'parent_phone' => ($row['parent_phone'] ?? '') !== '' ? $row['parent_phone'] : null,
            ];
        }

        $report = [
            'dry_run' => $dryRun,
            'total_rows' => count($rows),
            'valid_rows' => count($prepared),
            'error_rows' => count($errors),
            'errors' => $errors,
        ];

        if ($errors !== []) {
            return response()->json([
                'success' => false,
                'message' => count($errors) . ' row(s) have errors; nothing was imported. '
                    . 'Fix the rows below and upload again.',
                'data' => $report + ['created_count' => 0],
            ], 422);
        }
        if ($dryRun) {
            return response()->json([
                'success' => true,
                'message' => 'Dry run: ' . count($prepared) . ' student(s) would be imported.',
                'data' => $report + ['created_count' => 0, 'would_create' => count($prepared)],
            ]);
        }

        $createdStudents = [];
        $createdParents = [];
        \Illuminate\Support\Facades\DB::transaction(function () use ($prepared, &$createdStudents, &$createdParents) {
            foreach ($prepared as $data) {
                $parentId = null;
                if ($data['parent_email']) {
                    $user = \App\Models\User::whereRaw('LOWER(email) = ?', [$data['parent_email']])->first();
                    if (!$user) {
                        $user = \App\Models\User::create([
                            'name' => $data['parent_name'] ?: 'Parent',
                            'email' => $data['parent_email'],
                            'password' => \Illuminate\Support\Str::random(64),
                            'role' => 'parent',
                            'email_verified_at' => null,
                        ]);
                        $createdParents[] = $user;
                    }
                    $parent = \App\Models\ParentModel::firstOrCreate(
                        ['user_id' => $user->id],
                        ['phone' => $data['parent_phone']],
                    );
                    $parentId = $parent->id;
                }

                $createdStudents[] = Student::create([
                    'first_name' => $data['first_name'],
                    'last_name' => $data['last_name'],
                    'date_of_birth' => $data['date_of_birth'],
                    'gender' => $data['gender'],
                    'admission_number' => $data['admission_number'] ?? $this->generateAdmissionNumber(),
                    'class_id' => $data['class_id'],
                    'parent_id' => $parentId,
                    'admission_date' => $data['admission_date'],
                    'status' => $data['status'],
                    'academic_session_id' => $data['academic_session_id'],
                ]);
            }
        });

        foreach ($createdParents as $parentUser) {
            app(AuthService::class)->sendAccountSetupEmails($parentUser);
        }

        try {
            AuditLog::create([
                'user_id' => $request->user()?->id,
                'action' => 'students.imported',
                'model_type' => Student::class,
                'model_id' => null,
                'new_values' => [
                    'created_count' => count($createdStudents),
                    'created_student_ids' => collect($createdStudents)->pluck('id')->all(),
                    'parents_created' => count($createdParents),
                ],
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        } catch (\Throwable) {
        }

        return response()->json([
            'success' => true,
            'message' => 'Imported ' . count($createdStudents) . ' student(s).',
            'data' => $report + [
                'created_count' => count($createdStudents),
                'created_student_ids' => collect($createdStudents)->pluck('id')->values(),
                'parents_created' => count($createdParents),
            ],
        ], 201);
    }

    private function parseCsvDate(string $value): ?\Illuminate\Support\Carbon
    {
        $value = trim($value);
        foreach (['Y-m-d', 'd/m/Y'] as $format) {
            try {
                $date = \Illuminate\Support\Carbon::createFromFormat($format, $value);
                if ($date && $date->format($format) === $value) {
                    return $date->startOfDay();
                }
            } catch (\Throwable) {
            }
        }

        return null;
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
