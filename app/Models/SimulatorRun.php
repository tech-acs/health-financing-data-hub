<?php

namespace App\Models;

use App\Enums\SimulatorRunStatus;
use App\Models\Concerns\HasInstanceScope;
use Database\Factories\SimulatorRunFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class SimulatorRun extends Model
{
    /** @use HasFactory<SimulatorRunFactory> */
    use HasFactory;

    use HasInstanceScope;

    protected $fillable = [
        'run_id', 'country_code', 'statistical_release_package_id', 'baseline_package_id', 'baseline_version',
        'baseline_manifest', 'selected_cells', 'external_inputs', 'parameters', 'model_version',
        'calibration_version', 'horizon', 'contract_version', 'environment', 'bundle_fingerprint', 'status',
        'failure_code', 'failure_reason', 'failure_details', 'submitted_by_user_id', 'started_at',
        'completed_at', 'cancelled_at',
    ];

    protected static function booted(): void
    {
        static::updating(function (SimulatorRun $run): void {
            $immutable = ['run_id', 'country_code', 'statistical_release_package_id', 'baseline_package_id', 'baseline_version', 'baseline_manifest', 'selected_cells', 'external_inputs', 'parameters', 'model_version', 'calibration_version', 'horizon', 'contract_version', 'environment', 'bundle_fingerprint', 'submitted_by_user_id'];
            if (array_intersect(array_keys($run->getDirty()), $immutable) !== []) {
                throw new \LogicException('Simulator run bundles are immutable.');
            }
        });
        static::deleting(fn (): never => throw new \LogicException('Simulator runs cannot be deleted.'));
    }

    protected function casts(): array
    {
        return [
            'status' => SimulatorRunStatus::class,
            'baseline_manifest' => 'array',
            'selected_cells' => 'array',
            'external_inputs' => 'array',
            'parameters' => 'array',
            'failure_details' => 'array',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function package(): BelongsTo
    {
        return $this->belongsTo(StatisticalReleasePackage::class, 'statistical_release_package_id');
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by_user_id');
    }

    public function result(): HasOne
    {
        return $this->hasOne(SimulatorResult::class);
    }
}
