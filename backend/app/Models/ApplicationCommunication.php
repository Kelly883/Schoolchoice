<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ApplicationCommunication extends Model
{
    protected $fillable = [
        'application_id', 'sent_by', 'channel', 'recipient_email',
        'subject', 'body', 'template', 'status',
    ];

    public function application()
    {
        return $this->belongsTo(Application::class);
    }

    public function sender()
    {
        return $this->belongsTo(User::class, 'sent_by');
    }
}
