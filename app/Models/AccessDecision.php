<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccessDecision extends Model
{
    protected $fillable = [
        'user_id',
        'country_code',
        'decision',
        'reason',
        'path',
        'method',
        'request_id',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
