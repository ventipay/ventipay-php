<?php

declare(strict_types=1);

namespace VentiPay\Internal;

use VentiPay\VentiPayAuthError;
use VentiPay\VentiPayChargeError;
use VentiPay\VentiPayError;
use VentiPay\VentiPayIdempotencyError;
use VentiPay\VentiPayInvalidError;
use VentiPay\VentiPayNotFoundError;
use VentiPay\VentiPayRateLimitError;
use VentiPay\VentiPayRequestError;
use VentiPay\VentiPayUnknownError;

/** @internal */
final class Errors
{
    private const BY_TYPE = [
        'api_error' => VentiPayUnknownError::class,
        'authentication_error' => VentiPayAuthError::class,
        'charge_error' => VentiPayChargeError::class,
        'idempotency_error' => VentiPayIdempotencyError::class,
        'invalid_request_error' => VentiPayInvalidError::class,
        'rate_limit_error' => VentiPayRateLimitError::class,
        'request_error' => VentiPayRequestError::class,
    ];

    /**
     * The error for a response that was not a success. A body that is not the
     * API's error shape (a proxy's HTML page) still gives a typed error, by status.
     *
     * @param array<string, string> $headers
     */
    public static function fromResponse(int $status, mixed $body, array $headers): VentiPayError
    {
        $error = $body instanceof \stdClass && ($body->error ?? null) instanceof \stdClass ? $body->error : new \stdClass();
        $type = self::text($error->type ?? null);
        $code = self::text($error->code ?? null);

        $class = self::BY_TYPE[$type ?? ''] ?? self::byStatus($status);
        if ($type === 'invalid_request_error' && $code === 'not_found') {
            $class = VentiPayNotFoundError::class;
        }

        return new $class(
            self::text($error->message ?? null),
            type: $type,
            errorCode: $code,
            detail: self::text($error->detail ?? null),
            messages: Json::plain($error->messages ?? null),
            status: $status,
            requestId: $headers['x-request-id'] ?? null,
            headers: $headers,
        );
    }

    /** @return class-string<VentiPayError> */
    private static function byStatus(int $status): string
    {
        return match (true) {
            $status === 401, $status === 403 => VentiPayAuthError::class,
            $status === 409 => VentiPayIdempotencyError::class,
            $status === 429 => VentiPayRateLimitError::class,
            $status === 404 => VentiPayNotFoundError::class,
            $status >= 400 && $status < 500 => VentiPayInvalidError::class,
            default => VentiPayUnknownError::class,
        };
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }
}
