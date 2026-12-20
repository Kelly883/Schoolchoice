<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Application extends Model
{
    use HasFactory;

    public const STATUSES = [
        'pending', 'under_review', 'exam_scheduled', 'interview_scheduled',
        'approved', 'rejected', 'waitlisted', 'enrolled',
    ];

    /** Statuses an admin may set directly (enrolled is conversion-only). */
    public const ADMIN_SETTABLE_STATUSES = [
        'pending', 'under_review', 'exam_scheduled', 'interview_scheduled',
        'approved', 'rejected', 'waitlisted',
    ];

    protected $fillable = [
        'applicant_name',
        'applicant_email',
        'applicant_phone',
        'child_name',
        'child_dob',
        'child_gender',
        'desired_class_id',
        'desired_class_name',
        'applicant_address',
        'current_school',
        'interested_subject',
        'status',
        'application_number',
        'submitted_at',
        'reviewed_by',
        'reviewed_at',
        'decision',
        'decision_notes',
        'decided_at',
        'tracking_token_hash',
        'enrolled_student_id',
        'enrolled_at',
        'converted_by',
    ];

    /** The tracking-token hash is a credential: never serialize it. */
    protected $hidden = ['tracking_token_hash'];

    protected $casts = [
        'child_dob' => 'date',
        'submitted_at' => 'datetime',
        'reviewed_at' => 'datetime',
        'decided_at' => 'datetime',
        'enrolled_at' => 'datetime',
    ];

    /**
     * Get the documents for the application.
     */
    public function documents()
    {
        return $this->hasMany(ApplicationDocument::class);
    }

    public function desiredClass()
    {
        return $this->belongsTo(SchoolClass::class, 'desired_class_id');
    }

    /** The application-fee invoice (at most one; created at submission). */
    public function feeInvoice()
    {
        return $this->hasOne(Invoice::class, 'application_id')
            ->where('kind', 'application_fee');
    }

    public function scheduleAssignments()
    {
        return $this->hasMany(ApplicationScheduleAssignment::class);
    }

    public function communications()
    {
        return $this->hasMany(ApplicationCommunication::class);
    }

    public function enrolledStudent()
    {
        return $this->belongsTo(Student::class, 'enrolled_student_id');
    }

    /** approved == accepted; enrolled applicants were accepted too. */
    public function isAccepted(): bool
    {
        return in_array($this->status, ['approved', 'enrolled'], true);
    }
}
