<?php

namespace App\Enums;

enum ShaReconciliationStatus: string
{
    case Pass = 'PASS';
    case Fail = 'FAIL';
    case InsufficientData = 'INSUFFICIENT_DATA';
    case NotApplicable = 'NOT_APPLICABLE';
}
