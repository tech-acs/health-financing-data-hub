<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AuthorizationEvent extends Model
{
    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new \LogicException('Authorization events are immutable.');
        });

        static::deleting(function (): void {
            throw new \LogicException('Authorization events are immutable.');
        });
    }

    protected $fillable = [
        'event_type',
        'actor_user_id',
        'target_user_id',
        'role_assignment_id',
        'approval_work_id',
        'country_code',
        'role',
        'actions',
        'effective_from',
        'effective_until',
        'reason',
        'work_type',
        'action',
        'subject_owner_id',
        'decision',
        'release_context',
    ];

    protected function casts(): array
    {
        return [
            'actions' => 'array',
            'effective_from' => 'datetime',
            'effective_until' => 'datetime',
        ];
    }
}
