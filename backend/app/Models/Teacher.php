<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Teacher extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'phone',
        'qualification',
        'subject_id',
        'employment_date',
        'status',
    ];

    protected $casts = [
        'employment_date' => 'date',
    ];

    /**
     * Teacher/user status sync (see User::booted for the full model).
     *
     *  - Teacher created/updated to `inactive` disables the linked
     *    user account (User's observer then revokes sessions).
     *  - Teacher deleted disables the linked user account and
     *    revokes sessions; the user row is kept for audit/history.
     *  - Teacher set `active`/`on_leave` deliberately does NOT touch
     *    the user: re-enabling a disabled account is admin
     *    user-enable only, so flipping the teacher record can never
     *    undo an admin disablement.
     */
    protected static function booted(): void
    {
        $disableLinkedUser = function (Teacher $teacher) {
            $user = User::find($teacher->user_id);
            if (!$user) {
                return;
            }
            if (!$user->isDisabled()) {
                // Fires User::booted: teacher forced inactive (already
                // so on the update path) + sessions/tokens revoked.
                $user->update(['status' => 'disabled']);
            } else {
                Session::where('user_id', $user->id)->delete();
                // Already disabled: the User observer will not fire,
                // so kill reset/verify tokens here (delete/rehire
                // must never leave a live link behind).
                $user->invalidateAuthTokens();
            }
        };

        static::created(function (Teacher $teacher) use ($disableLinkedUser) {
            if ($teacher->status === 'inactive') {
                $disableLinkedUser($teacher);
            }
        });

        static::updated(function (Teacher $teacher) use ($disableLinkedUser) {
            if ($teacher->wasChanged('status') && $teacher->status === 'inactive') {
                $disableLinkedUser($teacher);
            }
        });

        static::deleted(function (Teacher $teacher) use ($disableLinkedUser) {
            $disableLinkedUser($teacher);
        });
    }

    /**
     * Get the user associated with the teacher.
     */
    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Classes where this teacher is the form/class teacher.
     *
     * NOTE: there is no class_teacher pivot table in the schema; the
     * teacher-class assignment data that exists is classes.teacher_id
     * (form teacher) and subjects.teacher_id + subjects.class_id
     * (subject teacher in a class). Attendance marking authorisation
     * is based on those two.
     */
    public function classes()
    {
        return $this->hasMany(SchoolClass::class, 'teacher_id');
    }

    public function subject()
    {
        return $this->belongsTo(Subject::class);
    }

    public function subjects()
    {
        return $this->hasMany(Subject::class, 'teacher_id');
    }
}
