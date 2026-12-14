<?php

declare(strict_types=1);

namespace VentiPay;

use VentiPay\Internal\Answer;
use VentiPay\Internal\Call;
use VentiPay\Internal\Clock;
use VentiPay\Internal\Json;
use VentiPay\Internal\Multipart;
use VentiPay\Internal\Params;
use VentiPay\Internal\Query;
use VentiPay\Resources\Resources;

/**
 * The Venti API client.
 *
 *     $venti = new \VentiPay\VentiPay('key_...');
 *     $checkout = $venti->checkouts->create(['currency' => 'clp', 'items' => [['unit_price' => 19990, 'quantity' => 1]]]);
 *
 * The resources ($venti->checkouts, $venti->customers, ...) and their types are
 * generated from the API's OpenAPI document (scripts/generate.php).
 *
 * Every write (anything but GET) is sent with an `Idempotency-Key`, so a retry
 * after a timeout or a dropped connection gets the first attempt's answer
 * instead of creating a second payment. Pass your own key to make a retry of
 * yours, in another process or after a crash, safe in the same way.
 */
final class VentiPay
{
    use Resources;

    public const VERSION = '0.1.0';
    public const DEFAULT_BASE_URL = 'https://api.ventipay.com/v1';
    public const DEFAULT_TIMEOUT_SECONDS = 60.0;
    public const DEFAULT_MAX_RETRIES = 2;

    private const METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'];
    private const IDEMPOTENCY_KEY_MAX_LENGTH = 255;
    /** The longest wait curl takes, which counts it in milliseconds. */
    private const MAX_TIMEOUT_SECONDS = 2_147_483;
    private const SPACE_OR_CONTROL = '/[\x00-\x20\x7F]/';
    private const NOT_STORED = 'A client cannot be stored or restored: its API key does not go with it. Create the client where it is used';

    public readonly string $baseUrl;
    public readonly float $timeout;
    public readonly int $maxRetries;

    /**
     * The `Authorization` header of every client, by the holder of each. It is kept apart from the
     * client: whatever shows or stores an object by walking its properties (a dump, a cast to array)
     * would find the API key in one of them.
     *
     * @var \WeakMap<\stdClass, string>|null
     */
    private static ?\WeakMap $authorizations = null;

    /** What this client's key is kept under. A copy of the client has the same one, and so the same key. */
    private readonly \stdClass $keyHolder;
    private readonly string $userAgent;
    private readonly HttpClient $http;

    /**
     * @param string $baseUrl The server.
     * @param int|float $timeout Seconds an attempt may take, as a whole. `0` sets no limit.
     * @param int $maxRetries How many times a failed request is tried again.
     * @param array{name: string, version?: string}|null $appInfo Your integration, appended to the `User-Agent`:
     *                                                            `['name' => 'my-plugin', 'version' => '1.2.0']`.
     * @param HttpClient|null $httpClient What sends the requests, instead of the library's own (a proxy, a test double).
     */
    public function __construct(
        #[\SensitiveParameter]
        string $apiKey,
        string $baseUrl = self::DEFAULT_BASE_URL,
        int|float $timeout = self::DEFAULT_TIMEOUT_SECONDS,
        int $maxRetries = self::DEFAULT_MAX_RETRIES,
        ?array $appInfo = null,
        ?HttpClient $httpClient = null,
    ) {
        if (trim($apiKey) === '') {
            throw new VentiPayError("An API key is required: new VentiPay('key_...')");
        }
        if (preg_match(self::SPACE_OR_CONTROL, $apiKey) === 1) {
            // A key read from a file with its line break would be sent with it, and refused as a wrong key.
            throw new VentiPayError('The API key must not carry spaces or line breaks: trim it where it is read');
        }
        $this->baseUrl = self::checkBaseUrl($baseUrl);
        $this->timeout = self::checkTimeout($timeout);
        $this->maxRetries = self::checkMaxRetries('maxRetries', $maxRetries);
        $this->keyHolder = new \stdClass();
        self::$authorizations ??= new \WeakMap();
        self::$authorizations[$this->keyHolder] = 'Basic ' . base64_encode("{$apiKey}:");
        $app = '';
        if ($appInfo !== null) {
            $app = ' ' . self::checkHeaderValue('appInfo.name', $appInfo['name'] ?? null);
            if (($appInfo['version'] ?? '') !== '') {
                $app .= '/' . self::checkHeaderValue('appInfo.version', $appInfo['version']);
            }
        }
        $this->userAgent = 'ventipay-php/' . self::VERSION . ' php/' . PHP_VERSION . $app;
        $this->http = $httpClient ?? new CurlHttpClient();
        $this->createResources();
    }

    /**
     * Sends a request to the API and returns its answer: an object, or a list of them. For an
     * operation the library has no method for yet; `$path` goes after the base URL (`/checkouts`)
     * and `$body` is sent as JSON. An upload gives `$form` in its place: its fields, each a string,
     * a File or a list of files.
     *
     * @param array<string, mixed> $query
     * @param array{idempotency_key?: string, timeout?: int|float, max_retries?: int, headers?: array<string, string>} $options
     * @param array<array-key, string|File|list<File>> $form A name that is a number is one PHP hands over as a number.
     *
     * @return VentiObject|Collection<VentiObject>
     *
     * @throws VentiPayError
     */
    public function request(string $method, string $path, array $query = [], mixed $body = null, array $options = [], array $form = []): VentiObject|Collection
    {
        return $this->call($method, $path, $query, $body, Params::formOf($form), $options)->any();
    }

    /**
     * What every method of the library goes through: authentication, JSON,
     * timeouts, and retries that cannot run an operation twice.
     *
     * @internal
     *
     * @param array<array-key, mixed> $query
     * @param array<array-key, mixed> $options
     */
    public function call(string $method, string $path, array $query = [], mixed $body = null, ?Multipart $form = null, array $options = []): Answer
    {
        $call = $this->prepare($method, $path, $query, $body, $form, $options);
        while (true) {
            try {
                $response = $this->http->send($call->method, $call->url, $call->headers, $call->body, $call->timeout);
            } catch (VentiPayConnectionError $error) {
                Clock::sleep($call->afterLost($error));

                continue;
            }
            $outcome = $call->afterAnswer($response);
            if ($outcome instanceof Answer) {
                return $outcome;
            }
            Clock::sleep($outcome);
        }
    }

    /**
     * The API key stays out of what the client shows of itself.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['baseUrl' => $this->baseUrl, 'timeout' => $this->timeout, 'maxRetries' => $this->maxRetries];
    }

    /** The API key does not go where a client would be stored: a queue, a cache, a session. */
    public function __serialize(): never
    {
        throw new VentiPayError(self::NOT_STORED);
    }

    /** @param array<array-key, mixed> $data */
    public function __unserialize(array $data): never
    {
        throw new VentiPayError(self::NOT_STORED);
    }

    /**
     * @param array<array-key, mixed> $query
     * @param array<array-key, mixed> $options
     */
    private function prepare(string $method, string $path, array $query, mixed $body, ?Multipart $form, array $options): Call
    {
        if (!in_array($method, self::METHODS, true)) {
            throw new VentiPayError('The method must be one of ' . implode(', ', self::METHODS));
        }
        $unknown = array_diff(array_keys($options), Params::REQUEST_OPTIONS);
        if ($unknown !== []) {
            // An idempotency key under a name the library does not read would leave the request without one.
            throw new VentiPayError(
                implode(', ', $unknown) . ' is not an option of a request. The options are ' . implode(', ', Params::REQUEST_OPTIONS),
            );
        }
        if (!str_starts_with($path, '/')) {
            throw new VentiPayError("The path must start with /, as in /checkouts: got \"{$path}\"");
        }
        if (preg_match(self::SPACE_OR_CONTROL, $path) === 1) {
            throw new VentiPayError('The path must not carry spaces or control characters: encode them');
        }
        if (strpbrk($path, '?#') !== false) {
            // The query string is written after the path: one inside it would swallow it, or be cut by it.
            throw new VentiPayError('The path must not carry a query string or a fragment: pass its parameters as query');
        }
        if (preg_match('#/\.{1,2}(/|$)#', $path) === 1) {
            // What sends the request resolves them, and the request would leave the API's own paths.
            throw new VentiPayError('The path must not carry "." or ".." as a segment: encode an id before it goes into a path');
        }
        $isWrite = $method !== 'GET';
        if (!$isWrite && ($body !== null || $form !== null)) {
            throw new VentiPayError('A GET request cannot carry a body: pass its parameters as query');
        }
        if ($body !== null && $form !== null) {
            throw new VentiPayError('A request carries a JSON body or a form, not both');
        }
        $search = Query::serialize($query);

        // By name in lower case, so a header of the caller replaces the client's own however it is written.
        $headers = [
            'accept' => ['Accept', 'application/json'],
            'authorization' => ['Authorization', self::$authorizations[$this->keyHolder] ?? throw new VentiPayError(self::NOT_STORED)],
            'user-agent' => ['User-Agent', $this->userAgent],
        ];
        $given = $options['headers'] ?? [];
        if (!is_array($given)) {
            throw new VentiPayError('headers must be an array of header names and their values');
        }
        foreach ($given as $name => $value) {
            $name = self::checkHeaderName($name);
            if (strtolower($name) === 'authorization') {
                // An option of a request is shown in the trace of its error; the key of a client is not.
                throw new VentiPayError('The Authorization header is the API key of the client: create a client for each key');
            }
            $headers[strtolower($name)] = [$name, self::checkHeaderValue("The header \"{$name}\"", $value)];
        }
        $content = $body === null ? null : Json::encode($body);
        if ($content !== null) {
            $headers['content-type'] ??= ['Content-Type', 'application/json'];
        }
        if ($form !== null) {
            // The form is written here, and so is the header that says how to read it.
            $headers['content-type'] = ['Content-Type', $form->contentType];
            $content = $form->body;
        }
        if ($isWrite) {
            // One key for every attempt of this call: that is what makes retrying it safe.
            // A caller that set the header itself named the key just the same.
            // An empty one is refused, not replaced: the caller counts on the key it gave.
            $key = self::checkHeaderValue('idempotency_key', $options['idempotency_key'] ?? $headers['idempotency-key'][1] ?? self::uuid());
            if (strlen($key) > self::IDEMPOTENCY_KEY_MAX_LENGTH) {
                throw new VentiPayError('idempotency_key must be at most ' . self::IDEMPOTENCY_KEY_MAX_LENGTH . ' characters');
            }
            $headers['idempotency-key'] = ['Idempotency-Key', $key];
        }

        return new Call(
            $method,
            $this->baseUrl . $path . ($search === '' ? '' : "?{$search}"),
            array_column($headers, 1, 0),
            $content,
            self::checkTimeout($options['timeout'] ?? $this->timeout),
            self::checkMaxRetries('max_retries', $options['max_retries'] ?? $this->maxRetries),
        );
    }

    private static function checkTimeout(mixed $timeout): float
    {
        if ((!is_int($timeout) && !is_float($timeout)) || !is_finite($timeout) || $timeout < 0 || $timeout > self::MAX_TIMEOUT_SECONDS) {
            throw new VentiPayError('timeout must be a number of seconds from 0 to ' . self::MAX_TIMEOUT_SECONDS . ' (0 sets no limit)');
        }

        return (float) $timeout;
    }

    /** @param string $name What the caller named it: an argument of the client or an option of a request. */
    private static function checkMaxRetries(string $name, mixed $maxRetries): int
    {
        if (!is_int($maxRetries) || $maxRetries < 0) {
            throw new VentiPayError("{$name} must be a whole number, 0 or more (0 never retries)");
        }

        return $maxRetries;
    }

    private static function checkHeaderName(mixed $name): string
    {
        if (!is_string($name) || preg_match('/^[A-Za-z0-9!#$%&\'*+.^_`|~-]+$/', $name) !== 1) {
            throw new VentiPayError('The name of a header must be a non-empty string of the characters HTTP takes in one: letters, digits, dashes');
        }

        return $name;
    }

    /** What an HTTP header value may carry. */
    private static function checkHeaderValue(string $name, mixed $value): string
    {
        if (!is_string($value) || preg_match('/^[\x20-\x7E]+$/D', $value) !== 1) {
            throw new VentiPayError("{$name} must be a non-empty string of printable ASCII characters");
        }

        return $value;
    }

    private static function checkBaseUrl(string $baseUrl): string
    {
        // A space or a control character has no place in a URL, and a line break in one would write into the request.
        $parts = preg_match(self::SPACE_OR_CONTROL, $baseUrl) === 1 ? false : parse_url($baseUrl);
        if ($parts === false || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) || ($parts['host'] ?? '') === '') {
            throw new VentiPayError("baseUrl must be an http or https URL, got \"{$baseUrl}\"");
        }
        // The path of each request goes after it: a query string or a fragment would swallow it.
        if (strpbrk($baseUrl, '?#') !== false) {
            throw new VentiPayError('baseUrl must not carry a query string or a fragment');
        }
        // A user and password in the URL would be sent in the place of the API key.
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new VentiPayError('baseUrl must not carry a user or a password: the API key is the credential');
        }

        return rtrim($baseUrl, '/');
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr(ord($bytes[6]) & 0x0F | 0x40);
        $bytes[8] = chr(ord($bytes[8]) & 0x3F | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
