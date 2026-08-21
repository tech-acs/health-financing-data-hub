<?php

namespace App\Enums;

enum SourceIngestionAdapterKey: string
{
    case FileParser = 'file_parser';
    case Aggregation = 'aggregation';
    case OpenHimGateway = 'openhim_gateway';
    case ApiPull = 'api_pull';
    case EventInput = 'event_input';
}
