<?php

namespace App\Enums;

enum ShaAccountStatus: string
{
    case Draft = 'DRAFT';
    case Review = 'REVIEW';
    case Approved = 'APPROVED';
    case Rejected = 'REJECTED';
}
