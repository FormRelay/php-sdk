<?php

declare(strict_types=1);

namespace FormRelay;

use RuntimeException;

/**
 * FormRelay refused the request. The message says why, in words for a
 * developer.
 */
final class ApiException extends RuntimeException
{
    /**
     * @param  int  $status  The HTTP status, such as 404 when the form does not exist or is another team's.
     * @param  array<string, list<string>>  $errors  What is wrong with the values, by key. Only with status 422.
     */
    private function __construct(
        string $message,
        public readonly int $status,
        public readonly array $errors,
    ) {
        parent::__construct($message, $status);
    }

    /**
     * @internal
     *
     * @param  array<string, mixed>  $problem  A problem document (RFC 9457).
     */
    public static function from(int $status, array $problem): self
    {
        $message = $problem['detail'] ?? $problem['message'] ?? null;
        $errors = $problem['errors'] ?? null;

        return new self(
            is_string($message) ? $message : "FormRelay answered with HTTP {$status}.",
            $status,
            is_array($errors) ? $errors : [],
        );
    }
}
