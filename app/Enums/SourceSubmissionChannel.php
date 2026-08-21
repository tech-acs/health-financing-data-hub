<?php

namespace App\Enums;

enum SourceSubmissionChannel: string
{
    case Unknown = 'unknown';
    case File = 'file';
    case Api = 'api';
    case ExternalReference = 'external_reference';
    case ManualFallback = 'manual_fallback';
}
