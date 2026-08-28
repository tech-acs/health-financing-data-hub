<?php

namespace App\Models;

use App\Enums\SourceAuthorizationGrantStatus;
use App\Models\Concerns\HasInstanceScope;
use Database\Factories\SourceAuthorizationGrantFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class SourceAuthorizationGrant extends Model
{
    /** @use HasFactory<SourceAuthorizationGrantFactory> */
    use HasFactory;

    use HasInstanceScope;

    protected $fillable = [
        'data_source_id', 'source_owner_id', 'country_code', 'name', 'concepts', 'periods',
        'geographies', 'operations', 'data_usage_terms',
        'effective_from', 'effective_until', 'status', 'superseded_by_id', 'revoked_by_user_id',
        'revocation_reason', 'created_by_user_id', 'reviewed_by_user_id', 'activated_by_user_id', 'approval_work_id',
    ];

    protected function casts(): array
    {
        return [
            'concepts' => 'array', 'periods' => 'array', 'geographies' => 'array', 'operations' => 'array',
            'effective_from' => 'datetime', 'effective_until' => 'datetime',
            'status' => SourceAuthorizationGrantStatus::class,
        ];
    }

    /**
     * Keep older display-only consumers readable while the persisted field is named `name`.
     */
    public function getSourceNameAttribute(): ?string
    {
        return $this->getAttribute('name');
    }

    public function sourceOwner(): BelongsTo
    {
        return $this->belongsTo(SourceOwner::class);
    }

    public function dataSource(): BelongsTo
    {
        return $this->belongsTo(DataSource::class);
    }

    public function authorizedUsers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'source_authorization_grant_user');
    }

    public function events(): HasMany
    {
        return $this->hasMany(SourceAuthorizationGrantEvent::class);
    }

    public function supersededBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'superseded_by_id');
    }

    public function approvalWork(): BelongsTo
    {
        return $this->belongsTo(ApprovalWork::class);
    }

    public function ingestionPipelines(): HasMany
    {
        return $this->hasMany(SourceIngestionPipeline::class)->latest('id');
    }

    public function activeIngestionPipeline(): HasOne
    {
        return $this->hasOne(SourceIngestionPipeline::class)->where('status', 'ACTIVE')->latestOfMany();
    }
}
