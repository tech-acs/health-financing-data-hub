<?php

namespace App\Models;

use App\Enums\ApprovalWorkStatus;
use Database\Factories\ApprovalWorkFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class ApprovalWork extends Model
{
    /** @use HasFactory<ApprovalWorkFactory> */
    use HasFactory;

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
