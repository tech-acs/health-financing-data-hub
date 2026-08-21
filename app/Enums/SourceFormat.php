<?php

namespace App\Enums;

enum SourceFormat: string
{
    case Csv = 'CSV';
    case Xlsx = 'XLSX';
    case Json = 'JSON';
    case Pdf = 'PDF';
}
