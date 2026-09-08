<?php

namespace App\Models;

use App\Enums\ApprovalWorkStatus;
use App\Models\Concerns\HasInstanceScope;
use Database\Factories\ApprovalWorkFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Spatie\Permission\Models\Permission;

class ApprovalWork extends Model
{
    /** @use HasFactory<ApprovalWorkFactory> */
    use HasFactory;

    use HasInstanceScope;

    protected $fillable = [
        'work_type',
        'owner_id',
        'country_code',
        'subject_type',
        'subject_id',
        'action',
        'status',
        'submitted_by_user_id',
        'decided_by_user_id',
        'decided_at',
        'decision_reason',
    ];

    protected function casts(): array
    {
        return [
            'status' => ApprovalWorkStatus::class,
            'decided_at' => 'datetime',
        ];
    }

    public function scopeAwaitingFor(Builder $query, User $user): Builder
    {
        $roleNames = $user->roleAssignments()
            ->whereNull('revoked_at')
            ->where('effective_from', '<=', now())
            ->where(function (Builder $query): void {
                $query->whereNull('effective_until')->orWhere('effective_until', '>=', now());
            })
            ->pluck('role')
            ->unique()
            ->values();

        $roleNames = $roleNames->intersect($user->getRoleNames())->values();

        $actions = Permission::query()
            ->whereHas('roles', fn ($query) => $query->whereIn('roles.name', $roleNames))
            ->where('name', 'like', 'approve:%')
            ->pluck('name')
            ->all();

        $query = $query
            ->where('status', ApprovalWorkStatus::Pending)
            ->whereIn('action', $actions)
            ->whereNotNull('subject_type');

        if (config('health_financing.governance.allow_self_approval') !== true) {
            $query->where('owner_id', '!=', $user->id);
        }

        return $query;
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    public function submittedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by_user_id');
    }

    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by_user_id');
    }
}
