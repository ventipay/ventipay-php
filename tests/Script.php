<?php

declare(strict_types=1);

namespace VentiPay\Tests;

use PHPUnit\Framework\AssertionFailedError;
use VentiPay\HttpClient;
use VentiPay\HttpResponse;

/**
 * A server that answers from a script, one entry per request, and records what it was sent.
 *
 * An answer is `['status' => 200, 'headers' => [...], 'body' => ...]` with any of its keys left out,
 * something to throw in its place, or a function that is given the request.
 */
final class Script implements HttpClient
{
    /** @var list<Sent> */
    public array $sent = [];

    /** @param list<array<string, mixed>|\Throwable|\Closure(Sent): HttpResponse> $answers */
    public function __construct(public array $answers) {}

    public function send(string $method, string $url, array $headers, ?string $body, float $timeout): HttpResponse
    {
        $sent = $this->sent[] = new Sent($method, $url, $headers, $body, $timeout);
        $answer = array_shift($this->answers);
        if ($answer === null) {
            throw new AssertionFailedError('unexpected request #' . count($this->sent) . ": {$method} {$url}");
        }
        if ($answer instanceof \Throwable) {
            throw $answer;
        }
        if ($answer instanceof \Closure) {
            return $answer($sent);
        }
        $content = $answer['body'] ?? '';
        /** @var array<string, string> $answered */
        $answered = $answer['headers'] ?? [];
        /** @var int $status */
        $status = $answer['status'] ?? 200;

        return new HttpResponse($status, $answered, is_string($content) ? $content : json_encode($content, JSON_THROW_ON_ERROR));
    }
}
