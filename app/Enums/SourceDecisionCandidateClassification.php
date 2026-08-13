<?php

namespace App\Enums;

enum SourceDecisionCandidateClassification: string
{
    case Candidate = 'CANDIDATE';
    case Selected = 'SELECTED';
    case Corroborating = 'CORROBORATING';
    case Rejected = 'REJECTED';
}
