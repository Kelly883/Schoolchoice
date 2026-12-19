<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    use HasFactory, Notifiable;

    protected $fillable = [
        'name',
        'email',
        'password',
        'role',
        'status',
        'email_verified_at',
        'last_activity_at',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected $casts = [
        'email_verified_at' => 'datetime',
        'last_activity_at' => 'datetime',
        'password' => 'hashed',
    ];

    /**
     * Get the user's sessions.
     */
    public function sessions()
    {
        return $this->hasMany(Session::class);
    }

    /**
     * The parent profile linked to this user, if any.
     */
    public function parentProfile()
    {
        return $this->hasOne(ParentModel::class);
    }

    /**
     * The teacher profile linked to this user, if any.
     */
    public function teacher()
    {
        return $this->hasOne(Teacher::class);
    }

    /**
     * Teacher/user status single source of truth.
     *
     * `users.status` (active|disabled) is the account-access
     * authority (login + bearer middleware reject disabled);
     * `teachers.status` (active|inactive|on_leave) is the employment
     * record. The two must never silently undo each other:
     *
     *  - Disabling a user (admin user-disable, or teacher set
     *    inactive / deleted via Teacher's observer) forces the
     *    linked teacher to `inactive` and revokes every session.
     *  - Enabling a user (admin user-enable — the ONLY re-enable
     *    path) restores a linked `inactive` teacher to `active`
     *    (`on_leave` is preserved). Invariant: an active user never
     *    has an inactive teacher profile, so portal access cannot
     *    diverge from the employment record.
     *  - Setting a teacher `active`/`on_leave` NEVER re-enables a
     *    disabled user (see Teacher::booted): an admin-disabled
     *    teacher stays locked out until an admin enables the user,
     *    even if the teacher record is flipped back to active.
     *
     * Implemented here + Teacher::booted so every model-level write
     * path (controllers, seeders, tinker) syncs identically.
     * Query-builder mass updates bypass Eloquent events and must not
     * be used for status writes.
     */
    protected static function booted(): void
    {
        static::updated(function (User $user) {
            // An email change orphans tokens issued to the old
            // address; they must not survive onto the new identity.
            // Tokens previously issued TO the new address (e.g. to a
            // prior/deleted account holder) must not survive onto
            // this account either: changing onto an address kills
            // every outstanding reset/verify token for both.
            if ($user->wasChanged('email')) {
                self::invalidateAuthTokensForEmail((string) $user->getOriginal('email'));
                self::invalidateAuthTokensForEmail((string) $user->email);
            }
            if (!$user->wasChanged('status')) {
                return;
            }

            if ($user->isDisabled()) {
                // Query-builder update: no Teacher events, no recursion.
                Teacher::where('user_id', $user->id)
                    ->where('status', '!=', 'inactive')
                    ->update(['status' => 'inactive']);
                Session::where('user_id', $user->id)->delete();
                // Pre-disable reset/verify links die with the
                // disablement; re-enabling must not resurrect them.
                $user->invalidateAuthTokens();
            } elseif (($user->status ?? 'active') === 'active') {
                Teacher::where('user_id', $user->id)
                    ->where('status', 'inactive')
                    ->update(['status' => 'active']);
            }
        });

        // Hard delete: tokens are keyed by email, so without this a
        // reset link issued to the deleted account could reset a
        // future account registered with the same address.
        static::deleted(function (User $user) {
            $user->invalidateAuthTokens();
            Session::where('user_id', $user->id)->delete();
        });
    }

    /** Delete outstanding password-reset + email-verification tokens. */
    public function invalidateAuthTokens(): void
    {
        self::invalidateAuthTokensForEmail((string) $this->email);
    }

    public static function invalidateAuthTokensForEmail(string $email): void
    {
        $email = strtolower(trim($email));
        if ($email === '') {
            return;
        }
        \Illuminate\Support\Facades\DB::table('password_reset_tokens')
            ->where('email', $email)->delete();
        \Illuminate\Support\Facades\DB::table('email_verification_tokens')
            ->where('email', $email)->delete();
    }

    /**
     * Check if user has a specific role.
     */
    /** Emails are stored normalized (lower-case, trimmed) on every write. */
    protected function email(): \Illuminate\Database\Eloquent\Casts\Attribute
    {
        return \Illuminate\Database\Eloquent\Casts\Attribute::make(
            set: fn ($value) => is_string($value) ? strtolower(trim($value)) : $value,
        );
    }

    public function isDisabled(): bool
    {
        return ($this->status ?? 'active') === 'disabled';
    }

    public function hasRole(string $role): bool
    {
        return $this->role === $role;
    }

    /**
     * Check if user is an admin.
     */
    public function isAdmin(): bool
    {
        return in_array($this->role, ['super_admin', 'school_admin']);
    }
}
