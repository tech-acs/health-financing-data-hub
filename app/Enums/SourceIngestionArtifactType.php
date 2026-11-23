<?php

namespace App\Enums;

enum SourceIngestionArtifactType: string
{
    case UploadedFile = 'uploaded_file';
    case ExternalSource = 'external_source';
    case PreservedPayload = 'preserved_payload';
    case SourceRecords = 'source_records';
}
