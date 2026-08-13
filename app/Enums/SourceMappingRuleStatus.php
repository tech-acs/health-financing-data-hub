<?php

namespace App\Enums;

enum SourceMappingRuleStatus: string
{
    case Draft = 'DRAFT';
    case Approved = 'APPROVED';
    case Retired = 'RETIRED';
}
