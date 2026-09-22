<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Institution extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'institution_name',
        'email',
        'phone',
        'address',
        'logo_path',
        'current_academic_year',
        'attendance_settings',
        'notification_settings',
        'is_active',
    ];

    protected $casts = [
        'attendance_settings' => 'array',
        'notification_settings' => 'array',
        'is_active' => 'boolean',
    ];
}
