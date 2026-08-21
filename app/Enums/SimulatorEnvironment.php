<?php

namespace App\Enums;

enum SimulatorEnvironment: string
{
    case Testing = 'testing';
    case Staging = 'staging';
    case Production = 'production';
}
