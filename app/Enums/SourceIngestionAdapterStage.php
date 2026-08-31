<?php

namespace App\Enums;

enum SourceIngestionAdapterStage: string
{
    case Acquisition = 'acquisition';
    case Decoding = 'decoding';
    case Transformation = 'transformation';
}
