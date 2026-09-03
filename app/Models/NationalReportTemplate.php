<?php

namespace App\Models;

use App\Models\Concerns\HasInstanceScope;
use Database\Factories\NationalReportTemplateFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NationalReportTemplate extends Model
{
    /** @use HasFactory<NationalReportTemplateFactory> */
    use HasFactory;

    use HasInstanceScope;

    protected $fillable = ['template_id', 'country_code', 'name', 'version', 'chapters', 'status', 'created_by_user_id', 'supersedes_id', 'activated_at'];

    protected static function booted(): void
    {
        static::updating(function (NationalReportTemplate $template): void {
            if ($template->getRawOriginal('status') === 'ACTIVE') {
                throw new \LogicException('Active report templates are immutable.');
            }
        });
        static::deleting(fn (): never => throw new \LogicException('Report templates cannot be deleted.'));
    }

    protected function casts(): array
    {
        return ['chapters' => 'array', 'activated_at' => 'datetime'];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function supersededTemplate(): BelongsTo
    {
        return $this->belongsTo(self::class, 'supersedes_id');
    }
}
