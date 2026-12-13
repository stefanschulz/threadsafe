<?php

declare(strict_types=1);

namespace ThreadSafe\Api;

use RuntimeException;

/** A signed request that is not accepted: a reason code for the program and a sentence for a person (docs/PHASE19.md 3.2). */
final class ApiRefusal extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message, public readonly int $status, public readonly ?int $retryAfter = null)
    {
        parent::__construct($message);
    }
}
