<?php

namespace App\Models;

use App\Models\Concerns\HasInstanceScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccessDecision extends Model
{
    use HasInstanceScope;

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
