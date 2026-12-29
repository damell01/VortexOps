<?php

namespace App\Exceptions;

use App\Models\WeeklyPayoutBatch;
use RuntimeException;

/** A known payroll period conflict, distinct from an unexpected calculation failure. */
final class PayRunOverlap extends RuntimeException
{
    public function __construct(public readonly WeeklyPayoutBatch $conflict, string $message)
    {
        parent::__construct($message);
    }
}
