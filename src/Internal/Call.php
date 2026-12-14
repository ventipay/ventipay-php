<?php

declare(strict_types=1);

namespace VentiPay\Internal;

use VentiPay\HttpResponse;
use VentiPay\LastResponse;
use VentiPay\VentiPayConnectionError;
use VentiPay\VentiPayUnknownError;

/**
 * One call of a method: the request every attempt sends, and what to do after each.
 *
 * @internal
 */
final class Call
{
    private const INITIAL_RETRY_DELAY_SECONDS = 0.5;
    private const MAX_RETRY_DELAY_SECONDS = 8.0;
    private const MAX_RETRY_AFTER_SECONDS = 60.0;
    /** The first attempt is still running on the server: asking again at once only gets the same answer. */
    private const KEY_IN_USE_MIN_DELAY_SECONDS = 2.0;

    /** A gateway that could not reach the API, or the API shedding load: the request did not run. */
    private const RETRYABLE_STATUSES = [429, 502, 503, 504];
    private const IDEMPOTENCY_KEY_IN_USE = 'idempotency_key_in_use';
    private const NO_CONTENT = 204;

    private int $attempt = 0;

    /**
     * The first attempt that got no answer. If the retries then only find its
     * key still in use, this is the error that says what happened.
     */
    private ?VentiPayConnectionError $lost = null;

    /** @param array<string, string> $headers */
    public function __construct(
        public readonly string $method,
        public readonly string $url,
        public readonly array $headers,
        public readonly ?string $body,
        public readonly float $timeout,
        private readonly int $maxRetries,
    ) {}

    /** How long to wait before trying again an attempt that got no answer, or the error if this was the last. */
    public function afterLost(VentiPayConnectionError $error): float
    {
        if ($this->attempt >= $this->maxRetries) {
            throw $error;
        }
        $this->lost ??= $error;
        $delay = $this->backoff();
        $this->attempt++;

        return $delay;
    }

    /**
     * What the caller gets for a success, or how long to wait before asking again. An answer that is final
     * and not a success is thrown as its error.
     */
    public function afterAnswer(HttpResponse $response): Answer|float
    {
        $headers = array_change_key_case($response->headers, CASE_LOWER);
        $body = Json::parse($response->body);
        // A stored answer comes back the same every time, whatever its status.
        $isReplayed = ($headers['idempotent-replayed'] ?? null) === 'true';

        if ($response->status >= 200 && $response->status < 300) {
            return new Answer(
                $response->body === '' && $response->status === self::NO_CONTENT ? new \stdClass() : $body,
                new LastResponse($response->status, $headers, $headers['x-request-id'] ?? null, $isReplayed),
                $this->isWrite(),
            );
        }

        $failure = Errors::fromResponse($response->status, $body, $headers);
        $isKeyInUse = $failure->errorCode === self::IDEMPOTENCY_KEY_IN_USE;
        $isRetryable = !$isReplayed && (
            in_array($response->status, self::RETRYABLE_STATUSES, true)
            || $isKeyInUse
            // A write that failed on the server may have done part of its work; a read has not.
            || ($failure instanceof VentiPayUnknownError && !$this->isWrite())
        );
        if ($this->attempt >= $this->maxRetries || !$isRetryable) {
            throw $isKeyInUse && $this->lost !== null ? $this->lost : $failure;
        }

        $delay = $this->backoff();
        $asked = self::seconds($headers['retry-after'] ?? null);
        if ($asked !== null) {
            $delay = min($asked, self::MAX_RETRY_AFTER_SECONDS);
        } elseif ($isKeyInUse) {
            $delay = max($delay, self::KEY_IN_USE_MIN_DELAY_SECONDS);
        }
        $this->attempt++;

        return $delay;
    }

    private function isWrite(): bool
    {
        return $this->method !== 'GET';
    }

    private function backoff(): float
    {
        $backoff = min(self::INITIAL_RETRY_DELAY_SECONDS * 2 ** min($this->attempt, 10), self::MAX_RETRY_DELAY_SECONDS);

        // Jitter: clients that failed together do not come back together.
        return $backoff * (0.5 + Clock::jitter() / 2);
    }

    private static function seconds(?string $retryAfter): ?float
    {
        if ($retryAfter === null || !is_numeric($retryAfter)) {
            return null;
        }
        $seconds = (float) $retryAfter;

        return is_finite($seconds) && $seconds >= 0 ? $seconds : null;
    }
}
