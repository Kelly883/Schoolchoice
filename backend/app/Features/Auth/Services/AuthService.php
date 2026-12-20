<?php

namespace App\Features\Auth\Services;

use App\Mail\ResetPasswordMail;
use App\Mail\VerifyEmailMail;
use App\Models\Session;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class AuthService
{
    /** Email-verification tokens live for 24 hours. */
    private const VERIFY_TOKEN_TTL_HOURS = 24;

    /** Password-reset tokens live for 60 minutes. */
    private const RESET_TOKEN_TTL_MINUTES = 60;

    /**
     * Pre-computed bcrypt hash checked when the email is unknown, so
     * login timing does not reveal whether an account exists.
     */
    private const DUMMY_HASH = '$2y$12$kFDx.920a2jnrXttIJmc5.5eu061zSm9YEcik4cT4FgRTpHXxHH5e';

    /**
     * Login a verified user and create a bearer session.
     */
    public function login(string $email, string $password, ?string $ip, ?string $userAgent): array
    {
        $user = User::where('email', $this->normalizeEmail($email))->first();

        // Always run a bcrypt check (dummy hash for unknown emails) so
        // response timing cannot enumerate registered addresses.
        $passwordOk = Hash::check($password, $user?->password ?? self::DUMMY_HASH);

        if (!$user || !$passwordOk) {
            return [
                'success' => false,
                'message' => 'Invalid email or password.',
                'code' => 'INVALID_CREDENTIALS',
            ];
        }

        if ($user->isDisabled()) {
            return [
                'success' => false,
                'message' => 'This account has been disabled. Please contact the school office.',
                'code' => 'ACCOUNT_DISABLED',
            ];
        }

        if (!$user->email_verified_at) {
            return [
                'success' => false,
                'message' => 'Please verify your email before logging in.',
                'code' => 'EMAIL_NOT_VERIFIED',
            ];
        }

        [$token, $session] = $this->createSession($user, $ip, $userAgent);

        return [
            'success' => true,
            'token' => $token,
            'user' => $user,
            'session' => $session->metadata(),
        ];
    }

    /**
     * Register a new (unverified) user and email a verification link.
     * No token is issued until the email address is verified.
     */
    public function register(array $data): array
    {
        // Defence in depth: no reset/verify token issued to a
        // previous account with this address may survive onto the
        // new account (delete/disable already invalidate them).
        User::invalidateAuthTokensForEmail($this->normalizeEmail($data['email']));

        $user = User::create([
            'name' => $data['name'],
            'email' => $this->normalizeEmail($data['email']),
            'password' => $data['password'],
            'role' => $data['role'] ?? 'parent',
            'email_verified_at' => null,
        ]);

        $this->sendVerificationEmail($user);

        return [
            'success' => true,
            'message' => 'Registration successful. Please check your email to verify your account.',
        ];
    }

    /**
     * Verify an email address from the emailed token. Single-use.
     */
    public function verifyEmail(string $email, string $token): array
    {
        $email = $this->normalizeEmail($email);
        $user = User::where('email', $email)->first();
        if ($user?->isDisabled()) {
            $user->invalidateAuthTokens();
        }

        if (!$user || $user->isDisabled()
            || !$this->consumeToken('email_verification_tokens', $email, $token)) {
            return [
                'success' => false,
                'message' => 'This verification link is invalid or has expired. Please request a new one.',
                'code' => 'INVALID_TOKEN',
            ];
        }

        if (!$user->email_verified_at) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }

        return [
            'success' => true,
            'message' => 'Email verified successfully. You can now log in.',
        ];
    }

    /**
     * Resend the verification email. Always reports success so the
     * endpoint cannot be used to enumerate registered addresses.
     */
    public function resendVerification(string $email): array
    {
        $user = User::where('email', $this->normalizeEmail($email))->first();

        if ($user && !$user->isDisabled() && !$user->email_verified_at) {
            $this->sendVerificationEmail($user);
        }

        return [
            'success' => true,
            'message' => 'If that email address is registered and not yet verified, a verification link has been sent.',
        ];
    }

    /**
     * Request a password reset. Always reports success so the endpoint
     * cannot be used to enumerate registered addresses.
     */
    public function requestPasswordReset(string $email): array
    {
        $user = User::where('email', $this->normalizeEmail($email))->first();

        // Disabled accounts get no new reset link (generic response
        // either way): credentials must not change while disabled.
        if ($user && !$user->isDisabled()) {
            $token = $this->issueToken(
                'password_reset_tokens',
                $user->email,
                now()->addMinutes(self::RESET_TOKEN_TTL_MINUTES)
            );

            $url = $this->frontendUrl('/reset-password', $user->email, $token);

            $this->sendMail($user, new ResetPasswordMail($user->name, $url), 'password reset');
        }

        return [
            'success' => true,
            'message' => 'If the email exists, a reset link has been sent.',
        ];
    }

    /**
     * Complete a password reset from the emailed token. Single-use, and
     * every existing bearer session for the user is revoked.
     */
    public function resetPassword(string $email, string $token, string $password): array
    {
        $email = $this->normalizeEmail($email);
        $user = User::where('email', $email)->first();
        if ($user?->isDisabled()) {
            $user->invalidateAuthTokens();
        }

        if (!$user || $user->isDisabled()
            || !$this->consumeToken('password_reset_tokens', $email, $token)) {
            return [
                'success' => false,
                'message' => 'This password reset link is invalid or has expired. Please request a new one.',
                'code' => 'INVALID_TOKEN',
            ];
        }

        $user->forceFill(['password' => Hash::make($password)])->save();

        // Revoke all sessions: anyone holding an old token is signed out.
        Session::where('user_id', $user->id)->delete();

        return [
            'success' => true,
            'message' => 'Password reset successfully. Please log in with your new password.',
        ];
    }

    /**
     * Logout the user by deleting their session.
     */
    public function logout(Request $request): void
    {
        $token = $this->extractToken($request);

        if ($token) {
            Session::where('token_hash', hash('sha256', $token))->delete();
        }
    }

    /**
     * Refresh the session: activity is stamped now, which moves the
     * idle deadline, but the absolute cap (created_at + absolute
     * timeout) NEVER moves — refresh cannot extend a session beyond
     * it. The bearer middleware has already enforced idle/absolute
     * timeouts before this runs; the checks are repeated here so the
     * service is correct even if called without the middleware.
     */
    public function refresh(Request $request): array
    {
        $token = $this->extractToken($request);

        if (!$token) {
            return [
                'success' => false,
                'message' => 'No token provided.',
                'code' => 'UNAUTHENTICATED',
            ];
        }

        $session = Session::where('token_hash', hash('sha256', $token))->first();

        if (!$session) {
            return [
                'success' => false,
                'message' => 'Invalid token.',
                'code' => 'UNAUTHENTICATED',
            ];
        }

        $now = now();
        if ($now->gte($session->absoluteExpiresAt())
            || $now->gte($session->idleExpiresAt())) {
            $session->delete();

            return [
                'success' => false,
                'message' => 'Session expired.',
                'code' => 'SESSION_EXPIRED',
            ];
        }

        $session->update([
            'last_activity_at' => $now,
            // Pin expires_at to the absolute cap (clamping any legacy
            // value that refresh previously pushed beyond it).
            'expires_at' => $session->absoluteExpiresAt(),
        ]);

        return [
            'success' => true,
            'token' => $token,
            'user' => $session->user,
            'session' => $session->fresh()->metadata(),
        ];
    }

    /**
     * The bearer session for the current request (attached by
     * BearerTokenAuth; falls back to a token-hash lookup).
     */
    public function sessionForRequest(Request $request): ?Session
    {
        $session = $request->attributes->get('auth_session');
        if ($session instanceof Session) {
            return $session;
        }

        $token = $this->extractToken($request);

        return $token
            ? Session::where('token_hash', hash('sha256', $token))->first()
            : null;
    }

    /**
     * Account-setup emails for an account created on the user's behalf
     * (enrollment conversion): a verification link AND a password-set
     * (reset) link, so no plaintext password is ever emailed. Both use
     * the existing single-use token flows; if either expires the user
     * can re-request it via the public resend/forgot endpoints.
     */
    public function sendAccountSetupEmails(User $user): void
    {
        if (!$user->email_verified_at) {
            $this->sendVerificationEmail($user);
        }
        $token = $this->issueToken(
            'password_reset_tokens',
            $user->email,
            now()->addMinutes(self::RESET_TOKEN_TTL_MINUTES)
        );
        $url = $this->frontendUrl('/reset-password', $user->email, $token);
        $this->sendMail($user, new ResetPasswordMail($user->name, $url), 'account setup password-set');
    }

    private function sendVerificationEmail(User $user): void
    {
        $token = $this->issueToken(
            'email_verification_tokens',
            $user->email,
            now()->addHours(self::VERIFY_TOKEN_TTL_HOURS)
        );

        $url = $this->frontendUrl('/verify-email', $user->email, $token);

        $this->sendMail($user, new VerifyEmailMail($user->name, $url), 'email verification');
    }

    /**
     * Mail failures are logged, not surfaced: registration/resend/forgot
     * must not half-fail or leak whether an address exists. The user can
     * always request a fresh link via the resend/forgot endpoints.
     */
    private function sendMail(User $user, object $mailable, string $purpose): void
    {
        try {
            Mail::to($user->email)->send($mailable);
        } catch (\Throwable $e) {
            Log::error("Failed to send {$purpose} email", [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Issue a plain token, storing only its SHA-256 hash. One row per
     * email, so a newly issued token invalidates any previous one.
     */
    private function issueToken(string $table, string $email, Carbon $expiresAt): string
    {
        $token = Str::random(64);

        DB::table($table)->updateOrInsert(
            ['email' => $email],
            [
                'token' => hash('sha256', $token),
                'expires_at' => $expiresAt,
                'created_at' => now(),
            ]
        );

        return $token;
    }

    /**
     * Validate and consume a token: correct hash, unexpired, deleted on
     * use (and deleted when found expired).
     */
    private function consumeToken(string $table, string $email, string $token): bool
    {
        $record = DB::table($table)->where('email', $email)->first();

        if (!$record) {
            return false;
        }

        if (!$record->expires_at || Carbon::parse($record->expires_at)->isPast()) {
            DB::table($table)->where('email', $email)->delete();

            return false;
        }

        if (!hash_equals($record->token, hash('sha256', $token))) {
            return false;
        }

        DB::table($table)->where('email', $email)->delete();

        return true;
    }

    private function frontendUrl(string $path, string $email, string $token): string
    {
        $base = rtrim((string) config('app.frontend_url', 'http://localhost:3000'), '/');

        return $base . $path . '?' . http_build_query([
            'email' => $email,
            'token' => $token,
        ]);
    }

    private function normalizeEmail(string $email): string
    {
        return strtolower(trim($email));
    }

    /**
     * Create a new bearer session for a user.
     *
     * @return array{0: string, 1: Session} plain token + session row
     */
    private function createSession(User $user, ?string $ip, ?string $userAgent): array
    {
        $token = Str::random(64);
        $now = now();

        $session = Session::create([
            'user_id' => $user->id,
            'token_hash' => hash('sha256', $token),
            'ip_address' => $ip,
            'user_agent' => $userAgent,
            'last_activity_at' => $now,
            'expires_at' => $now->copy()->addMinutes(Session::absoluteTimeoutMinutes()),
        ]);

        return [$token, $session];
    }

    private function extractToken(Request $request): ?string
    {
        $header = $request->header('Authorization', '');

        if (str_starts_with($header, 'Bearer ')) {
            return substr($header, 7);
        }

        return null;
    }
}
