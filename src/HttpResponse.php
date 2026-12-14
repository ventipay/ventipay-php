<?php

declare(strict_types=1);

namespace VentiPay;

/** What a server answered, as an HttpClient hands it to the library. */
final class HttpResponse
{
    /** @param array<string, string> $headers */
    public function __construct(
        public readonly int $status,
        public readonly array $headers,
        public readonly string $body,
    ) {}
}
