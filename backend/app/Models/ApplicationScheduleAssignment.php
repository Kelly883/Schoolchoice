<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ApplicationScheduleAssignment extends Model
{
    public const STATUSES = ['assigned', 'completed', 'no_show', 'cancelled'];

    protected $fillable = [
        'application_id', 'slot_id', 'status', 'assigned_by', 'assigned_at', 'notes',
    ];

    protected $casts = ['assigned_at' => 'datetime'];

    public function application()
    {
        return $this->belongsTo(Application::class);
    }

    public function slot()
    {
        return $this->belongsTo(AdmissionSlot::class, 'slot_id');
    }
}
