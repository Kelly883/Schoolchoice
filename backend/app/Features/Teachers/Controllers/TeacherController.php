<?php

namespace App\Features\Teachers\Controllers;

use App\Support\AuditsActions;
use App\Features\Students\Services\PeoplePresenter;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Session;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Admin teacher records. A teacher's name/email live on the linked
 * user (teachers table has no name columns), so creating a teacher
 * creates/links a user with role=teacher. If no password is supplied
 * the account gets an unusable random password and the teacher must
 * use the password-reset flow before first login; no email is sent
 * from here.
 *
 * Delete is guarded: a teacher who is a form teacher or subject
 * teacher returns 422. The linked user account is never deleted by
 * this endpoint, but deleting the teacher disables it and revokes
 * its sessions (Teacher::booted).
 *
 * Rehire: creating a teacher whose email belongs to that orphaned
 * account (role=teacher, DISABLED, no teacher profile — exactly the
 * state delete leaves behind) reactivates and relinks the SAME user
 * row instead
 * of failing the unique-email rule forever. The password is always
 * reset (admin-supplied, else unusable random + password-reset
 * flow) so credentials from the previous employment never silently
 * work again, old sessions are revoked, and the rehire is audited.
 * An email belonging to any other account (parent/admin/student, or
 * a teacher who still has a profile) is still a 422: this endpoint
 * must never convert or hijack another account. Admin-only via the
 * route group, like every teacher write.
 *
 * Status sync lives in the models (User::booted / Teacher::booted),
 * not here: teacher inactive disables the linked user; teacher
 * active/on_leave never re-enables a disabled user — admin
 * user-enable (AdminUserController) is the only re-enable path and
 * also restores an inactive teacher to active. The presenter exposes
 * both `status` (teacher) and `user_status` so divergence of the
 * form teacher=active / user=disabled (admin hold) is visible.
 */
class TeacherController extends Controller
{
    use AuditsActions;

    public const STATUSES = ['active', 'inactive', 'on_leave'];

    public function index(Request $request): JsonResponse
    {
        $query = Teacher::with(['user', 'subject', 'classes'])
            ->orderByDesc('created_at');

        if ($request->filled('search')) {
            $term = '%' . strtolower(trim((string) $request->query('search'))) . '%';
            $query->whereHas('user', function ($q) use ($term) {
                $q->whereRaw('LOWER(name) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(email) LIKE ?', [$term]);
            });
        }
        if ($request->filled('subject_id')) {
            $query->where('subject_id', (int) $request->query('subject_id'));
        }
        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }

        $perPage = min(100, max(1, (int) $request->query('per_page', 20)));
        $paginator = $query->paginate($perPage);
        $paginator->getCollection()->transform(fn (Teacher $t) => PeoplePresenter::teacher($t));

        return response()->json(['success' => true, 'data' => $paginator]);
    }

    public function store(Request $request): JsonResponse
    {
        if (is_string($request->input('email'))) {
            $request->merge(['email' => strtolower(trim($request->input('email')))]);
        }

        // No unique:users,email rule here: an email left behind by a
        // deleted teacher (disabled role=teacher user, no profile)
        // is a rehire and must succeed. Every other collision is
        // rejected inside the transaction under a row lock, so the
        // check and the write cannot race.
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:255',
            'password' => 'nullable|string|min:10|max:72',
            'phone' => 'nullable|string|max:50',
            'qualification' => 'nullable|string|max:255',
            'subject_id' => 'nullable|integer|exists:subjects,id',
            'employment_date' => 'nullable|date',
            'status' => 'nullable|in:' . implode(',', self::STATUSES),
        ]);

        $actor = $request->user();
        $status = $validated['status'] ?? 'active';

        $teacher = DB::transaction(function () use ($validated, $actor, $status, $request) {
            $existing = User::whereRaw('LOWER(email) = ?', [$validated['email']])
                ->lockForUpdate()
                ->first();

            $rehired = false;
            if ($existing) {
                // Only the orphaned state delete leaves behind:
                // teacher role, disabled, no profile. An ACTIVE
                // teacher-role account with no profile is a live
                // account, not a rehire — converting it here would
                // reset its password and hijack it.
                $isOrphanedTeacherAccount = $existing->role === 'teacher'
                    && $existing->isDisabled()
                    && !Teacher::where('user_id', $existing->id)->exists();
                if (!$isOrphanedTeacherAccount) {
                    throw ValidationException::withMessages([
                        'email' => ['The email has already been taken.'],
                    ]);
                }

                // Rehire: reactivate/relink the same user row (audit
                // history and identity preserved). Password is ALWAYS
                // reset — supplied value, else unusable random so the
                // teacher must use password reset; a password from the
                // previous employment must never work again. Sessions
                // from before are revoked for the same reason.
                $rehired = true;
                $existing->update([
                    'name' => $validated['name'],
                    'password' => $validated['password'] ?? Str::random(64),
                    // Admin-provisioned: the admin vouches for the
                    // address (same as a fresh teacher account).
                    'email_verified_at' => now(),
                    'status' => $status === 'inactive' ? 'disabled' : 'active',
                ]);
                Session::where('user_id', $existing->id)->delete();
                // Reset/verify links from the previous employment
                // die at rehire, like the old password/sessions.
                $existing->invalidateAuthTokens();
                $user = $existing;
            } else {
                $user = User::create([
                    'name' => $validated['name'],
                    'email' => $validated['email'],
                    // Unusable random password when none supplied; see class doc.
                    'password' => $validated['password'] ?? Str::random(64),
                    'role' => 'teacher',
                    // Admin-provisioned account: the admin vouches for the
                    // address, so it is verified (otherwise a teacher with
                    // an admin-set password could never log in).
                    'email_verified_at' => now(),
                    'status' => $status === 'inactive' ? 'disabled' : 'active',
                ]);
            }

            $teacher = Teacher::create([
                'user_id' => $user->id,
                'phone' => $validated['phone'] ?? null,
                'qualification' => $validated['qualification'] ?? null,
                'subject_id' => $validated['subject_id'] ?? null,
                'employment_date' => $validated['employment_date'] ?? null,
                'status' => $status,
            ]);

            if ($rehired) {
                try {
                    AuditLog::create([
                        'user_id' => $actor?->id,
                        'action' => 'teacher.rehired',
                        'model_type' => Teacher::class,
                        'model_id' => $teacher->id,
                        'new_values' => [
                            'user_id' => $user->id,
                            'email' => $user->email,
                            'teacher_status' => $status,
                            'user_status' => $user->status,
                            'password_reset' => true,
                        ],
                        'ip_address' => $request->ip(),
                        'user_agent' => $request->userAgent(),
                    ]);
                } catch (\Throwable) {
                    // Auditing must never break the rehire itself
                    // (same policy as AdminUserController).
                }
            }

            return $teacher;
        });

        $teacher->load(['user', 'subject', 'classes']);

        return response()->json([
            'success' => true,
            'data' => PeoplePresenter::teacher($teacher),
        ], 201);
    }

    public function show(int $id): JsonResponse
    {
        $teacher = Teacher::with(['user', 'subject', 'classes'])->find($id);
        if (!$teacher) {
            return $this->notFound();
        }

        return response()->json([
            'success' => true,
            'data' => PeoplePresenter::teacher($teacher),
        ]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $teacher = Teacher::with('user')->find($id);
        if (!$teacher) {
            return $this->notFound();
        }

        if (is_string($request->input('email'))) {
            $request->merge(['email' => strtolower(trim($request->input('email')))]);
        }

        $validated = $request->validate([
            'name' => 'sometimes|string|max:255',
            'email' => [
                'sometimes', 'email', 'max:255',
                Rule::unique('users', 'email')->ignore($teacher->user_id),
            ],
            'phone' => 'nullable|string|max:50',
            'qualification' => 'nullable|string|max:255',
            'subject_id' => 'nullable|integer|exists:subjects,id',
            'employment_date' => 'nullable|date',
            'status' => 'nullable|in:' . implode(',', self::STATUSES),
        ]);

        $old = array_merge(
            $teacher->only(['phone', 'qualification', 'subject_id', 'employment_date', 'status']),
            ['name' => $teacher->user?->name, 'email' => $teacher->user?->email],
        );
        DB::transaction(function () use ($teacher, $validated) {
            if ($teacher->user && (isset($validated['name']) || isset($validated['email']))) {
                $teacher->user->update(array_filter([
                    'name' => $validated['name'] ?? null,
                    'email' => $validated['email'] ?? null,
                ], fn ($v) => $v !== null));
            }
            // Status sync is model-level (Teacher::booted /
            // User::booted): inactive disables the linked user and
            // revokes sessions; active/on_leave does NOT re-enable a
            // disabled user (admin user-enable only). Do not add
            // user-status writes here — that is how the two records
            // previously undid each other.
            $teacher->update(array_intersect_key($validated, array_flip([
                'phone', 'qualification', 'subject_id', 'employment_date', 'status',
            ])));
        });

        $this->auditAction($request, 'teacher.updated', $teacher, $old, $validated);
        $teacher->load(['user', 'subject', 'classes']);

        return response()->json([
            'success' => true,
            'data' => PeoplePresenter::teacher($teacher->fresh()),
        ]);
    }

    public function destroy(int $id): JsonResponse
    {
        $teacher = Teacher::find($id);
        if (!$teacher) {
            return $this->notFound();
        }

        $dependents = [];
        if ($teacher->classes()->exists()) {
            $dependents[] = 'classes (form teacher)';
        }
        if ($teacher->subjects()->exists()) {
            $dependents[] = 'subjects';
        }
        if ($dependents) {
            return response()->json([
                'success' => false,
                'message' => 'This teacher cannot be deleted because '
                    . implode(' and ', $dependents)
                    . ' reference them. Reassign those first, or set status to inactive.',
            ], 422);
        }

        // Teacher::deleted disables the linked user account and
        // revokes its sessions; the user row itself is kept.
        DB::transaction(fn () => $teacher->delete());

        return response()->json([
            'success' => true,
            'message' => 'Teacher deleted. The linked user account has been disabled.',
        ]);
    }

    private function notFound(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'Teacher not found.',
        ], 404);
    }
}
