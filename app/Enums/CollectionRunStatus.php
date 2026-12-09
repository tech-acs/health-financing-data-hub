<?php

namespace App\Enums;

enum CollectionRunStatus: string
{
    case Running = 'RUNNING';
    case Collected = 'COLLECTED';
    case Unchanged = 'UNCHANGED';
    case Quarantined = 'QUARANTINED';
    case Failed = 'FAILED';
}
