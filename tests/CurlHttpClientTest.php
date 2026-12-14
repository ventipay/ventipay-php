<?php

declare(strict_types=1);

namespace VentiPay\Tests;

use PHPUnit\Framework\Attributes\RequiresPhp;
use VentiPay\CurlHttpClient;
use VentiPay\File;
use VentiPay\HttpResponse;
use VentiPay\VentiObject;
use VentiPay\VentiPay;
use VentiPay\VentiPayChargeError;
use VentiPay\VentiPayConnectionError;
use VentiPay\VentiPayError;
use VentiPay\VentiPayTimeoutError;

/**
 * The library's own HTTP client, over a real connection to a server on this machine:
 * what the other tests put a script in the place of.
 */
final class CurlHttpClientTest extends TestCase
{
    /** @var list<resource> */
    private static array $servers = [];

    /** PHP's built-in server, which answers with what it was sent. */
    private static string $origin = '';

    /** A server that writes what PHP's own cannot: an interim answer, and one that is not HTTP. */
    private static string $rawOrigin = '';

    /** What the server needs of PHP to read an upload, whatever the php.ini of the machine says. */
    private const SERVER_SETTINGS = ['-d', 'file_uploads=1', '-d', 'enable_post_data_reading=1', '-d', 'post_max_size=8M', '-d', 'upload_max_filesize=8M'];

    public static function setUpBeforeClass(): void
    {
        try {
            self::$origin = self::serve(static fn(int $port): array => [...self::SERVER_SETTINGS, '-S', "127.0.0.1:{$port}", __DIR__ . '/fixtures/server.php']);
            self::$rawOrigin = self::serve(static fn(int $port): array => [__DIR__ . '/fixtures/raw-server.php', (string) $port]);
        } catch (\Throwable $error) {
            // PHPUnit does not tear down a class it could not set up, and a server left behind keeps its output open.
            self::tearDownAfterClass();

            throw $error;
        }
    }

    public static function tearDownAfterClass(): void
    {
        foreach (self::$servers as $server) {
            proc_terminate($server);
            proc_close($server);
        }
        self::$servers = [];
    }

    /**
     * Starts a server of the tests on a free port and returns where it listens.
     *
     * @param \Closure(int): list<string> $arguments What PHP is run with, given the port.
     */
    private static function serve(\Closure $arguments): string
    {
        $port = self::freePort();
        $server = proc_open([PHP_BINARY, ...$arguments($port)], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
        self::assertIsResource($server);
        self::$servers[] = $server;

        for ($attempt = 0; $attempt < 100; $attempt++) {
            // A server that stopped did not get the port: whatever answers on it then is something else.
            if (!proc_get_status($server)['running']) {
                break;
            }
            $connection = @fsockopen('127.0.0.1', $port);
            if ($connection !== false) {
                fclose($connection);

                return "http://127.0.0.1:{$port}";
            }
            usleep(50_000);
        }
        self::fail('A test server did not start');
    }

    /** A port nothing listens on: free to give to a server, or to find closed. */
    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        return $port;
    }

    /**
     * What the server saw of a request, which is what it answers with.
     *
     * @return array<string, mixed>
     */
    private static function seen(HttpResponse $response): array
    {
        /** @var array<string, mixed> */
        return json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);
    }

    public function testARequestArrivesWithItsMethodItsHeadersAndItsBodyAndNothingAdded(): void
    {
        $http = new CurlHttpClient();
        $headers = ['Authorization' => 'Basic a2V5Og==', 'Accept' => 'application/json', 'Content-Type' => 'application/json', 'Idempotency-Key' => 'pedido-1042'];

        $response = $http->send('PUT', self::$origin . '/v1/checkouts/chk_1?expand%5B%5D=customer', $headers, '{"note":"Café ñandú"}', 5.0);

        self::assertSame(200, $response->status);
        self::assertSame('req_local', $response->headers['x-request-id']);
        self::assertSame('application/json', $response->headers['content-type']);
        $seen = self::seen($response);
        self::assertSame('PUT', $seen['method']);
        self::assertSame('/v1/checkouts/chk_1?expand%5B%5D=customer', $seen['uri']);
        self::assertSame('{"note":"Café ñandú"}', $seen['body']);
        self::assertIsArray($seen['headers']);
        self::assertSame($headers['Authorization'], $seen['headers']['authorization']);
        self::assertSame('pedido-1042', $seen['headers']['idempotency-key']);
        self::assertSame('application/json', $seen['headers']['content-type']);
        self::assertSame((string) strlen('{"note":"Café ñandú"}'), $seen['headers']['content-length']);
    }

    public function testALargeBodyIsSentAtOnceWithoutAskingTheServerFirst(): void
    {
        // Above a megabyte curl would ask first (`Expect: 100-continue`) and wait for the go-ahead.
        $body = str_repeat('a', 1_100_000);

        $seen = self::seen((new CurlHttpClient())->send('POST', self::$origin . '/v1/checkouts', ['Content-Type' => 'text/plain'], $body, 10.0));

        self::assertIsArray($seen['headers']);
        self::assertArrayNotHasKey('expect', $seen['headers']);
        self::assertIsString($seen['body']);
        self::assertSame(hash('sha256', $body), hash('sha256', $seen['body']));
    }

    public function testTheHeadersAreTheOnesOfTheAnswerNotOfAnInterimOneBeforeIt(): void
    {
        $response = (new CurlHttpClient())->send('GET', self::$rawOrigin . '/v1/checkouts/chk_1', [], null, 5.0);

        self::assertSame(200, $response->status);
        self::assertSame('{"id":"chk_1"}', $response->body);
        self::assertSame('req_final', $response->headers['x-request-id']);
        self::assertArrayNotHasKey('x-interim', $response->headers);
    }

    public function testAnAnswerThatIsNotHttpIsALostConnectionTheWriteMayHaveRunAndIsAskedAgainWithItsKey(): void
    {
        try {
            (new CurlHttpClient())->send('POST', self::$rawOrigin . '/v1/garbage', [], '{}', 5.0);
            self::fail('Expected a lost connection');
        } catch (VentiPayConnectionError $error) {
            self::assertStringStartsWith('Could not reach the Venti API: ', $error->getMessage());
        }

        // The client then tries again, the way it does for a connection that dropped.
        $venti = new VentiPay('key_test_123', baseUrl: self::$rawOrigin . '/v1', timeout: 5, maxRetries: 1);
        $this->caught(VentiPayConnectionError::class, static fn() => $venti->request('POST', '/garbage'));
        self::assertCount(1, $this->waits);
    }

    public function testTheClientKeepsItsConnectionOpenAndTheNextRequestGoesOverIt(): void
    {
        $http = new CurlHttpClient();

        $first = self::seen($http->send('GET', self::$rawOrigin . '/v1/connection', [], null, 5.0));
        $second = self::seen($http->send('GET', self::$rawOrigin . '/v1/connection', [], null, 5.0));
        // The connection closes with the client that kept it.
        unset($http);
        $other = self::seen((new CurlHttpClient())->send('GET', self::$rawOrigin . '/v1/connection', [], null, 5.0));

        self::assertIsInt($first['connection']);
        self::assertSame($first['connection'], $second['connection']);
        self::assertSame($first['connection'] + 1, $other['connection']);
    }

    // PHP 8.1 has no way to keep an argument out of a trace: there it is the server's settings that do.
    #[RequiresPhp('>= 8.2.0')]
    public function testTheApiKeyIsNotInTheTraceOfARequestThatGotNoAnswer(): void
    {
        $venti = new VentiPay('key_live_secret_value', baseUrl: 'http://127.0.0.1:' . self::freePort() . '/v1', timeout: 5, maxRetries: 0);

        $trace = self::traceOf(static fn() => $venti->request('GET', '/balance', query: ['expand' => ['kept_in_the_trace']]));

        // The trace does hold the arguments PHP is not told to keep out.
        self::assertStringContainsString('kept_in_the_trace', $trace);
        self::assertStringNotContainsString(base64_encode('key_live_secret_value:'), $trace);
    }

    public function testAReadHasNoBodyAndAWriteWithNothingToSendSaysItsBodyIsEmpty(): void
    {
        $http = new CurlHttpClient();
        // Nothing of a request stays for the next one over the same handle: not its body, not its headers.
        $http->send('POST', self::$origin . '/v1/checkouts', ['Content-Type' => 'application/json', 'X-Note' => 'a'], '{"amount":1000}', 5.0);

        $read = self::seen($http->send('GET', self::$origin . '/v1/balance', ['Accept' => 'application/json'], null, 5.0));
        self::assertIsArray($read['headers']);
        self::assertSame('GET', $read['method']);
        self::assertArrayNotHasKey('content-length', $read['headers']);
        self::assertArrayNotHasKey('content-type', $read['headers']);
        self::assertArrayNotHasKey('x-note', $read['headers']);
        self::assertSame('', $read['body']);

        $delete = self::seen($http->send('DELETE', self::$origin . '/v1/webhooks/wh_1', [], null, 5.0));
        self::assertIsArray($delete['headers']);
        self::assertSame('DELETE', $delete['method']);
        self::assertArrayNotHasKey('content-length', $delete['headers']);
        self::assertSame('', $delete['body']);

        $write = self::seen($http->send('POST', self::$origin . '/v1/subscriptions/sub_1/suspend', [], null, 5.0));
        self::assertIsArray($write['headers']);
        self::assertSame('POST', $write['method']);
        self::assertSame('0', $write['headers']['content-length']);
        self::assertSame('', $write['body']);
        // Nothing says the empty body is a form.
        self::assertArrayNotHasKey('content-type', $write['headers']);
    }

    public function testAnAnswerIsReturnedWhateverItsStatusAndARedirectIsNotFollowed(): void
    {
        $http = new CurlHttpClient();

        $moved = $http->send('GET', self::$origin . '/v1/moved', [], null, 5.0);
        self::assertSame(302, $moved->status);
        self::assertSame('/v1/elsewhere', $moved->headers['location']);

        $declined = $http->send('POST', self::$origin . '/v1/declined', [], '{}', 5.0);
        self::assertSame(402, $declined->status);

        $nothing = $http->send('DELETE', self::$origin . '/v1/nothing', [], null, 5.0);
        self::assertSame(204, $nothing->status);
        self::assertSame('', $nothing->body);
    }

    public function testACompressedAnswerIsReadAndAHeaderSentTwiceKeepsBothValues(): void
    {
        $http = new CurlHttpClient();

        $compressed = $http->send('GET', self::$origin . '/v1/compressed', [], null, 5.0);
        $seen = self::seen($compressed);
        self::assertIsArray($seen['headers']);
        self::assertIsString($seen['headers']['accept-encoding']);
        self::assertStringContainsString('gzip', $seen['headers']['accept-encoding']);

        self::assertSame('a, b', $http->send('GET', self::$origin . '/v1/twice', [], null, 5.0)->headers['x-note']);
    }

    public function testAnAnswerThatTakesTooLongIsATimeoutAndAServerThatIsNotThereALostConnection(): void
    {
        $http = new CurlHttpClient();

        $started = microtime(true);
        try {
            $http->send('GET', self::$origin . '/v1/slow', [], null, 0.2);
            self::fail('Expected a timeout');
        } catch (VentiPayTimeoutError $error) {
            self::assertSame('The Venti API did not answer within 0.2 s', $error->getMessage());
        }
        self::assertLessThan(0.6, microtime(true) - $started);

        $closed = self::freePort();
        try {
            $http->send('GET', "http://127.0.0.1:{$closed}/v1/balance", [], null, 5.0);
            self::fail('Expected a lost connection');
        } catch (VentiPayConnectionError $error) {
            self::assertNotInstanceOf(VentiPayTimeoutError::class, $error);
            self::assertStringStartsWith('Could not reach the Venti API: ', $error->getMessage());
        }

        // The client is still good for the next request.
        self::assertSame(200, $http->send('GET', self::$origin . '/v1/balance', [], null, 5.0)->status);
    }

    public function testARequestThatCannotBeWrittenIsAMistakeOfTheCallNotAFailureOfTheNetwork(): void
    {
        $http = new CurlHttpClient();

        foreach (['gopher-not://x/', '', 'http://[not-an-address/'] as $url) {
            try {
                $http->send('GET', $url, [], null, 5.0);
                self::fail('Expected the request to be refused');
            } catch (VentiPayError $error) {
                self::assertSame(VentiPayError::class, $error::class);
                self::assertStringStartsWith('The request cannot be sent', $error->getMessage());
            }
        }
    }

    public function testAnOptionOfCurlGivenToTheClientIsUsedAndTheOnesOfTheRequestAreNotReplaced(): void
    {
        $http = new CurlHttpClient([CURLOPT_USERAGENT => 'given-to-curl', CURLOPT_CUSTOMREQUEST => 'DELETE', CURLOPT_FOLLOWLOCATION => true]);

        $seen = self::seen($http->send('GET', self::$origin . '/v1/balance', [], null, 5.0));
        self::assertIsArray($seen['headers']);
        self::assertSame('given-to-curl', $seen['headers']['user-agent']);
        self::assertSame('GET', $seen['method']);
        self::assertSame(302, $http->send('GET', self::$origin . '/v1/moved', [], null, 5.0)->status);
    }

    public function testAnOptionCurlRefusesIsAnErrorNotARequestSentWithoutTheOptionsAfterIt(): void
    {
        $http = new CurlHttpClient([CURLOPT_HTTP_VERSION => 999]);

        $this->caught(VentiPayError::class, static fn() => $http->send('GET', self::$origin . '/v1/balance', [], null, 5.0), 'curl refused an option given to CurlHttpClient');
        // The client refuses a wait that is not one before it gets here; so does curl, and that is not passed over either.
        $this->caught(VentiPayError::class, static fn() => (new CurlHttpClient())->send('GET', self::$origin . '/v1/balance', [], null, -1.0), 'curl refused its URL, its headers or a timeout of -1 s');
    }

    public function testTheClientAsksARealServerAndReadsItsAnswerAndItsErrors(): void
    {
        $venti = new VentiPay('key_test_123', baseUrl: self::$origin . '/v1', timeout: 5, maxRetries: 0);

        $seen = $venti->request('POST', '/checkouts', query: ['expand' => ['customer']], body: ['currency' => 'clp'], options: ['idempotency_key' => 'pedido-1042']);
        self::assertInstanceOf(VentiObject::class, $seen);
        self::assertSame('/v1/checkouts?expand%5B%5D=customer', $seen->__get('uri'));
        self::assertSame('{"currency":"clp"}', $seen->__get('body'));
        self::assertSame('req_local', $seen->lastResponse?->requestId);
        $headers = $seen->__get('headers');
        self::assertIsArray($headers);
        self::assertSame('Basic ' . base64_encode('key_test_123:'), $headers['authorization']);
        self::assertSame('pedido-1042', $headers['idempotency-key']);
        self::assertSame('ventipay-php/' . VentiPay::VERSION . ' php/' . PHP_VERSION, $headers['user-agent']);

        try {
            $venti->request('POST', '/declined');
            self::fail('Expected a declined charge');
        } catch (VentiPayChargeError $error) {
            self::assertSame('insufficient_funds', $error->errorCode);
            self::assertSame('Fondos insuficientes.', $error->getMessage());
            self::assertSame(402, $error->status);
            self::assertSame('req_local', $error->requestId);
        }
    }

    public function testAnUploadArrivesAsTheFormAndTheFilesPhpItselfReads(): void
    {
        $venti = new VentiPay('key_test_123', baseUrl: self::$origin . '/v1', timeout: 5, maxRetries: 0);
        $binary = random_bytes(4096) . "\r\n--not-a-boundary\r\n";

        $answer = $venti->request('POST', '/disputes/dis_1/upload', form: [
            'note' => "Guía de \"despacho\"\r\ncon dos líneas",
            'files[]' => [File::fromString($binary, 'guía "1".pdf', 'application/pdf'), File::fromString('', 'vacío.txt', 'text/plain')],
        ]);
        self::assertInstanceOf(VentiObject::class, $answer);
        $seen = $answer->toArray();

        self::assertSame(['note' => "Guía de \"despacho\"\r\ncon dos líneas"], $seen['fields']);
        // A quote in a name is written the way a browser writes it, which is how a server gets it from one too.
        self::assertSame(
            ['files' => ['name' => ['guía %221%22.pdf', 'vacío.txt'], 'type' => ['application/pdf', 'text/plain'], 'contents' => [base64_encode($binary), '']]],
            $seen['files'],
        );
    }
}
