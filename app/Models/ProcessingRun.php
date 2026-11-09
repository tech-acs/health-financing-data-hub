<?php

namespace App\Models;

use App\Models\Concerns\HasInstanceScope;
use Illuminate\Database\Eloquent\Model;

/**
 * @property array<string, array<string, mixed>> $inputs
 * @property array<string, mixed> $results
 * @property array<string, mixed> $configuration
 * @property array<string, array<int, string>> $findings
 */
class ProcessingRun extends Model
{
    use HasInstanceScope;

    protected $fillable = ['processing_workflow_id', 'executed_by_user_id', 'country_code', 'status', 'configuration', 'inputs', 'parameters', 'processor_versions', 'results', 'findings'];

    protected function casts(): array
    {
        return ['configuration' => 'array', 'inputs' => 'array', 'parameters' => 'array', 'processor_versions' => 'array', 'results' => 'array', 'findings' => 'array'];
    }

    protected static function booted(): void
    {
        static::updating(function (self $run): void {
            if ($run->getRawOriginal('status') !== 'RUNNING') {
                throw new \LogicException('Completed processing runs are immutable.');
            }
        });
        static::deleting(fn (): never => throw new \LogicException('Processing runs retain their execution history.'));
    }
}
