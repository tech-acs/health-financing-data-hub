<?php

namespace App\Enums;

enum SourceRowStatus: string
{
    case Unmapped = 'UNMAPPED';
    case Mapped = 'MAPPED';
    case Review = 'REVIEW';
    case Excluded = 'EXCLUDED';
    case Resolved = 'RESOLVED';
}
