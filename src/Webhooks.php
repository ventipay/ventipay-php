<?php

declare(strict_types=1);

namespace VentiPay;

/**
 * The webhooks resource of the API, plus the helpers to verify a delivery.
 *
 * Venti signs every delivery with the endpoint's secret and sends the result
 * in the `venti-signature` header:
 *
 *     venti-signature: t=<unix seconds>,v1=<hex HMAC-SHA256 of "<t>.<body>">
 *
 * Verify with the body exactly as it arrived, before any JSON parsing: parsing
 * and serializing again can change it.
 *
 *     $event = $venti->webhooks->constructEvent($rawBody, $_SERVER['HTTP_VENTI_SIGNATURE'] ?? null, $secret);
 *
 * The helpers need no client: `Webhooks::constructEvent(...)` is the same call.
 */
final class Webhooks extends Resources\Webhooks
{
    public const SIGNATURE_HEADER = 'venti-signature';
    public const DEFAULT_TOLERANCE_SECONDS = 300;

    /**
     * Verifies a delivery and returns its event.
     *
     * @param string $payload The raw body of the request.
     * @param string|list<string>|null $header The `venti-signature` header.
     * @param int|float $tolerance How old a delivery may be, in seconds. Only `0` turns the check off.
     * @param int|null $now The current time in unix seconds, for tests.
     *
     * @throws VentiPaySignatureVerificationError When the delivery is not one Venti signed with this secret, or is too old.
     * @throws VentiPayError When what was given cannot be verified at all: a tolerance that is not one, a body that is not an event.
     */
    public static function constructEvent(
        string $payload,
        string|array|null $header,
        #[\SensitiveParameter]
        string $secret,
        int|float $tolerance = self::DEFAULT_TOLERANCE_SECONDS,
        ?int $now = null,
    ): WebhookEvent {
        self::verifySignature($payload, $header, $secret, $tolerance, $now);
        $event = json_decode($payload);
        if (!$event instanceof \stdClass) {
            throw new VentiPayError('The webhook payload is not the JSON of an event');
        }

        return new WebhookEvent($event);
    }

    /**
     * Throws VentiPaySignatureVerificationError unless `$header` is a valid, recent
     * signature of `$payload` by `$secret`.
     *
     * @param string $payload The raw body of the request.
     * @param string|list<string>|null $header The `venti-signature` header.
     * @param int|float $tolerance How old a delivery may be, in seconds. Only `0` turns the check off.
     * @param int|null $now The current time in unix seconds, for tests.
     *
     * @throws VentiPaySignatureVerificationError When the delivery is not one Venti signed with this secret, or is too old.
     * @throws VentiPayError When what was given cannot be verified at all: a tolerance that is not one, a body that is not an event.
     */
    public static function verifySignature(
        string $payload,
        string|array|null $header,
        #[\SensitiveParameter]
        string $secret,
        int|float $tolerance = self::DEFAULT_TOLERANCE_SECONDS,
        ?int $now = null,
    ): void {
        if ($secret === '') {
            throw new VentiPaySignatureVerificationError('A webhook secret is required to verify a signature');
        }
        if (is_nan((float) $tolerance) || $tolerance < 0) {
            throw new VentiPayError('tolerance must be a number of seconds, 0 or more (0 turns the check off)');
        }
        $value = is_array($header) ? reset($header) : $header;
        if (!is_string($value) || $value === '') {
            throw new VentiPaySignatureVerificationError('The ' . self::SIGNATURE_HEADER . ' header is missing');
        }
        [$timestamp, $signatures] = self::parseHeader($value);
        if ($timestamp === null || preg_match('/^[0-9]+$/D', $timestamp) !== 1 || $signatures === []) {
            throw new VentiPaySignatureVerificationError('The ' . self::SIGNATURE_HEADER . ' header is malformed');
        }

        $expected = self::sign($timestamp, $payload, $secret);
        $matches = array_filter($signatures, static fn(string $signature): bool => hash_equals($expected, strtolower($signature)));
        if ($matches === []) {
            throw new VentiPaySignatureVerificationError(
                'The webhook signature does not match the payload: check the secret, and that the body is the raw one',
            );
        }

        if ($tolerance > 0 && abs(($now ?? time()) - (int) $timestamp) > $tolerance) {
            throw new VentiPaySignatureVerificationError('The time of the webhook is outside the tolerance: it is too old, or the clocks disagree');
        }
    }

    /** A signature header for `$payload`, to test your own endpoint. */
    public static function generateTestHeader(string $payload, #[\SensitiveParameter] string $secret, ?int $timestamp = null): string
    {
        $at = (string) ($timestamp ?? time());

        return "t={$at},v1=" . self::sign($at, $payload, $secret);
    }

    /** @return array{string|null, list<string>} The timestamp and the signatures. */
    private static function parseHeader(string $header): array
    {
        $timestamp = null;
        $signatures = [];
        foreach (explode(',', $header) as $part) {
            [$key, $value] = array_map(trim(...), explode('=', $part, 2) + [1 => '']);
            if ($key === 't') {
                $timestamp = $value;
            } elseif ($key === 'v1') {
                $signatures[] = $value;
            }
        }

        return [$timestamp, $signatures];
    }

    private static function sign(string $timestamp, string $payload, string $secret): string
    {
        return hash_hmac('sha256', "{$timestamp}.{$payload}", $secret);
    }
}
