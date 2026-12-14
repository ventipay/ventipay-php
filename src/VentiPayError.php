<?php

declare(strict_types=1);

namespace VentiPay;

/**
 * Every failure the library reports.
 *
 * The API answers an error as `{ "error": { type, code, message, detail, messages } }`.
 * `type` says what kind of failure it is and picks the class; `errorCode` says
 * which one exactly and is what to branch on; `getMessage()` is the API's own
 * sentence for it, in Spanish.
 *
 * The class names are the ones Venti's other libraries use, so a `catch` reads
 * the same in each.
 */
class VentiPayError extends \Exception
{
    private const DEFAULT_MESSAGE = 'An error occurred while communicating with the Venti API';

    /**
     * @param string|null $type The API's error type (`invalid_request_error`, `charge_error`, ...).
     * @param string|null $errorCode The API's error code (`checkout_already_paid`, `insufficient_funds`, ...).
     * @param string|null $detail An optional complement to the code, such as which field is invalid.
     * @param mixed $messages Per-field messages of a validation error.
     * @param int|null $status HTTP status of the response, when there was one.
     * @param string|null $requestId `X-Request-Id` of the response: quote it when asking Venti about a failure.
     * @param array<string, string> $headers Headers of the response, by name in lower case.
     */
    final public function __construct(
        ?string $message = null,
        public readonly ?string $type = null,
        public readonly ?string $errorCode = null,
        public readonly ?string $detail = null,
        public readonly mixed $messages = null,
        public readonly ?int $status = null,
        public readonly ?string $requestId = null,
        public readonly array $headers = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message === null || $message === '' ? self::DEFAULT_MESSAGE : $message, 0, $previous);
    }
}
