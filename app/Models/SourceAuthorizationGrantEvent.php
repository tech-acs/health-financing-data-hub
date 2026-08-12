<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SourceAuthorizationGrantEvent extends Model
{
    protected static function booted(): void
    {
        static::updating(fn (): never => throw new \LogicException('Source grant events are immutable.'));
        static::deleting(fn (): never => throw new \LogicException('Source grant events are immutable.'));
    }

    protected $fillable = [
        'source_authorization_grant_id', 'source_owner_id', 'actor_user_id', 'country_code', 'event_type',
        'from_status', 'to_status', 'reason', 'evidence_uri', 'superseded_by_id',
    ];
}
