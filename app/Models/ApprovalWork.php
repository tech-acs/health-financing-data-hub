<?php

namespace App\Models;

use Database\Factories\ApprovalWorkFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ApprovalWork extends Model
{
    /** @use HasFactory<ApprovalWorkFactory> */
    use HasFactory;

    protected $fillable = [
        'work_type',
        'owner_id',
        'country_code',
        'release_context',
    ];

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }
}
