<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AcademicCycle extends Model
{
    use HasFactory;

    protected $fillable = ['name', 'year', 'starts_at', 'ends_at', 'is_active'];
}
