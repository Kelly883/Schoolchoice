<?php

namespace App\Features\Auth\Controllers;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Session;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Account disablement (super_admin / school_admin only, route-enforced).
 * Disabling revokes every bearer session immediately; the bearer
 * middleware and login also reject disabled accounts, so a token issued
 * before disablement is useless. An admin cannot disable themselves,
 * and the last active super_admin cannot be disabled (lockout guard).
 *
 * Teacher sync is model-level (User::booted): disabling a teacher's
 * user forces the teacher record inactive; enabling here is the ONLY
 * path that re-enables a disabled teacher account (flipping the
 * teacher record to active does not), and it restores an inactive
 * teacher to active. The response carries `teacher_status` (null
 * when the user has no teacher profile) so the synced state is
 * visible to the caller.
 */
class AdminUserController extends Controller
{
    public function disable(Request $request, int $id): JsonResponse
    {
        return $this->setStatus($request, $id, 'disabled');
    }

    public function enable(Request $request, int $id): JsonResponse
    {
        return $this->setStatus($request, $id, 'active');
    }

    private function setStatus(Request $request, int $id, string $status): JsonResponse
    {
        $actor = $request->user();

        $result = DB::transaction(function () use ($actor, $id, $status) {
            $user = User::whereKey($id)->lockForUpdate()->first();
            if (!$user) {
                return [404, 'User not found.'];
            }

            if ($status === 'disabled') {
                if ((int) $user->id === (int) $actor->id) {
                    return [422, 'You cannot disable your own account.'];
                }

                if ($user->role === 'super_admin' && $actor->role !== 'super_admin') {
                    return [403, 'Only a super admin can disable a super admin account.'];
                }

                if ($user->role === 'super_admin'
                    && User::where('role', 'super_admin')
                        ->where('status', 'active')
                        ->whereKeyNot($user->id)
                        ->lockForUpdate()
                        ->pluck('id')
                        ->isEmpty()) {
                    return [422, 'Cannot disable the last active super admin.'];
                }
            }

            $user->update(['status' => $status]);

            if ($status === 'disabled') {
                Session::where('user_id', $user->id)->delete();
            }

            try {
                AuditLog::create([
                    'user_id' => $actor->id,
                    'action' => $status === 'disabled' ? 'user.disabled' : 'user.enabled',
                    'model_type' => User::class,
                    'model_id' => $user->id,
                    'new_values' => ['status' => $status, 'role' => $user->role],
                    'ip_address' => request()?->ip(),
                    'user_agent' => request()?->userAgent(),
                ]);
            } catch (\Throwable) {
            }

            return [200, $user->fresh()];
        });

        if ($result[0] !== 200) {
            return response()->json(['success' => false, 'message' => $result[1]], $result[0]);
        }

        $user = $result[1];

        return response()->json([
            'success' => true,
            'message' => $status === 'disabled' ? 'Account disabled.' : 'Account enabled.',
            'data' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role,
                'status' => $user->status,
                'teacher_status' => $user->teacher()->value('status'),
            ],
        ]);
    }
}
