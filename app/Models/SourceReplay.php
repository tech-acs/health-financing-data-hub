<?php

namespace App\Models;

use App\Enums\SourceReplayStatus;
use Database\Factories\SourceReplayFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SourceReplay extends Model
{
    /** @use HasFactory<SourceReplayFactory> */
    use HasFactory;

    protected $fillable = [
        'replay_id', 'staged_source_id', 'requested_by_user_id', 'status', 'version_bundle',
        'authorization_snapshot', 'input_checksum', 'output_checksum', 'blocked_reason', 'failure_details',
        'started_at', 'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => SourceReplayStatus::class,
            'version_bundle' => 'array',
            'authorization_snapshot' => 'array',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function stagedSource(): BelongsTo
    {
        return $this->belongsTo(StagedSource::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by_user_id');
    }
}
