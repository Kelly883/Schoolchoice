<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\Session;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Break-glass super-admin recovery:
 *
 *   ADMIN_RECOVERY_PASSWORD='…' php artisan admin:recover admin@example.com
 *
 * Creates the account if missing, otherwise resets it: role forced
 * to super_admin, account re-enabled, email marked verified, password
 * replaced, ALL bearer sessions and password-reset/verification
 * tokens revoked, and an audit entry written.
 *
 * The password comes only from the ADMIN_RECOVERY_PASSWORD env var
 * (config/auth.php `recovery_password`) — never a CLI argument, so
 * it cannot land in shell history or the process list. Remove the
 * env var immediately after recovery.
 */
class AdminRecoverCommand extends Command
{
    protected $signature = 'admin:recover
        {email : Email of the super admin to create or reset}
        {--name= : Display name, used only when creating the account}
        {--force : Skip the confirmation prompt}';

    protected $description = 'Create or reset a super admin (password from ADMIN_RECOVERY_PASSWORD env only)';

    /** Refused outright, however they are padded/cased. */
    private const WEAK_PASSWORDS = [
        'password', 'password123', 'password1234', 'admin123', 'admin1234',
        'admin12345', 'changeme', 'changeme123', 'letmein123', 'school123',
        'superadmin', 'qwerty123', '1234567890', '12345678901',
    ];

    public function handle(): int
    {
        $email = strtolower(trim((string) $this->argument('email')));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error('Invalid email address.');

            return self::FAILURE;
        }

        $password = config('auth.recovery_password') ?: env('ADMIN_RECOVERY_PASSWORD');
        if (!is_string($password) || $password === '') {
            $this->error(
                'ADMIN_RECOVERY_PASSWORD is not set. Set it in the environment '
                . '(never pass the password as an argument), re-run, then remove it.'
            );

            return self::FAILURE;
        }

        $weakReason = $this->weakPasswordReason($password, $email);
        if ($weakReason !== null) {
            $this->error('Refusing weak ADMIN_RECOVERY_PASSWORD: ' . $weakReason);

            return self::FAILURE;
        }

        $existing = User::where('email', $email)->first();

        if (!$this->option('force')) {
            $action = $existing
                ? "RESET the existing account {$email} (current role: {$existing->role}) to super_admin, replace its password, and revoke all its sessions"
                : "CREATE a new super_admin account for {$email}";
            if (!$this->confirm("This will {$action}. Continue?")) {
                $this->info('Aborted; nothing changed.');

                return self::FAILURE;
            }
        }

        $oldValues = $existing
            ? ['role' => $existing->role, 'status' => $existing->status]
            : null;

        $created = DB::transaction(function () use ($email, $password, $existing, $oldValues) {
            if ($existing) {
                $existing->forceFill([
                    'role' => 'super_admin',
                    'status' => 'active',
                    'password' => Hash::make($password),
                    'email_verified_at' => $existing->email_verified_at ?? now(),
                ])->save();
                $user = $existing;
                $created = false;
            } else {
                $name = trim((string) $this->option('name'));
                $user = User::create([
                    'name' => $name !== '' ? $name : 'Super Admin',
                    'email' => $email,
                    'password' => Hash::make($password),
                    'role' => 'super_admin',
                    'status' => 'active',
                    'email_verified_at' => now(),
                ]);
                $created = true;
            }

            // Every existing credential path dies with the recovery:
            // bearer sessions plus reset/verification tokens.
            Session::where('user_id', $user->id)->delete();
            User::invalidateAuthTokensForEmail($email);

            AuditLog::create([
                'user_id' => $user->id,
                'action' => 'admin.recovered',
                'model_type' => User::class,
                'model_id' => $user->id,
                'old_values' => $oldValues,
                'new_values' => ['role' => 'super_admin', 'status' => 'active', 'created' => $created],
                'ip_address' => null,
                'user_agent' => 'artisan admin:recover',
            ]);

            return $created;
        });

        $this->info(($created ? 'Super admin created' : 'Super admin reset') . " for {$email}. All sessions and reset tokens revoked.");
        $this->warn('Remove ADMIN_RECOVERY_PASSWORD from the environment now.');

        return self::SUCCESS;
    }

    private function weakPasswordReason(string $password, string $email): ?string
    {
        // Same bounds as the app password policy (bcrypt 72-byte cap).
        if (mb_strlen($password) < 10) {
            return 'must be at least 10 characters.';
        }
        if (strlen($password) > 72) {
            return 'must be at most 72 bytes (bcrypt limit).';
        }
        if (in_array(strtolower($password), self::WEAK_PASSWORDS, true)) {
            return 'it is a commonly guessed password.';
        }
        $localPart = strtolower(strstr($email, '@', true) ?: '');
        if ($localPart !== '' && str_contains(strtolower($password), $localPart)) {
            return 'it must not contain the email name.';
        }

        return null;
    }
}
