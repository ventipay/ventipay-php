<?php

declare(strict_types=1);

namespace VentiPay;

/** What the API answered with, kept next to the parsed object as `lastResponse`. */
final class LastResponse
{
    /**
     * @param array<string, string> $headers By name in lower case.
     * @param string|null $requestId `X-Request-Id`: quote it when asking Venti about a request.
     * @param bool $idempotentReplayed True when the answer is the stored one of an earlier request with the same idempotency key.
     */
    public function __construct(
        public readonly int $status,
        public readonly array $headers,
        public readonly ?string $requestId,
        public readonly bool $idempotentReplayed,
    ) {}
}
