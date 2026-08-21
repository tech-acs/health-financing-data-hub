<?php

namespace App\Enums;

enum SourceAuthorizationOperation: string
{
    case Access = 'access';
    case Staging = 'staging';
    case Replay = 'replay';
    case Review = 'review';
    case Transformation = 'transformation';
    case Retention = 'retention';
    case Reuse = 'reuse';
    case Publication = 'publication';
}
