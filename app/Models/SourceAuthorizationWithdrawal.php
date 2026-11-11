<?php

namespace App\Models;

use App\Models\Concerns\HasInstanceScope;
use Illuminate\Database\Eloquent\Model;

class SourceAuthorizationWithdrawal extends Model
{
    use HasInstanceScope;

    protected $fillable = ['source_authorization_grant_id', 'actor_user_id', 'country_code', 'concept', 'period', 'geography', 'operations', 'reason', 'retention_status', 'retention_reviewed_by_user_id', 'retention_reviewed_at', 'retention_review_note'];

    protected function casts(): array
    {
        return ['operations' => 'array', 'retention_reviewed_at' => 'datetime'];
    }
}
