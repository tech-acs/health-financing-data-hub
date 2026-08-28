<?php

namespace App\Models;

use App\Enums\SourceSubmissionChannel;
use App\Enums\SourceSubmissionStatus;
use App\Models\Concerns\HasInstanceScope;
use Database\Factories\SourceSubmissionFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class SourceSubmission extends Model
{
    /** @use HasFactory<SourceSubmissionFactory> */
    use HasFactory;

    use HasInstanceScope;

    protected $fillable = [
        'submission_id', 'data_source_id', 'source_authorization_grant_id', 'source_owner_id', 'submitted_by_user_id',
        'country_code', 'channel', 'status', 'publisher', 'source_name', 'source_system', 'concepts',
        'period', 'period_type', 'geography', 'format', 'units', 'currency_basis', 'vintage',
        'extracted_at', 'submitted_at', 'contact', 'provenance_uri', 'external_reference', 'file_path', 'payload_content',
        'original_filename', 'checksum', 'findings', 'raw_metadata', 'corrects_submission_id', 'duplicate_of_id',
    ];

    protected static function booted(): void
    {
        static::updating(fn (): never => throw new \LogicException('Source submissions are immutable.'));
        static::deleting(fn (): never => throw new \LogicException('Source submissions are immutable.'));
    }

    protected function casts(): array
    {
        return [
            'channel' => SourceSubmissionChannel::class,
            'status' => SourceSubmissionStatus::class,
            'concepts' => 'array',
            'findings' => 'array',
            'raw_metadata' => 'array',
            'extracted_at' => 'datetime',
            'submitted_at' => 'datetime',
        ];
    }

    public function authorizationGrant(): BelongsTo
    {
        return $this->belongsTo(SourceAuthorizationGrant::class, 'source_authorization_grant_id');
    }

    public function dataSource(): BelongsTo
    {
        return $this->belongsTo(DataSource::class);
    }

    public function sourceOwner(): BelongsTo
    {
        return $this->belongsTo(SourceOwner::class);
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by_user_id');
    }

    public function correctedSubmission(): BelongsTo
    {
        return $this->belongsTo(self::class, 'corrects_submission_id');
    }

    public function duplicateOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'duplicate_of_id');
    }

    public function stagedSource(): HasOne
    {
        return $this->hasOne(StagedSource::class, 'source_submission_id');
    }

    public function scopeStaged(Builder $query): Builder
    {
        return $query->where('status', SourceSubmissionStatus::Staged);
    }
}
