<?php

namespace App\Enums;

enum SourceIngestionAdapterKey: string
{
    case FileUpload = 'file_upload';
    case FileParser = 'file_parser';
    case Aggregation = 'aggregation';
    case OpenHimGateway = 'openhim_gateway';
    case ApiPull = 'api_pull';
    case SftpPickup = 'sftp_pickup';
    case EventInput = 'event_input';
}
