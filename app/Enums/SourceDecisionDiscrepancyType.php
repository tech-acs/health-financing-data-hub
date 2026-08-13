<?php

namespace App\Enums;

enum SourceDecisionDiscrepancyType: string
{
    case None = 'NONE';
    case Source = 'SOURCE';
    case Semantic = 'SEMANTIC';
    case PeriodDenominator = 'PERIOD_DENOMINATOR';
    case Reconciliation = 'RECONCILIATION';
}
