<?php

namespace App\Enums;

enum ReferenceInputDataType: string
{
    case Reported = 'REPORTED';
    case Estimated = 'ESTIMATED';
    case Interpolated = 'INTERPOLATED';
    case Extrapolated = 'EXTRAPOLATED';
    case Modeled = 'MODELED';
}
