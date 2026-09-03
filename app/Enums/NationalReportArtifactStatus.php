<?php

namespace App\Enums;

enum NationalReportArtifactStatus: string
{
    case Generating = 'GENERATING';
    case Failed = 'FAILED';
    /** @deprecated Retained so artifacts created before the lifecycle migration remain readable. */
    case Generated = 'GENERATED';
    case Draft = 'DRAFT';
    case Review = 'REVIEW';
    case Published = 'PUBLISHED';
    case Superseded = 'SUPERSEDED';
    case Withdrawn = 'WITHDRAWN';
}
