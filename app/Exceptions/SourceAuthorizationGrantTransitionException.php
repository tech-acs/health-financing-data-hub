<?php

namespace App\Exceptions;

use App\Enums\SourceAuthorizationGrantStatus;
use App\Models\SourceAuthorizationGrant;
use RuntimeException;

class SourceAuthorizationGrantTransitionException extends RuntimeException
{
    public static function invalid(
        SourceAuthorizationGrant $grant,
        SourceAuthorizationGrantStatus|array $expectedStatuses,
        SourceAuthorizationGrantStatus $actualStatus,
    ): self {
        return new self($grant, $expectedStatuses, $actualStatus);
    }

    public function __construct(
        public SourceAuthorizationGrant $grant,
        SourceAuthorizationGrantStatus|array $expectedStatuses,
        public SourceAuthorizationGrantStatus $actualStatus,
    ) {
        $this->expectedStatuses = is_array($expectedStatuses) ? $expectedStatuses : [$expectedStatuses];
        parent::__construct(sprintf(
            'Grant %d must be one of %s, but is %s.',
            $grant->id,
            implode(', ', array_map(fn (SourceAuthorizationGrantStatus $status): string => $status->value, $this->expectedStatuses)),
            $actualStatus->value,
        ));
    }

    /** @var array<int, SourceAuthorizationGrantStatus> */
    public readonly array $expectedStatuses;
}
