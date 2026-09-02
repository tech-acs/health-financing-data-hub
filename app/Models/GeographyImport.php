<?php

namespace App\Models;

use App\Enums\GeographyImportStatus;
use App\Models\Concerns\HasInstanceScope;
use Database\Factories\GeographyImportFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GeographyImport extends Model
{
    /** @use HasFactory<GeographyImportFactory> */
    use HasFactory;

    use HasInstanceScope;

    protected $fillable = [
        'country_code', 'submitted_by_user_id', 'storage_disk', 'file_path', 'original_filename',
        'column_mapping', 'status', 'rows_processed', 'rows_imported', 'rows_rejected',
        'geographies_inserted', 'geographies_updated', 'geographies_unchanged', 'row_errors',
        'failure_reason', 'started_at', 'completed_at',
    ];

    protected $attributes = [
        'status' => GeographyImportStatus::Queued->value,
        'rows_processed' => 0,
        'rows_imported' => 0,
        'rows_rejected' => 0,
        'geographies_inserted' => 0,
        'geographies_updated' => 0,
        'geographies_unchanged' => 0,
    ];

    protected function casts(): array
    {
        return [
            'column_mapping' => 'array',
            'status' => GeographyImportStatus::class,
            'row_errors' => 'array',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by_user_id');
    }
}
