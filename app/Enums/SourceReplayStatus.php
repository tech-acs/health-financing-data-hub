<?php

namespace App\Enums;

enum SourceReplayStatus: string
{
    case Pending = 'PENDING';
    case Blocked = 'BLOCKED';
    case Running = 'RUNNING';
    case Completed = 'COMPLETED';
    case Failed = 'FAILED';
}
