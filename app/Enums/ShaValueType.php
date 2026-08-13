<?php

namespace App\Enums;

enum ShaValueType: string
{
    case Reported = 'REPORTED';
    case Estimated = 'ESTIMATED';
    case Interpolated = 'INTERPOLATED';
    case Extrapolated = 'EXTRAPOLATED';
    case Modeled = 'MODELED';
    case Unknown = 'UNKNOWN';
}
