<?php

namespace App\Enums;

enum ReferenceInputStatus: string
{
    case Draft = 'DRAFT';
    case Review = 'REVIEW';
    case Approved = 'APPROVED';
    case Retired = 'RETIRED';
}
