<?php

namespace App\Enums;

enum IndicatorPeriodicity: string
{
    case Annual = 'annual';
    case FiscalYear = 'fiscal_year';
    case Quarterly = 'quarterly';
    case Monthly = 'monthly';
}
