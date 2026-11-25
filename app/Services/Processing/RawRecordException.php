<?php

namespace App\Services\Processing;

class RawRecordException extends \RuntimeException
{
    /** @param array{record: int, line: int, offset: int} $location */
    public function __construct(\RuntimeException $previous, public readonly array $location)
    {
        parent::__construct($previous->getMessage(), 0, $previous);
    }
}
