<?php

namespace App\Enums;

enum IndicatorContractStatus: string
{
    case Draft = 'DRAFT';
    case Review = 'REVIEW';
    case Approved = 'APPROVED';
    case Retired = 'RETIRED';
}
