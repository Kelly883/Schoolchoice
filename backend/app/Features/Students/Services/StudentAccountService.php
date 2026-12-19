<?php

namespace App\Features\Students\Services;

use App\Features\Admissions\Services\AdmissionsException;
use App\Models\Student;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Provision/link a student login account (students.user_id).
 *
 * One student record <-> one student-role user. An existing
 * student-role account for the email is linked (never a staff or
 * parent account — that would hijack it); otherwise a new
 * unverified student account with a random unusable password is
 * created and the caller sends the account-setup emails. The
 * student row and any existing user row are locked so two admins
 * cannot link the same account to two students concurrently.
 */
class StudentAccountService
{
    /**
     * @return array{user: User, created: bool}
     *
     * @throws AdmissionsException 422 email belongs to a non-student
     *                             account / account already linked
     *                             to another student / disabled
     */
    public function provision(Student $student, string $email, ?string $name = null): array
    {
        $email = strtolower(trim($email));

        return DB::transaction(function () use ($student, $email, $name) {
            $locked = Student::whereKey($student->id)->lockForUpdate()->first() ?? $student;

            if ($locked->user_id) {
                $existing = User::find($locked->user_id);
                if ($existing && strtolower(trim($existing->email)) === $email) {
                    return ['user' => $existing, 'created' => false];
                }
                throw new AdmissionsException(
                    'This student already has a linked login account'
                    . ($existing ? ' (' . $existing->email . ')' : '')
                    . '. Unlink it before linking a different account.',
                    422,
                );
            }

            $user = User::whereRaw('LOWER(email) = ?', [$email])
                ->lockForUpdate()->first();
            $created = false;
            if ($user && $user->role !== 'student') {
                throw new AdmissionsException(
                    'That email already belongs to a ' . $user->role
                    . ' account; a student login needs its own email address.',
                    422,
                );
            }
            if ($user && $user->isDisabled()) {
                throw new AdmissionsException(
                    'The student account for that email is disabled; re-enable it before linking.',
                    422,
                );
            }
            if ($user && Student::where('user_id', $user->id)->whereKeyNot($locked->id)->exists()) {
                throw new AdmissionsException(
                    'That student account is already linked to another student record.',
                    422,
                );
            }
            if (!$user) {
                $user = User::create([
                    'name' => $name ?: trim($locked->first_name . ' ' . $locked->last_name),
                    'email' => $email,
                    'password' => Str::random(64),
                    'role' => 'student',
                    'email_verified_at' => null,
                ]);
                $created = true;
            }

            $locked->update(['user_id' => $user->id]);

            return ['user' => $user, 'created' => $created];
        });
    }
}
