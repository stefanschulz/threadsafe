<?php

declare(strict_types=1);

namespace ThreadSafe\Api;

use RuntimeException;

/** A client cannot be stored or read. */
final class ApiException extends RuntimeException
{
}
