<?php

namespace App\Enums;

enum SourceIngestionPipelineStatus: string
{
    case Draft = 'DRAFT';
    case Active = 'ACTIVE';
    case Retired = 'RETIRED';
}
