<?php

namespace App\Enums;

enum PresentationModule: string
{
    case ExecutivePolicyDashboard = 'executive-policy-dashboard';
    case MatrixTables = 'matrix-tables';
    case IndicatorExplorer = 'indicator-explorer';
    case NationalReports = 'national-reports';
}
