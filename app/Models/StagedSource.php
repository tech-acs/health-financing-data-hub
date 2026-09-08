<?php

namespace App\Models;

use App\Models\Concerns\HasInstanceScope;
use Database\Factories\StagedSourceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class StagedSource extends Model
{
    /** @use HasFactory<StagedSourceFactory> */
    use HasFactory;

    use HasInstanceScope;

    protected $fillable = [
        'staged_source_id', 'data_source_id', 'source_submission_id', 'source_authorization_grant_id', 'source_ingestion_pipeline_id', 'source_ingestion_pipeline_version', 'source_owner_id',
        'country_code', 'checksum', 'byte_size', 'storage_disk', 'file_path', 'original_filename',
        'detected_mime', 'schema_version', 'adapter_name', 'adapter_version', 'parser_version',
        'validation_version', 'code_list_version', 'cross_walk_version', 'transformation_version', 'staged_at', 'data_usage_terms',
        'retention_until', 'authorization_snapshot', 'payload_manifest', 'payload_content', 'correction_of_submission_id',
    ];

    protected static function booted(): void
    {
        static::updating(fn (): never => throw new \LogicException('Staged sources are immutable.'));
        static::deleting(fn (): never => throw new \LogicException('Staged sources are immutable.'));
    }

    protected function casts(): array
    {
        return [
            'authorization_snapshot' => 'array',
            'payload_manifest' => 'array',
            'staged_at' => 'datetime',
            'retention_until' => 'datetime',
        ];
    }

    public function submission(): BelongsTo
    {
        return $this->belongsTo(SourceSubmission::class, 'source_submission_id');
    }

    public function displayLabel(): string
    {
        $concepts = $this->submission?->getAttribute('concepts');
        $concepts = is_array($concepts) ? array_values(array_filter($concepts, 'is_string')) : [];

        if ($concepts !== []) {
            $names = DomainConcept::query()
                ->where('country_code', $this->country_code)
                ->whereIn('code', $concepts)
                ->pluck('name', 'code');
            $labels = collect($concepts)->map(fn (string $code): string => (string) ($names[$code] ?? Str::headline($code)))->all();

            return implode(', ', $labels);
        }

        return $this->dataSource?->getAttribute('name')
            ?? $this->submission?->getAttribute('source_name')
            ?? $this->original_filename
            ?? 'Staged source dataset';
    }

    public function dataSource(): BelongsTo
    {
        return $this->belongsTo(DataSource::class);
    }

    public function authorizationGrant(): BelongsTo
    {
        return $this->belongsTo(SourceAuthorizationGrant::class, 'source_authorization_grant_id');
    }

    public function ingestionPipeline(): BelongsTo
    {
        return $this->belongsTo(SourceIngestionPipeline::class, 'source_ingestion_pipeline_id');
    }

    public function sourceOwner(): BelongsTo
    {
        return $this->belongsTo(SourceOwner::class);
    }

    public function correctionOfSubmission(): BelongsTo
    {
        return $this->belongsTo(SourceSubmission::class, 'correction_of_submission_id');
    }

    /** @return HasMany<SourceRow, $this> */
    public function rows(): HasMany
    {
        return $this->hasMany(SourceRow::class);
    }
}
