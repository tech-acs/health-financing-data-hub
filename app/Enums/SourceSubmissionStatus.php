<?php

namespace App\Enums;

enum SourceSubmissionStatus: string
{
    case Staged = 'STAGED';
    case Quarantined = 'QUARANTINED';
}
