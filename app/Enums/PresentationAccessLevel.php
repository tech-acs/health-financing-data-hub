<?php

namespace App\Enums;

enum PresentationAccessLevel: string
{
    case Public = 'public';
    case Authenticated = 'authenticated';
}
