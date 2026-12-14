<?php

declare(strict_types=1);

namespace VentiPay;

/**
 * The library's own HttpClient, over the curl extension. It keeps its connection
 * open between requests. With no timeout (`0`), curl still gives up on a connection
 * it cannot open after its own 5 minutes.
 *
 * It takes options of curl for what the library does not decide, such as a proxy:
 *
 *     $venti = new VentiPay('key_...', httpClient: new CurlHttpClient([CURLOPT_PROXY => 'http://proxy.local:8080']));
 */
final class CurlHttpClient implements HttpClient
{
    private const WRITES = ['POST', 'PUT', 'PATCH'];

    private ?\CurlHandle $handle = null;

    /** @param array<int, mixed> $options Options of curl (`CURLOPT_*`), applied before the ones of each request. */
    public function __construct(private readonly array $options = []) {}

    public function send(string $method, string $url, #[\SensitiveParameter] array $headers, ?string $body, float $timeout): HttpResponse
    {
        // Checked here, so what curl then reports about a protocol can only be about the answer.
        if ($method === '' || preg_match('#^https?://#i', $url) !== 1) {
            throw new VentiPayError('The request cannot be sent: it has no method, or its URL is not an http or https one');
        }
        $handle = $this->handle ??= curl_init();
        curl_reset($handle);

        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = "{$name}: {$value}";
        }
        // Without it curl asks before sending a large body and waits for the go-ahead.
        $lines[] = 'Expect:';
        if (!array_key_exists('content-type', array_change_key_case($headers, CASE_LOWER))) {
            // And calls a body a form when nothing says what it is.
            $lines[] = 'Content-Type:';
        }
        // A write with nothing to send still says how long its body is: some servers refuse one that does not.
        $content = $body ?? (in_array($method, self::WRITES, true) ? '' : null);

        $answered = [];
        $milliseconds = (int) ceil($timeout * 1000);
        // curl stops at the first option it refuses and leaves the ones after it unset.
        $areOwnOptionsSet = curl_setopt_array($handle, $this->options + [
            // Compressed answers, in every encoding this curl reads.
            CURLOPT_ENCODING => '',
        ]);
        if (!$areOwnOptionsSet) {
            throw new VentiPayError('The request cannot be sent: curl refused an option given to CurlHttpClient');
        }
        $areSet = curl_setopt_array($handle, [
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT_MS => $milliseconds,
            CURLOPT_CONNECTTIMEOUT_MS => $milliseconds,
            // A limit under a second needs it where the name of the server is resolved with signals.
            CURLOPT_NOSIGNAL => true,
            CURLOPT_HEADERFUNCTION => static function (\CurlHandle $handle, string $line) use (&$answered): int {
                if (str_starts_with($line, 'HTTP/')) {
                    // The headers of the answer itself, not of an interim one before it.
                    $answered = [];
                } elseif (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $name = strtolower(trim($name));
                    $answered[$name] = isset($answered[$name]) ? "{$answered[$name]}, " . trim($value) : trim($value);
                }

                return strlen($line);
            },
        ] + ($content === null ? [] : [CURLOPT_POSTFIELDS => $content]));
        if (!$areSet) {
            throw new VentiPayError("The request cannot be sent: curl refused its URL, its headers or a timeout of {$timeout} s");
        }

        $answer = curl_exec($handle);
        if (!is_string($answer)) {
            throw $this->failure(curl_errno($handle), curl_error($handle), $timeout);
        }

        return new HttpResponse((int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), $answered, $answer);
    }

    private function failure(int $code, string $reason, float $timeout): VentiPayError
    {
        if ($code === CURLE_OPERATION_TIMEDOUT) {
            return new VentiPayTimeoutError("The Venti API did not answer within {$timeout} s");
        }
        // The one failure that is sure to come before anything was written, which sending again would not change.
        if ($code === CURLE_URL_MALFORMAT) {
            return new VentiPayError("The request cannot be sent: {$reason}");
        }

        return new VentiPayConnectionError("Could not reach the Venti API: {$reason}");
    }
}
