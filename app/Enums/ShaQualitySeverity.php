<?php

namespace App\Enums;

enum ShaQualitySeverity: string
{
    case Critical = 'CRITICAL';
    case Warning = 'WARNING';
    case Info = 'INFO';
}
