<?php

namespace App\Services\Pixelforge;

use Illuminate\Http\Client\Response;
use RuntimeException;
use Throwable;

/**
 * An error returned by (or while talking to) the Pixelforge API.
 * Branch on $errorCode (https://pixelforge.promptedit.dev/docs#errors).
 */
class PixelforgeException extends RuntimeException
{
    public const INVALID_API_KEY = 'invalid_api_key';

    public const VALIDATION_FAILED = 'validation_failed';

    public const CONTENT_POLICY_VIOLATION = 'content_policy_violation';

    public const NOT_FOUND = 'not_found';

    public const IDEMPOTENCY_KEY_REUSED = 'idempotency_key_reused';

    public const RATE_LIMIT_EXCEEDED = 'rate_limit_exceeded';

    public const CONCURRENCY_LIMIT_EXCEEDED = 'concurrency_limit_exceeded';

    public const DAILY_LIMIT_EXCEEDED = 'daily_limit_exceeded';

    public const OVERLOADED = 'overloaded';

    /** Local code: the request never got a response (timeout / connection error). */
    public const CONNECTION_FAILED = 'connection_failed';

    /** Local code: the response wasn't in the documented error shape. */
    public const UNEXPECTED_RESPONSE = 'unexpected_response';

    /**
     * @param  array<string, list<string>>  $errors
     */
    public function __construct(
        string $message,
        public readonly string $errorCode,
        public readonly ?string $errorType = null,
        public readonly ?int $httpStatus = null,
        public readonly ?string $param = null,
        public readonly array $errors = [],
        public readonly ?int $retryAfter = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public static function fromResponse(Response $response): self
    {
        $error = $response->json('error');
        $retryAfter = $response->header('Retry-After');

        if (! is_array($error) || ! isset($error['code'])) {
            return new self(
                message: "Unexpected Pixelforge response (HTTP {$response->status()}).",
                errorCode: $response->status() >= 500 ? self::OVERLOADED : self::UNEXPECTED_RESPONSE,
                errorType: 'api_error',
                httpStatus: $response->status(),
                retryAfter: is_numeric($retryAfter) ? (int) $retryAfter : null,
            );
        }

        return new self(
            message: (string) ($error['message'] ?? $error['code']),
            errorCode: (string) $error['code'],
            errorType: $error['type'] ?? null,
            httpStatus: $response->status(),
            param: $error['param'] ?? null,
            errors: (array) ($error['errors'] ?? []),
            retryAfter: is_numeric($retryAfter) ? (int) $retryAfter : null,
        );
    }

    public static function connectionFailed(Throwable $previous): self
    {
        return new self(
            message: 'Could not reach Pixelforge: '.$previous->getMessage(),
            errorCode: self::CONNECTION_FAILED,
            errorType: 'connection_error',
            previous: $previous,
        );
    }

    public static function missingApiKey(): self
    {
        return new self(
            message: 'PIXELFORGE_API_KEY is not configured.',
            errorCode: self::INVALID_API_KEY,
            errorType: 'authentication_error',
        );
    }

    /**
     * Worth retrying after a short wait (ideally with the same Idempotency-Key).
     */
    public function isRetryable(): bool
    {
        return in_array($this->errorCode, [
            self::RATE_LIMIT_EXCEEDED,
            self::CONCURRENCY_LIMIT_EXCEEDED,
            self::OVERLOADED,
            self::CONNECTION_FAILED,
        ], true);
    }

    /**
     * We don't know whether the request was processed (no response). Retry with the SAME Idempotency-Key.
     */
    public function isAmbiguous(): bool
    {
        return $this->errorCode === self::CONNECTION_FAILED;
    }
}
