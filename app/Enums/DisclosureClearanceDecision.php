<?php

namespace App\Enums;

enum DisclosureClearanceDecision: string
{
    case Pending = 'PENDING';
    case Cleared = 'CLEARED';
    case Suppressed = 'SUPPRESSED';
    case Generalized = 'GENERALIZED';
    case Rejected = 'REJECTED';
}
