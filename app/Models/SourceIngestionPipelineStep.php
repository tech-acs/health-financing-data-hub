<?php

namespace App\Models;

use Database\Factories\SourceIngestionPipelineStepFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SourceIngestionPipelineStep extends Model
{
    /** @use HasFactory<SourceIngestionPipelineStepFactory> */
    use HasFactory;

    protected $fillable = ['source_ingestion_pipeline_id', 'position', 'adapter_key', 'adapter_version', 'configuration'];

    protected function casts(): array
    {
        return ['configuration' => 'array'];
    }

    public function pipeline(): BelongsTo
    {
        return $this->belongsTo(SourceIngestionPipeline::class, 'source_ingestion_pipeline_id');
    }
}
