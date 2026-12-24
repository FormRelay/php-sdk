<?php

declare(strict_types=1);

namespace FormRelay;

use RuntimeException;

/**
 * The submission does not open with the keys it names, or holds something
 * that this version does not know.
 */
final class UnreadableSubmissionException extends RuntimeException
{
    public function __construct(string $reason)
    {
        parent::__construct("This submission can't be opened. {$reason}");
    }
}
