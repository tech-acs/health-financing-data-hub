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
        $actions = $user->roleAssignments()
            ->whereNull('revoked_at')
            ->where('effective_from', '<=', now())
            ->where(function (Builder $query): void {
                $query->whereNull('effective_until')->orWhere('effective_until', '>=', now());
            })
            ->get()
            ->flatMap(function (RoleAssignment $assignment): array {
                $actions = $assignment->getAttribute('actions');

                return is_array($actions) ? $actions : [];
            })
            ->filter(fn (mixed $action): bool => is_string($action) && str_starts_with($action, 'approve:'))
            ->unique()
            ->values()
            ->all();

        return $query
            ->where('status', ApprovalWorkStatus::Pending)
            ->whereIn('action', $actions)
            ->where('owner_id', '!=', $user->id)
            ->whereNotNull('subject_type');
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
