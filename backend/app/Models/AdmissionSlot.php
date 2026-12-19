<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AdmissionSlot extends Model
{
    public const TYPES = ['exam', 'interview'];
    public const STATUSES = ['active', 'cancelled'];
    /** Assignment statuses that consume a seat. */
    public const SEAT_STATUSES = ['assigned', 'completed', 'no_show'];

    protected $fillable = [
        'type', 'title', 'starts_at', 'ends_at', 'venue', 'capacity',
        'status', 'notes', 'created_by',
    ];

    protected $casts = [
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
        'capacity' => 'integer',
    ];

    public function assignments()
    {
        return $this->hasMany(ApplicationScheduleAssignment::class, 'slot_id');
    }

    public function seatsTaken(): int
    {
        return $this->assignments()->whereIn('status', self::SEAT_STATUSES)->count();
    }
}
