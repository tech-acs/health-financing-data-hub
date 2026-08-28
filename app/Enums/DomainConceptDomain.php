<?php

namespace App\Enums;

enum DomainConceptDomain: string
{
    case HealthExpenditure = 'health_expenditure';
    case FinancingSystem = 'financing_system';
    case PublicFinance = 'public_finance';
    case HealthSystem = 'health_system';
    case EconomicAndPopulationContext = 'economic_and_population_context';
}
