<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\User;
use App\Models\Role;
use App\Models\AcademicSession;
use App\Models\Term;
use App\Models\SchoolClass;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;

class DatabaseSeeder extends Seeder
{
    /**
     * Idempotent: safe to run repeatedly. The super admin is
     * create-only (never password-reset on reseed).
     */
    public function run(): void
    {
        // Roles
        $roles = [
            ['name' => 'super_admin', 'description' => 'Full system access'],
            ['name' => 'school_admin', 'description' => 'School administration'],
            ['name' => 'admissions_officer', 'description' => 'Manages admissions'],
            ['name' => 'finance_officer', 'description' => 'Manages finances'],
            ['name' => 'teacher', 'description' => 'Teaching staff'],
            ['name' => 'parent', 'description' => 'Parent/guardian'],
            ['name' => 'student', 'description' => 'Student'],
        ];

        foreach ($roles as $role) {
            Role::updateOrCreate(['name' => $role['name']], $role);
        }

        $this->seedSuperAdmin();

        // Academic session
        $session = AcademicSession::updateOrCreate(
            ['name' => '2025/2026'],
            [
                'start_date' => '2025-09-01',
                'end_date' => '2026-07-31',
                'is_current' => true,
            ]
        );

        // Terms
        $terms = [
            ['name' => 'First Term', 'start_date' => '2025-09-01', 'end_date' => '2025-12-15', 'is_current' => true],
            ['name' => 'Second Term', 'start_date' => '2026-01-05', 'end_date' => '2026-04-01', 'is_current' => false],
            ['name' => 'Third Term', 'start_date' => '2026-04-15', 'end_date' => '2026-07-31', 'is_current' => false],
        ];

        foreach ($terms as $term) {
            Term::updateOrCreate(
                ['academic_session_id' => $session->id, 'name' => $term['name']],
                $term
            );
        }

        // Classes
        $classes = [
            'Nursery 1', 'Nursery 2',
            'Primary 1', 'Primary 2', 'Primary 3',
            'Primary 4', 'Primary 5', 'Primary 6',
            'JSS 1', 'JSS 2', 'JSS 3',
            'SSS 1', 'SSS 2', 'SSS 3',
        ];

        foreach ($classes as $name) {
            SchoolClass::updateOrCreate(
                ['name' => $name, 'section' => 'A', 'academic_session_id' => $session->id],
                []
            );
        }
    }

    /**
     * Create the super admin ONLY from ADMIN_EMAIL / ADMIN_PASSWORD,
     * and only if that account does not exist yet. Reseeding NEVER
     * resets an existing admin's password (a stale ADMIN_PASSWORD in
     * the environment must not silently take over / lock out the real
     * admin). There is deliberately no hardcoded/default password.
     */
    private function seedSuperAdmin(): void
    {
        $email = strtolower(trim((string) env('ADMIN_EMAIL', '')));
        $password = (string) env('ADMIN_PASSWORD', '');

        if ($email === '' || $password === '') {
            $message = 'ADMIN_EMAIL / ADMIN_PASSWORD not set: skipping super admin seeding. '
                . 'Set both in the environment and re-run `php artisan db:seed` to create the admin account.';

            if (app()->environment('production') && !User::where('role', 'super_admin')->exists()) {
                $message = 'WARNING (production): ' . $message
                    . ' No admin account will exist until this is done.';
                Log::warning($message);
            }

            $this->command?->warn($message);

            return;
        }

        $existing = User::where('email', $email)->first();
        if ($existing) {
            $message = "Super admin {$email} already exists: leaving the account and its "
                . 'password untouched. Remove ADMIN_PASSWORD from the environment; '
                . 'use the password-reset flow or an admin action to change it.';
            if (app()->environment('production')) {
                Log::warning('WARNING (production): ADMIN_PASSWORD is still set. ' . $message);
                $this->command?->warn('WARNING (production): ADMIN_PASSWORD is still set. ' . $message);
            } else {
                $this->command?->warn($message);
            }

            return;
        }

        if (strlen($password) < 10 || strlen($password) > 72) {
            $message = 'ADMIN_PASSWORD must be 10-72 characters: skipping super admin seeding. '
                . 'Set a stronger ADMIN_PASSWORD and re-run `php artisan db:seed`.';
            Log::warning($message);
            $this->command?->warn($message);

            return;
        }

        User::create([
            'name' => env('ADMIN_NAME', 'Super Admin'),
            'email' => $email,
            'password' => Hash::make($password),
            'role' => 'super_admin',
            'status' => 'active',
            'email_verified_at' => now(),
        ]);

        $this->command?->info("Super admin seeded for {$email}. Remove ADMIN_PASSWORD from the environment now.");

    }
}
