<?php

namespace App\Enums;

enum ShaCoverageStatus: string
{
    case Complete = 'COMPLETE';
    case Partial = 'PARTIAL';
    case Zero = 'ZERO';
}
