<?php

declare(strict_types=1);

namespace VentiPay\Tests;

use VentiPay\HttpResponse;
use VentiPay\Internal\Clock;
use VentiPay\VentiPay;

abstract class TestCase extends \PHPUnit\Framework\TestCase
{
    /** A failure the client retries at once instead of backing off. */
    protected const RETRY_NOW = ['retry-after' => '0'];

    /** @var list<float> The waits of a call, in the order they were asked for, each one over at once and with no jitter. */
    protected array $waits = [];

    protected function setUp(): void
    {
        $this->waits = [];
        Clock::$sleep = function (float $seconds): void {
            $this->waits[] = $seconds;
        };
        Clock::$jitter = static fn(): float => 0.0;
    }

    protected function tearDown(): void
    {
        Clock::$sleep = null;
        Clock::$jitter = null;
    }

    /**
     * A client whose requests are answered from a script, and the script, which keeps what it was sent.
     *
     * @param list<array<string, mixed>|\Throwable|\Closure(Sent): HttpResponse> $answers
     * @param array{name: string, version?: string}|null $appInfo
     *
     * @return array{VentiPay, Script}
     */
    protected function client(
        array $answers = [],
        string $baseUrl = VentiPay::DEFAULT_BASE_URL,
        int|float $timeout = VentiPay::DEFAULT_TIMEOUT_SECONDS,
        int $maxRetries = VentiPay::DEFAULT_MAX_RETRIES,
        ?array $appInfo = null,
    ): array {
        $script = new Script($answers);

        return [new VentiPay('key_test_123', $baseUrl, $timeout, $maxRetries, $appInfo, $script), $script];
    }

    /**
     * The trace of the error a call ends in, as PHP shows it where it keeps the arguments of each call.
     * A PHP set to leave them out would hide the secret a test is there to find.
     *
     * @param \Closure(): mixed $call
     */
    protected static function traceOf(\Closure $call): string
    {
        $kept = ini_set('zend.exception_ignore_args', '0');
        try {
            $call();
        } catch (\Throwable $error) {
            return print_r($error->getTrace(), true);
        } finally {
            ini_set('zend.exception_ignore_args', (string) $kept);
        }
        self::fail('Expected an error');
    }

    /**
     * Runs what is expected to fail and returns the error, so a test can look at more than its message.
     *
     * @template T of \Throwable
     *
     * @param class-string<T> $class
     * @param \Closure(): mixed $call
     *
     * @return T
     */
    protected function caught(string $class, \Closure $call, ?string $message = null): \Throwable
    {
        try {
            $call();
        } catch (\Throwable $error) {
            self::assertInstanceOf($class, $error, $error->getMessage());
            if ($message !== null) {
                self::assertStringContainsString($message, $error->getMessage());
            }

            return $error;
        }
        self::fail("Expected {$class}");
    }
}
