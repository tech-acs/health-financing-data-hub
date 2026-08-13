<?php

namespace App\Enums;

enum SourceAuthorizationGrantEventType: string
{
    case Created = 'grant_created';
    case SubmittedForReview = 'submitted_for_review';
    case Activated = 'activated';
    case Expired = 'expired';
    case Revoked = 'revoked';
    case Superseded = 'superseded';
}
