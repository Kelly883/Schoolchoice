<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Session extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'token_hash',
        'ip_address',
        'user_agent',
        'last_activity_at',
        'expires_at',
    ];

    protected $casts = [
        'last_activity_at' => 'datetime',
        'expires_at' => 'datetime',
    ];

    /**
     * Get the user that owns the session.
     */
    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public static function idleTimeoutMinutes(): int
    {
        return max(1, (int) config('session.idle_timeout_minutes', 30));
    }

    public static function absoluteTimeoutMinutes(): int
    {
        return max(1, (int) config('session.absolute_timeout_minutes', 480));
    }

    /**
     * Hard cap: created_at + absolute timeout. Refresh/activity can
     * never push a session past this instant; the user must log in
     * again. `expires_at` is kept at (never beyond) this value.
     */
    public function absoluteExpiresAt(): Carbon
    {
        $cap = Carbon::parse($this->created_at)
            ->addMinutes(self::absoluteTimeoutMinutes());

        // A stored expires_at earlier than the cap (e.g. shortened
        // deliberately) is honoured; a later one (legacy refresh bug)
        // is clamped to the cap.
        if ($this->expires_at && $this->expires_at->lt($cap)) {
            return $this->expires_at->copy();
        }

        return $cap;
    }

    /**
     * Idle deadline: last_activity_at + idle timeout, clamped to the
     * absolute cap (the session dies at whichever comes first).
     */
    public function idleExpiresAt(): Carbon
    {
        $idle = Carbon::parse($this->last_activity_at ?? $this->created_at)
            ->addMinutes(self::idleTimeoutMinutes());
        $absolute = $this->absoluteExpiresAt();

        return $idle->lt($absolute) ? $idle : $absolute;
    }

    /**
     * Session metadata returned by login / me / refresh so the
     * frontend can warn before idle logout and force re-login at the
     * absolute cap. All timestamps ISO-8601 (app timezone, UTC).
     *
     * @return array{idle_timeout_minutes: int, absolute_expires_at: string, idle_expires_at: string, server_time: string}
     */
    public function metadata(): array
    {
        return [
            'idle_timeout_minutes' => self::idleTimeoutMinutes(),
            'absolute_expires_at' => $this->absoluteExpiresAt()->toIso8601String(),
            'idle_expires_at' => $this->idleExpiresAt()->toIso8601String(),
            'server_time' => now()->toIso8601String(),
        ];
    }
}
