<?php

namespace App\Enums;

enum ShaReconciliationStatus: string
{
    case Pass = 'PASS';
    case Fail = 'FAIL';
}
