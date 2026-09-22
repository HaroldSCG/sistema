<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Logbook extends Model
{
    use HasFactory;

    protected $fillable = ['user_id', 'action', 'module', 'affected_record', 'date', 'time', 'ip_address', 'description'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
