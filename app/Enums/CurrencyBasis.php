<?php

namespace App\Enums;

enum CurrencyBasis: string
{
    case CurrentLocalCurrency = 'current_local_currency';
    case ConstantLocalCurrency = 'constant_local_currency';
    case CurrentUsd = 'current_usd';
    case ConstantUsd = 'constant_usd';
    case NotApplicable = 'not_applicable';
}
