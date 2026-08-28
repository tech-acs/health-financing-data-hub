<?php

namespace App\Models;

use App\Models\Concerns\HasInstanceScope;
use Database\Factories\SimulatorResultFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SimulatorResult extends Model
{
    /** @use HasFactory<SimulatorResultFactory> */
    use HasFactory;

    use HasInstanceScope;

    protected $fillable = ['result_id', 'simulator_run_id', 'country_code', 'result_version', 'data_type', 'value_type', 'payload', 'lineage'];

    protected static function booted(): void
    {
        static::creating(function (SimulatorResult $result): void {
            if ($result->getAttribute('data_type') !== 'MODELED' || $result->getAttribute('value_type') !== 'PROJECTED') {
                throw new \LogicException('Simulator results must be MODELED/PROJECTED.');
            }
        });
        static::updating(fn (): never => throw new \LogicException('Simulator results are immutable.'));
        static::deleting(fn (): never => throw new \LogicException('Simulator results cannot be deleted.'));
    }

    protected function casts(): array
    {
        return ['payload' => 'array', 'lineage' => 'array'];
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(SimulatorRun::class, 'simulator_run_id');
    }
}
