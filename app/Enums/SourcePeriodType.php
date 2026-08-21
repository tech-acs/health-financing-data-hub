<?php

namespace App\Enums;

enum SourcePeriodType: string
{
    case CalendarYear = 'calendar_year';
    case FiscalYear = 'fiscal_year';
    case Quarter = 'quarter';
    case Month = 'month';
}
