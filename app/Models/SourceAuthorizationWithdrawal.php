<?php

namespace App\Models;

use App\Models\Concerns\HasInstanceScope;
use Illuminate\Database\Eloquent\Model;

class SourceAuthorizationWithdrawal extends Model
{
    use HasInstanceScope;

    protected $fillable = ['source_authorization_grant_id', 'actor_user_id', 'country_code', 'concept', 'period', 'geography', 'operations', 'reason'];

    protected function casts(): array
    {
        return ['operations' => 'array'];
    }
}
