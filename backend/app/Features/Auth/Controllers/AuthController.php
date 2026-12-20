<?php

namespace App\Features\Auth\Controllers;

use App\Features\Auth\Requests\LoginRequest;
use App\Features\Auth\Requests\RegisterRequest;
use App\Features\Auth\Services\AuthService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AuthController extends Controller
{
    public function __construct(
        private AuthService $authService
    ) {}

    /**
     * POST auth/login -> {success, token, user, session}
     * session = {idle_timeout_minutes, absolute_expires_at,
     * idle_expires_at, server_time} (ISO-8601). Unverified accounts
     * get 403 EMAIL_NOT_VERIFIED.
     */
    public function login(LoginRequest $request): JsonResponse
    {
        $result = $this->authService->login(
            $request->validated('email'),
            $request->validated('password'),
            $request->ip(),
            $request->userAgent()
        );

        if (!$result['success']) {
            $status = in_array($result['code'] ?? null, ['EMAIL_NOT_VERIFIED', 'ACCOUNT_DISABLED'], true) ? 403 : 401;

            return response()->json($result, $status);
        }

        return response()->json($result);
    }

    /**
     * POST auth/register -> {success, message}; sends verification mail.
     * No token is issued until the email address is verified.
     */
    public function register(RegisterRequest $request): JsonResponse
    {
        $result = $this->authService->register($request->validated());

        return response()->json($result, 201);
    }

    /**
     * POST auth/email/verify {email, token}
     */
    public function verifyEmail(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => 'required|email',
            'token' => 'required|string',
        ]);

        $result = $this->authService->verifyEmail($validated['email'], $validated['token']);

        return response()->json($result, $result['success'] ? 200 : 422);
    }

    /**
     * POST auth/email/resend {email} - generic response, no enumeration.
     */
    public function resendVerification(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => 'required|email',
        ]);

        return response()->json(
            $this->authService->resendVerification($validated['email'])
        );
    }

    /**
     * POST auth/password/forgot {email} - generic response, no enumeration.
     */
    public function forgotPassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => 'required|email',
        ]);

        return response()->json(
            $this->authService->requestPasswordReset($validated['email'])
        );
    }

    /**
     * POST auth/password/reset {email, token, password, password_confirmation}
     * Revokes all existing sessions on success.
     */
    public function resetPassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => 'required|email',
            'token' => 'required|string',
            'password' => 'required|string|min:10|max:72|confirmed',
        ]);

        $result = $this->authService->resetPassword(
            $validated['email'],
            $validated['token'],
            $validated['password']
        );

        return response()->json($result, $result['success'] ? 200 : 422);
    }

    /**
     * GET auth/me (bearer) -> {success, user, session}
     * session metadata as on login; idle_expires_at reflects the
     * stored last activity (stamped at most once a minute by the
     * bearer middleware, so it can lag real activity by <60s — the
     * safe direction for a logout warning).
     */
    public function me(Request $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'user' => $request->user(),
            'session' => $this->authService->sessionForRequest($request)?->metadata(),
        ]);
    }

    /**
     * GET auth/profile (bearer) — user plus parent profile fields
     * (phone/address/occupation live on the parents table).
     */
    public function profile(Request $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->presentProfile($request->user()),
        ]);
    }

    /**
     * PATCH auth/profile (bearer) — update own name and, for parents,
     * phone/address/occupation. Email is not changeable here (it is the
     * verified login identity).
     */
    public function updateProfile(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'phone' => 'sometimes|nullable|string|max:50',
            'address' => 'sometimes|nullable|string|max:1000',
            'occupation' => 'sometimes|nullable|string|max:255',
        ]);

        $user = $request->user();
        if (array_key_exists('name', $validated)) {
            $user->update(['name' => $validated['name']]);
        }

        $parentFields = array_intersect_key($validated, array_flip(['phone', 'address', 'occupation']));
        if ($parentFields !== []) {
            $parent = $user->parentProfile;
            if (!$parent && $user->role === 'parent') {
                $parent = $user->parentProfile()->create([]);
            }
            $parent?->update($parentFields);
        }

        return response()->json([
            'success' => true,
            'message' => 'Profile updated.',
            'data' => $this->presentProfile($user->fresh()),
        ]);
    }

    /**
     * POST auth/password/change (bearer) — requires the current password.
     * Other sessions are revoked; the current session stays signed in.
     */
    public function changePassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'current_password' => 'required|string',
            'password' => 'required|string|min:10|max:72|confirmed|different:current_password',
        ]);

        $user = $request->user();
        if (!\Illuminate\Support\Facades\Hash::check($validated['current_password'], $user->password)) {
            return response()->json([
                'success' => false,
                'message' => 'Your current password is incorrect.',
                'code' => 'CURRENT_PASSWORD_MISMATCH',
                'errors' => ['current_password' => ['Your current password is incorrect.']],
            ], 422);
        }

        $user->update(['password' => $validated['password']]);

        $header = $request->header('Authorization', '');
        $currentTokenHash = str_starts_with($header, 'Bearer ')
            ? hash('sha256', substr($header, 7))
            : null;

        \App\Models\Session::where('user_id', $user->id)
            ->when($currentTokenHash, fn ($q) => $q->where('token_hash', '!=', $currentTokenHash))
            ->delete();

        try {
            \App\Models\AuditLog::create([
                'user_id' => $user->id,
                'action' => 'auth.password_changed',
                'model_type' => \App\Models\User::class,
                'model_id' => $user->id,
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        } catch (\Throwable) {
            // Auditing must never break the password change itself.
        }

        return response()->json([
            'success' => true,
            'message' => 'Password changed. Other sessions have been signed out.',
        ]);
    }

    private function presentProfile(\App\Models\User $user): array
    {
        $parent = $user->parentProfile;

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role,
            'phone' => $parent?->phone,
            'address' => $parent?->address,
            'occupation' => $parent?->occupation,
        ];
    }

    /**
     * POST auth/logout (bearer)
     */
    public function logout(Request $request): JsonResponse
    {
        $this->authService->logout($request);

        return response()->json([
            'success' => true,
            'message' => 'Logged out successfully.',
        ]);
    }

    /**
     * POST auth/refresh (bearer) -> {success, token, user, session}
     * Moves the idle deadline; never extends past the absolute cap.
     */
    public function refresh(Request $request): JsonResponse
    {
        $result = $this->authService->refresh($request);

        if (!$result['success']) {
            return response()->json($result, 401);
        }

        return response()->json($result);
    }
}
