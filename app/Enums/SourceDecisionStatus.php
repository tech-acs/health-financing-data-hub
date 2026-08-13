<?php

namespace App\Enums;

enum SourceDecisionStatus: string
{
    case Draft = 'DRAFT';
    case Review = 'REVIEW';
    case Approved = 'APPROVED';
    case Blocked = 'BLOCKED';
}
