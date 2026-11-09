<?php

namespace App\Models;

use App\Models\Concerns\HasInstanceScope;
use Illuminate\Database\Eloquent\Model;

class ProcessingMapping extends Model
{
    use HasInstanceScope;

    protected $fillable = ['country_code', 'name', 'version', 'created_by_user_id', 'fields'];

    protected function casts(): array
    {
        return ['fields' => 'array'];
    }

    protected static function booted(): void
    {
        static::updating(fn (): never => throw new \LogicException('Mappings are immutable. Create a new version.'));
        static::deleting(fn (): never => throw new \LogicException('Mappings retain their history.'));
    }
}
