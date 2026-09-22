<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AcademicLevel extends Model
{
    use HasFactory;

    protected $fillable = ['name', 'description', 'is_active'];

    public function grades(): HasMany
    {
        return $this->hasMany(Grade::class);
    }
}
