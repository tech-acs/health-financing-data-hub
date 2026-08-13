<?php

namespace App\Enums;

enum StatisticalReleasePackageStatus: string
{
    case Draft = 'DRAFT';
    case Review = 'REVIEW';
    case Approved = 'APPROVED';
    case Rejected = 'REJECTED';
    case Superseded = 'SUPERSEDED';
    case Withdrawn = 'WITHDRAWN';
}
