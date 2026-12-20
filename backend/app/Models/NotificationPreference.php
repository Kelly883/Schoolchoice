<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Per-user, per-category delivery toggles. A missing row means the
 * defaults (email + in-app both on), so preferences only need rows
 * once a user actually changes something.
 */
class NotificationPreference extends Model
{
    public const CATEGORIES = ['payments', 'admissions', 'announcements', 'messages', 'assignments', 'results', 'attendance', 'documents'];

    protected $fillable = [
        'user_id',
        'category',
        'email_enabled',
        'in_app_enabled',
    ];

    protected $casts = [
        'email_enabled' => 'boolean',
        'in_app_enabled' => 'boolean',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Effective toggles for one user+category, defaults applied.
     *
     * @return array{email: bool, in_app: bool}
     */
    public static function effectiveFor(int $userId, string $category): array
    {
        $row = static::query()
            ->where('user_id', $userId)
            ->where('category', $category)
            ->first();

        return [
            'email' => $row ? (bool) $row->email_enabled : true,
            'in_app' => $row ? (bool) $row->in_app_enabled : true,
        ];
    }

    /**
     * Every category with defaults applied, for the preferences UI.
     *
     * @return array<int, array{category: string, email_enabled: bool, in_app_enabled: bool}>
     */
    public static function allFor(int $userId): array
    {
        $rows = static::query()->where('user_id', $userId)->get()->keyBy('category');

        return array_map(fn (string $category) => [
            'category' => $category,
            'email_enabled' => isset($rows[$category]) ? (bool) $rows[$category]->email_enabled : true,
            'in_app_enabled' => isset($rows[$category]) ? (bool) $rows[$category]->in_app_enabled : true,
        ], self::CATEGORIES);
    }
}
