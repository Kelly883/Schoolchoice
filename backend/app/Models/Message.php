<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Message extends Model
{
    use HasFactory;

    protected $fillable = [
        'sender_id',
        'recipient_id',
        'subject',
        'body',
        'read_at',
        'parent_id',
        'thread_id',
    ];

    protected $casts = [
        'read_at' => 'datetime',
    ];

    public function sender()
    {
        return $this->belongsTo(User::class, 'sender_id');
    }

    public function recipient()
    {
        return $this->belongsTo(User::class, 'recipient_id');
    }

    /** Root message of this conversation (itself for a thread root). */
    public function thread()
    {
        return $this->belongsTo(Message::class, 'thread_id');
    }

    /** Message this one directly replies to, if any. */
    public function parentMessage()
    {
        return $this->belongsTo(Message::class, 'parent_id');
    }
}
