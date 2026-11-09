<?php

namespace App\Models;

use App\Models\Concerns\HasInstanceScope;
use Illuminate\Database\Eloquent\Model;

/**
 * @property array<int, array<string, mixed>> $inputs
 * @property array<int, array<string, mixed>> $steps
 * @property array<int, string> $outputs
 */
class ProcessingWorkflow extends Model
{
    use HasInstanceScope;

    protected $fillable = ['country_code', 'name', 'version', 'created_by_user_id', 'inputs', 'steps', 'outputs', 'exchange'];

    protected function casts(): array
    {
        return ['inputs' => 'array', 'steps' => 'array', 'outputs' => 'array', 'exchange' => 'array'];
    }

    protected static function booted(): void
    {
        static::updating(fn (): never => throw new \LogicException('Processing configurations are immutable. Create a new version.'));
        static::deleting(fn (): never => throw new \LogicException('Processing configurations are immutable.'));
    }
}
