<?php

namespace App\Enums;

enum DerivedIndicatorQualityStatus: string
{
    case Pass = 'PASS';
    case Partial = 'PARTIAL';
}
