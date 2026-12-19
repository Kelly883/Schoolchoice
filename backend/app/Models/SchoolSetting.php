<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SchoolSetting extends Model
{
    protected $fillable = [
        'school_name',
        'contact_email',
        'contact_phone',
        'address',
    ];

    /**
     * The single school profile row, created with defaults on first read so
     * consumers never have to handle a missing settings record.
     */
    public static function current(): self
    {
        return static::query()->firstOrCreate([], [
            'school_name' => 'SchoolName',
        ]);
    }
}
