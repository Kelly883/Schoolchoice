<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Notification extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'type',
        'category',
        'title',
        'body',
        'data',
        'read_at',
        'action_url',
        'dedupe_key',
        'in_app_visible',
    ];

    protected $casts = [
        'data' => 'array',
        'read_at' => 'datetime',
        'in_app_visible' => 'boolean',
    ];

    /** Rows shown in the in-app list (email-only deliveries are hidden). */
    public function scopeVisibleInApp($query)
    {
        return $query->where('in_app_visible', true);
    }

    public function scopeUnread($query)
    {
        return $query->whereNull('read_at');
    }

    /**
     * Get the user.
     */
    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
