<?php

namespace App\Models;

use App\Models\Concerns\HasInstanceScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property-read ProcessingRun|null $run
 * @property array<int, array<string, mixed>> $access_conditions
 * @property array<int, string> $findings
 */
class ExchangeAdmissionReview extends Model
{
    use HasInstanceScope;

    protected $fillable = ['country_code', 'processing_run_id', 'built_in_pipeline_run_id', 'output_name', 'status', 'access_conditions', 'findings', 'reviewed_by_user_id', 'decided_at'];

    protected function casts(): array
    {
        return ['access_conditions' => 'array', 'findings' => 'array', 'decided_at' => 'datetime'];
    }

    /** @return BelongsTo<ProcessingRun, $this> */
    public function run(): BelongsTo
    {
        return $this->belongsTo(ProcessingRun::class, 'processing_run_id');
    }

    /** @return BelongsTo<BuiltInPipelineRun, $this> */
    public function builtInRun(): BelongsTo
    {
        return $this->belongsTo(BuiltInPipelineRun::class, 'built_in_pipeline_run_id');
    }
}
