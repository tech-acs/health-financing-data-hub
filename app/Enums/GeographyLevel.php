<?php

namespace App\Enums;

enum GeographyLevel: string
{
    case National = 'national';
    case Region = 'region';
    case Zone = 'zone';
    case Woreda = 'woreda';
    case Kebele = 'kebele';

    public function rank(): int
    {
        return match ($this) {
            self::National => 1,
            self::Region => 2,
            self::Zone => 3,
            self::Woreda => 4,
            self::Kebele => 5,
        };
    }
}
