<?php

namespace App\Models;

use App\Models\Concerns\HasInstanceScope;
use Illuminate\Database\Eloquent\Model;

class ExchangeAdmissionPolicy extends Model
{
    use HasInstanceScope;

    protected $fillable = ['country_code', 'dataset_name', 'requires_review', 'configured_by_user_id'];

    protected function casts(): array
    {
        return ['requires_review' => 'boolean'];
    }
}
