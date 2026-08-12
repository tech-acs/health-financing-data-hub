<?php

namespace App\Enums;

enum SourceAuthorizationGrantStatus: string
{
    case Draft = 'DRAFT';
    case Review = 'REVIEW';
    case Active = 'ACTIVE';
    case Expired = 'EXPIRED';
    case Revoked = 'REVOKED';
    case Superseded = 'SUPERSEDED';
}
