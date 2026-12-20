<?php

namespace App\Features\Auth\Controllers;

use App\Features\Auth\Services\AuthService;
use App\Http\Controllers\Controller;
use App\Support\ListQuery;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Officer provisioning (super_admin / school_admin, route-enforced —
 * the same RBAC as the existing admin user disable/enable endpoints).
 *
 * Only the two officer roles can be created or assigned here; this
 * endpoint can never mint or promote an admin. New accounts get an
 * unusable random password and are activated through the existing
 * verification + password-set email flow (AuthService::
 * sendAccountSetupEmails) — no plaintext credential is ever shown or
 * emailed. Disable/enable reuses admin/users/{id}/disable|enable.
 * Every mutation is audited.
 */
class OfficerController extends Controller
{
    public const OFFICER_ROLES = ['admissions_officer', 'finance_officer'];

    public function __construct(private AuthService $auth)
    {
    }

    /** Officer accounts; ?search (name/email), ?role, ?status. */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'role' => 'nullable|in:' . implode(',', self::OFFICER_ROLES),
            'status' => 'nullable|in:active,disabled',
        ]);

        $query = User::whereIn('role', self::OFFICER_ROLES)->orderBy('name');
        if ($request->filled('role')) {
            $query->where('role', $request->query('role'));
        }
        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }
        if ($request->filled('search')) {
            $term = '%' . strtolower(trim((string) $request->query('search'))) . '%';
            $query->where(fn ($q) => $q
                ->whereRaw('LOWER(name) LIKE ?', [$term])
                ->orWhereRaw('LOWER(email) LIKE ?', [$term]));
        }

        return response()->json([
            'success' => true,
            // Legacy default: full array. ?per_page/?page: paginator.
            'data' => ListQuery::run($query, $request, 1000, fn (User $u) => $this->present($u)),
        ]);
    }

    /** Create an officer account and email the setup links. */
    public function store(Request $request): JsonResponse
    {
        // Normalize before validation so the unique check is
        // case-insensitive on PostgreSQL as well as SQLite (the User
        // mutator lowercases on write).
        if (is_string($request->input('email'))) {
            $request->merge(['email' => strtolower(trim($request->input('email')))]);
        }

        $validated = $request->validate([
            'name' => 'required|string|max:150',
            'email' => 'required|email|max:255|unique:users,email',
            'role' => 'required|in:' . implode(',', self::OFFICER_ROLES),
        ]);

        $officer = DB::transaction(function () use ($request, $validated) {
            $officer = User::create([
                'name' => trim($validated['name']),
                'email' => $validated['email'],
                // Unusable until the officer sets their own password
                // via the emailed password-set link.
                'password' => Hash::make(Str::random(64)),
                'role' => $validated['role'],
                'status' => 'active',
                'email_verified_at' => null,
            ]);
            $this->audit($request, 'officer.created', $officer, null, [
                'role' => $officer->role,
                'email' => $officer->email,
            ]);

            return $officer;
        });

        $this->auth->sendAccountSetupEmails($officer);

        return response()->json([
            'success' => true,
            'message' => 'Officer account created. Verification and password-set links have been emailed to them.',
            'data' => $this->present($officer),
        ], 201);
    }

    /**
     * Reassign an officer between the two officer roles (and/or rename).
     * Targets that are not officers are 404 — this endpoint cannot
     * touch admin/parent/teacher accounts.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'sometimes|string|max:150',
            'role' => 'sometimes|in:' . implode(',', self::OFFICER_ROLES),
        ]);

        $result = DB::transaction(function () use ($request, $id, $validated) {
            $officer = User::whereKey($id)
                ->whereIn('role', self::OFFICER_ROLES)
                ->lockForUpdate()
                ->first();
            if (!$officer) {
                return null;
            }

            $old = ['name' => $officer->name, 'role' => $officer->role];
            if (array_key_exists('name', $validated)) {
                $validated['name'] = trim($validated['name']);
            }
            $officer->update($validated);
            $this->audit($request, 'officer.updated', $officer, $old, [
                'name' => $officer->name,
                'role' => $officer->role,
            ]);

            return $officer->fresh();
        });

        if (!$result) {
            return $this->notFound();
        }

        return response()->json(['success' => true, 'data' => $this->present($result)]);
    }

    /** Re-send verification + password-set links to an officer. */
    public function resendSetup(Request $request, int $id): JsonResponse
    {
        $officer = User::whereKey($id)
            ->whereIn('role', self::OFFICER_ROLES)
            ->first();
        if (!$officer) {
            return $this->notFound();
        }
        if ($officer->isDisabled()) {
            return response()->json([
                'success' => false,
                'message' => 'This account is disabled. Enable it before re-sending setup links.',
            ], 422);
        }

        $this->auth->sendAccountSetupEmails($officer);
        $this->audit($request, 'officer.setup_resent', $officer, null, [
            'role' => $officer->role,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Setup links re-sent. The password-set link expires in 60 minutes; after that the officer can use “Forgot password”.',
            'data' => $this->present($officer),
        ]);
    }

    private function present(User $u): array
    {
        return [
            'id' => $u->id,
            'name' => $u->name,
            'email' => $u->email,
            'role' => $u->role,
            'status' => $u->status ?? 'active',
            'email_verified' => $u->email_verified_at !== null,
            'created_at' => $u->created_at?->toIso8601String(),
        ];
    }

    private function audit(Request $request, string $action, User $officer, ?array $old, array $new): void
    {
        try {
            AuditLog::create([
                'user_id' => $request->user()->id,
                'action' => $action,
                'model_type' => User::class,
                'model_id' => $officer->id,
                'old_values' => $old,
                'new_values' => $new,
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        } catch (\Throwable) {
        }
    }

    private function notFound(): JsonResponse
    {
        return response()->json(['success' => false, 'message' => 'Officer not found.'], 404);
    }
}
