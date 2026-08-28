<?php

namespace App\Models;

use App\Enums\SourceIngestionPipelineStatus;
use App\Models\Concerns\HasInstanceScope;
use Database\Factories\SourceIngestionPipelineFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SourceIngestionPipeline extends Model
{
    /** @use HasFactory<SourceIngestionPipelineFactory> */
    use HasFactory;

    use HasInstanceScope;

    protected $fillable = [
        'pipeline_id', 'data_source_id', 'source_authorization_grant_id', 'country_code', 'name', 'description',
        'version', 'status', 'created_by_user_id', 'activated_by_user_id', 'activated_at',
        'retired_at', 'retirement_reason',
    ];

    protected function casts(): array
    {
        return [
            'status' => SourceIngestionPipelineStatus::class,
            'activated_at' => 'datetime',
            'retired_at' => 'datetime',
        ];
    }

    public function grant(): BelongsTo
    {
        return $this->belongsTo(SourceAuthorizationGrant::class, 'source_authorization_grant_id');
    }

    public function dataSource(): BelongsTo
    {
        return $this->belongsTo(DataSource::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function activator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'activated_by_user_id');
    }

    public function steps(): HasMany
    {
        return $this->hasMany(SourceIngestionPipelineStep::class)->orderBy('position');
    }
}
