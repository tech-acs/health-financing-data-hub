<?php

namespace App\Enums;

enum SourceSubmissionChannel: string
{
    case File = 'file';
    case ExternalReference = 'external_reference';
    case ManualFallback = 'manual_fallback';
}
