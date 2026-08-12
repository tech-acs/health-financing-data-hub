<?php

namespace App\Models;

use Database\Factories\RoleAssignmentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RoleAssignment extends Model
{
    /** @use HasFactory<RoleAssignmentFactory> */
    use HasFactory;

    protected $fillable = [
        'user_id',
        'assigned_by_user_id',
        'delegated_from_id',
        'country_code',
        'role',
        'actions',
        'effective_from',
        'effective_until',
        'revoked_at',
        'reason',
        'release_context',
    ];

    protected function casts(): array
    {
        return [
            'actions' => 'array',
            'effective_from' => 'datetime',
            'effective_until' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function assignedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by_user_id');
    }
}
