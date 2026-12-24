<?php

declare(strict_types=1);

namespace FormRelay;

use RuntimeException;

/**
 * The team did not give this app the key that the submission is locked with.
 */
final class MissingKeyException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('This app has no key for the submission.');
    }
}
