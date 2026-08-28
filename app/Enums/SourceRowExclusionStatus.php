<?php

namespace App\Enums;

enum SourceRowExclusionStatus: string
{
    case Draft = 'DRAFT';
    case Approved = 'APPROVED';
    case Rejected = 'REJECTED';
    case Superseded = 'SUPERSEDED';
}
