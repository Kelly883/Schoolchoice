<?php

namespace Tests\Feature;

use App\Mail\ResetPasswordMail;
use App\Mail\VerifyEmailMail;
use App\Models\Session;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class AuthFlowTest extends TestCase
{
    private function registerUser(string $email = 'parent@example.com', string $password = 'password123'): void
    {
        $this->postJson('/api/v1/auth/register', [
            'name' => 'Test Parent',
            'email' => $email,
            'password' => $password,
            'password_confirmation' => $password,
        ])->assertCreated();
    }

    private function tokenFromMail(string $mailableClass, string $urlProperty): string
    {
        $token = null;

        Mail::assertQueued($mailableClass, function ($mail) use (&$token, $urlProperty) {
            parse_str((string) parse_url($mail->{$urlProperty}, PHP_URL_QUERY), $query);
            $token = $query['token'] ?? null;

            return true;
        });

        $this->assertNotEmpty($token, 'Mail link did not contain a token.');

        return $token;
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function register_sends_verification_mail_and_issues_no_token_then_verify_then_login(): void
    {
        Mail::fake();

        $response = $this->postJson('/api/v1/auth/register', [
            'name' => 'Test Parent',
            'email' => 'Parent@Example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'role' => 'parent',
        ]);

        $response->assertCreated();
        $response->assertJsonPath('success', true);
        $response->assertJsonMissingPath('token');

        $user = User::where('email', 'parent@example.com')->first();
        $this->assertNotNull($user);
        $this->assertNull($user->email_verified_at);

        Mail::assertQueued(VerifyEmailMail::class, function ($mail) {
            return $mail->hasTo('parent@example.com')
                && str_starts_with($mail->verificationUrl, 'http://localhost:3000/verify-email?')
                && str_contains($mail->verificationUrl, 'email=parent%40example.com');
        });

        $token = $this->tokenFromMail(VerifyEmailMail::class, 'verificationUrl');

        // Only the hash is stored at rest.
        $stored = DB::table('email_verification_tokens')->where('email', 'parent@example.com')->first();
        $this->assertNotNull($stored);
        $this->assertSame(hash('sha256', $token), $stored->token);
        $this->assertNotSame($token, $stored->token);

        // Login is gated until verified.
        $this->postJson('/api/v1/auth/login', [
            'email' => 'parent@example.com',
            'password' => 'password123',
        ])->assertForbidden()->assertJsonPath('code', 'EMAIL_NOT_VERIFIED');

        // Verify, then login works.
        $this->postJson('/api/v1/auth/email/verify', [
            'email' => 'parent@example.com',
            'token' => $token,
        ])->assertOk()->assertJsonPath('success', true);

        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->assertDatabaseMissing('email_verification_tokens', ['email' => 'parent@example.com']);

        $login = $this->postJson('/api/v1/auth/login', [
            'email' => 'parent@example.com',
            'password' => 'password123',
        ]);
        $login->assertOk();
        $login->assertJsonStructure(['success', 'token', 'user']);

        $this->withHeader('Authorization', 'Bearer ' . $login->json('token'))
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('user.email', 'parent@example.com');

        // Token reuse is rejected (single-use).
        $this->postJson('/api/v1/auth/email/verify', [
            'email' => 'parent@example.com',
            'token' => $token,
        ])->assertUnprocessable()->assertJsonPath('code', 'INVALID_TOKEN');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function register_rejects_role_escalation(): void
    {
        Mail::fake();

        foreach (['super_admin', 'school_admin', 'teacher', 'finance_officer'] as $role) {
            $this->postJson('/api/v1/auth/register', [
                'name' => 'Attacker',
                'email' => $role . '@example.com',
                'password' => 'password123',
                'password_confirmation' => 'password123',
                'role' => $role,
            ])->assertUnprocessable();
        }

        $this->assertDatabaseMissing('users', ['role' => 'super_admin']);
        Mail::assertNothingSent();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function unverified_user_cannot_login(): void
    {
        User::create([
            'name' => 'Unverified',
            'email' => 'unverified@example.com',
            'password' => Hash::make('password123'),
            'role' => 'parent',
            'email_verified_at' => null,
        ]);

        $this->postJson('/api/v1/auth/login', [
            'email' => 'unverified@example.com',
            'password' => 'password123',
        ])->assertForbidden()
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'EMAIL_NOT_VERIFIED');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function verification_token_expiry_and_wrong_token_are_rejected(): void
    {
        Mail::fake();
        $this->registerUser();
        $token = $this->tokenFromMail(VerifyEmailMail::class, 'verificationUrl');

        $this->postJson('/api/v1/auth/email/verify', [
            'email' => 'parent@example.com',
            'token' => Str::random(64),
        ])->assertUnprocessable();

        DB::table('email_verification_tokens')
            ->where('email', 'parent@example.com')
            ->update(['expires_at' => now()->subMinute()]);

        $this->postJson('/api/v1/auth/email/verify', [
            'email' => 'parent@example.com',
            'token' => $token,
        ])->assertUnprocessable()->assertJsonPath('code', 'INVALID_TOKEN');

        $this->assertNull(User::where('email', 'parent@example.com')->first()->email_verified_at);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function resend_is_generic_and_invalidates_previous_token(): void
    {
        Mail::fake();
        $this->registerUser();
        $oldToken = $this->tokenFromMail(VerifyEmailMail::class, 'verificationUrl');

        // Unknown address: same generic success, no mail.
        $unknown = $this->postJson('/api/v1/auth/email/resend', ['email' => 'nobody@example.com']);
        $unknown->assertOk()->assertJsonPath('success', true);
        Mail::assertQueued(VerifyEmailMail::class, 1);

        // Known unverified address: identical message, new mail/token.
        $known = $this->postJson('/api/v1/auth/email/resend', ['email' => 'parent@example.com']);
        $known->assertOk();
        $this->assertSame($unknown->json('message'), $known->json('message'));
        Mail::assertQueued(VerifyEmailMail::class, 2);

        // The previous token no longer works.
        $this->postJson('/api/v1/auth/email/verify', [
            'email' => 'parent@example.com',
            'token' => $oldToken,
        ])->assertUnprocessable();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function resend_is_throttled(): void
    {
        Mail::fake();

        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/api/v1/auth/email/resend', ['email' => 'parent@example.com'])
                ->assertOk();
        }

        $this->postJson('/api/v1/auth/email/resend', ['email' => 'parent@example.com'])
            ->assertStatus(429)
            ->assertJsonPath('code', 'TOO_MANY_REQUESTS');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function forgot_password_requires_email_and_is_generic(): void
    {
        Mail::fake();

        // Missing email is a validation error, not a 500.
        $this->postJson('/api/v1/auth/password/forgot', [])->assertUnprocessable();
        $this->postJson('/api/v1/auth/password/forgot', ['email' => 'not-an-email'])
            ->assertUnprocessable();

        $unknown = $this->postJson('/api/v1/auth/password/forgot', ['email' => 'nobody@example.com']);
        $unknown->assertOk()->assertJsonPath('success', true);
        Mail::assertNothingSent();

        User::factory()->create(['email' => 'known@example.com']);

        $known = $this->postJson('/api/v1/auth/password/forgot', ['email' => 'known@example.com']);
        $known->assertOk();
        $this->assertSame($unknown->json('message'), $known->json('message'));

        Mail::assertQueued(ResetPasswordMail::class, function ($mail) {
            return $mail->hasTo('known@example.com')
                && str_starts_with($mail->resetUrl, 'http://localhost:3000/reset-password?');
        });
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function password_reset_completes_revokes_sessions_and_token_is_single_use(): void
    {
        Mail::fake();

        $user = User::create([
            'name' => 'Reset User',
            'email' => 'reset@example.com',
            'password' => Hash::make('oldpassword1'),
            'role' => 'parent',
            'email_verified_at' => now(),
        ]);

        // Existing bearer session.
        $sessionToken = Str::random(64);
        Session::create([
            'user_id' => $user->id,
            'token_hash' => hash('sha256', $sessionToken),
            'ip_address' => '127.0.0.1',
            'user_agent' => 'Test',
            'last_activity_at' => now(),
            'expires_at' => now()->addMinutes(480),
        ]);

        $this->withHeader('Authorization', 'Bearer ' . $sessionToken)
            ->getJson('/api/v1/auth/me')->assertOk();

        $this->postJson('/api/v1/auth/password/forgot', ['email' => 'reset@example.com'])
            ->assertOk();
        $token = $this->tokenFromMail(ResetPasswordMail::class, 'resetUrl');

        $stored = DB::table('password_reset_tokens')->where('email', 'reset@example.com')->first();
        $this->assertSame(hash('sha256', $token), $stored->token);

        $this->postJson('/api/v1/auth/password/reset', [
            'email' => 'reset@example.com',
            'token' => $token,
            'password' => 'newpassword1',
            'password_confirmation' => 'newpassword1',
        ])->assertOk()->assertJsonPath('success', true);

        // All sessions revoked.
        $this->assertDatabaseMissing('sessions', ['user_id' => $user->id]);
        $this->withHeader('Authorization', 'Bearer ' . $sessionToken)
            ->getJson('/api/v1/auth/me')->assertUnauthorized();

        // Old password rejected, new password works.
        $this->postJson('/api/v1/auth/login', [
            'email' => 'reset@example.com',
            'password' => 'oldpassword1',
        ])->assertUnauthorized();

        $this->postJson('/api/v1/auth/login', [
            'email' => 'reset@example.com',
            'password' => 'newpassword1',
        ])->assertOk()->assertJsonStructure(['success', 'token', 'user']);

        // Token reuse rejected.
        $this->postJson('/api/v1/auth/password/reset', [
            'email' => 'reset@example.com',
            'token' => $token,
            'password' => 'anotherpass1',
            'password_confirmation' => 'anotherpass1',
        ])->assertUnprocessable()->assertJsonPath('code', 'INVALID_TOKEN');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function expired_reset_token_is_rejected(): void
    {
        Mail::fake();
        User::factory()->create(['email' => 'expire@example.com']);

        $this->postJson('/api/v1/auth/password/forgot', ['email' => 'expire@example.com'])
            ->assertOk();
        $token = $this->tokenFromMail(ResetPasswordMail::class, 'resetUrl');

        DB::table('password_reset_tokens')
            ->where('email', 'expire@example.com')
            ->update(['expires_at' => now()->subMinute()]);

        $this->postJson('/api/v1/auth/password/reset', [
            'email' => 'expire@example.com',
            'token' => $token,
            'password' => 'newpassword1',
            'password_confirmation' => 'newpassword1',
        ])->assertUnprocessable()->assertJsonPath('code', 'INVALID_TOKEN');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function login_is_throttled(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/auth/login', [
                'email' => 'brute@example.com',
                'password' => 'wrongpassword',
            ])->assertUnauthorized();
        }

        $this->postJson('/api/v1/auth/login', [
            'email' => 'brute@example.com',
            'password' => 'wrongpassword',
        ])->assertStatus(429)->assertJsonPath('code', 'TOO_MANY_REQUESTS');
    }
}
