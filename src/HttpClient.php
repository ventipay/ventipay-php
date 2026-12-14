<?php

declare(strict_types=1);

namespace VentiPay;

/**
 * What sends a request over the network. The library has its own, CurlHttpClient;
 * give the client another to put something else in its place (a test double, a
 * client of your framework):
 *
 *     $venti = new VentiPay('key_...', httpClient: $mine);
 */
interface HttpClient
{
    /**
     * Sends one request and returns the answer, whatever its status.
     *
     * @param string $method `GET`, `POST`, `PUT`, `PATCH` or `DELETE`.
     * @param array<string, string> $headers They carry the API key: mark the parameter `#[\SensitiveParameter]` in your
     *                                       own client too, so PHP (8.2 or newer) keeps it out of the trace of an error.
     * @param float $timeout Seconds the request may take as a whole. `0.0` is no limit.
     *
     * @throws VentiPayConnectionError When no answer arrived, and VentiPayTimeoutError when it did not arrive in time.
     *                                 Either is retried; any other exception is not.
     */
    public function send(string $method, string $url, #[\SensitiveParameter] array $headers, ?string $body, float $timeout): HttpResponse;
}
