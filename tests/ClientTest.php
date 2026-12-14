<?php

declare(strict_types=1);

namespace VentiPay\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhp;
use VentiPay\Collection;
use VentiPay\File;
use VentiPay\HttpClient;
use VentiPay\HttpResponse;
use VentiPay\Internal\Clock;
use VentiPay\VentiObject;
use VentiPay\VentiPay;
use VentiPay\VentiPayAuthError;
use VentiPay\VentiPayChargeError;
use VentiPay\VentiPayConnectionError;
use VentiPay\VentiPayError;
use VentiPay\VentiPayIdempotencyError;
use VentiPay\VentiPayInvalidError;
use VentiPay\VentiPayNotFoundError;
use VentiPay\VentiPayRateLimitError;
use VentiPay\VentiPayRequestError;
use VentiPay\VentiPayTimeoutError;
use VentiPay\VentiPayUnknownError;

final class ClientTest extends TestCase
{
    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/';
    private const IN_USE = ['status' => 409, 'body' => ['error' => ['type' => 'idempotency_error', 'code' => 'idempotency_key_in_use']]];
    private const BUSY = ['status' => 503, 'headers' => self::RETRY_NOW];

    public function testARequestCarriesTheKeyAsBasicAuthAUserAgentAndAJsonBody(): void
    {
        [$venti, $script] = $this->client([['body' => ['id' => 'chk_1']]], appInfo: ['name' => 'my-plugin', 'version' => '1.2.0']);

        $venti->request('POST', '/checkouts', body: ['amount' => 1000]);

        $request = $script->sent[0];
        self::assertSame('https://api.ventipay.com/v1/checkouts', $request->url);
        self::assertSame('POST', $request->method);
        self::assertSame('Basic ' . base64_encode('key_test_123:'), $request->headers['authorization']);
        self::assertMatchesRegularExpression('#^ventipay-php/\d+\.\d+\.\d+\S* php/\S+ my-plugin/1\.2\.0$#', $request->headers['user-agent']);
        self::assertSame('application/json', $request->headers['accept']);
        self::assertSame('application/json', $request->headers['content-type']);
        self::assertSame(['amount' => 1000], $request->body);
    }

    public function testTheQueryStringSpellsListsAndNestedObjectsTheWayTheApiReadsThem(): void
    {
        [$venti, $script] = $this->client([['body' => ['object' => 'list', 'data' => [], 'has_more' => false]]], baseUrl: 'http://localhost:8081/v1/');

        $venti->request('GET', '/payments', query: [
            'expand' => ['customer', 'payment_method'],
            'limit' => 5,
            'created' => ['gte' => '2026-01-01'],
            'live' => false,
            'nothing' => null,
            // What every library of Venti leaves as it is, so the URL is the same from each.
            'q' => "a!*'()b c",
        ]);

        self::assertSame(
            'http://localhost:8081/v1/payments?expand%5B%5D=customer&expand%5B%5D=payment_method&limit=5&created%5Bgte%5D=2026-01-01&live=false'
            . "&q=a!*'()b%20c",
            $script->sent[0]->url,
        );
    }

    public function testEachObjectOfAListKeepsItsPlaceInTheQuerySoTwoOfThemAreNotReadAsOne(): void
    {
        [$venti, $script] = $this->client([['body' => []]]);

        $venti->request('GET', '/payments', query: ['items' => [['name' => 'a', 'tags' => ['x']], ['name' => 'b']]]);

        self::assertSame(
            [['items[0][name]', 'a'], ['items[0][tags][]', 'x'], ['items[1][name]', 'b']],
            $script->sent[0]->query(),
        );
    }

    public function testTheAnswerIsTheObjectTheApiSentWithTheResponseKeptBesideItAndOutOfTheWay(): void
    {
        $headers = ['X-Request-Id' => 'req_9', 'Idempotent-Replayed' => 'true'];
        [$venti] = $this->client([['body' => '{"id":"cus_1","metadata":{}}', 'headers' => $headers]]);

        $customer = $venti->request('GET', '/customers/cus_1');

        self::assertInstanceOf(VentiObject::class, $customer);
        self::assertSame(['id' => 'cus_1', 'metadata' => []], $customer->toArray());
        self::assertSame('{"id":"cus_1","metadata":{}}', json_encode($customer));
        self::assertSame(200, $customer->lastResponse?->status);
        self::assertSame('req_9', $customer->lastResponse->requestId);
        self::assertTrue($customer->lastResponse->idempotentReplayed);
        self::assertSame('req_9', $customer->lastResponse->headers['x-request-id']);
    }

    public function testAnAnswerThatIsAListKeepsItsResponseToo(): void
    {
        [$venti] = $this->client([['body' => [['currency' => 'clp']], 'headers' => ['X-Request-Id' => 'req_3']]]);

        $balance = $venti->balance->retrieve();

        self::assertCount(1, $balance);
        self::assertSame('clp', $balance->data[0]->currency);
        self::assertSame([['currency' => 'clp']], $balance->toArray());
        self::assertSame('[{"currency":"clp"}]', json_encode($balance));
        self::assertSame('req_3', $balance->lastResponse->requestId);
        self::assertSame(['clp'], array_map(static fn(VentiObject $item): mixed => $item->__get('currency'), iterator_to_array($balance)));
    }

    public function testASuccessThatIsNotJsonIsAnErrorNotAnObjectWithNothingInIt(): void
    {
        $page = ['body' => '<html>Sign in</html>', 'headers' => ['X-Request-Id' => 'req_7']];
        [$venti, $script] = $this->client([$page, ['body' => '{"id":"chk_'], ['body' => ''], ['body' => '"ok"'], $page, ['status' => 204]]);

        $error = $this->caught(VentiPayUnknownError::class, static fn() => $venti->request('GET', '/checkouts/chk_1'));
        self::assertStringEndsWith('answered 200 with a body that is not an object', $error->getMessage());
        self::assertSame(200, $error->status);
        self::assertSame('req_7', $error->requestId);

        for ($attempt = 0; $attempt < 3; $attempt++) {
            $this->caught(VentiPayUnknownError::class, static fn() => $venti->request('GET', '/checkouts/chk_1'));
        }
        // A write may have run, and is not sent again to find out.
        $this->caught(VentiPayUnknownError::class, static fn() => $venti->request('POST', '/checkouts', body: ['a' => 1]), 'may have been carried out');
        self::assertCount(5, $script->sent);

        // No content is an answer: there is nothing to parse, and the response is still kept.
        $nothing = $venti->request('DELETE', '/things/th_1');
        self::assertInstanceOf(VentiObject::class, $nothing);
        self::assertSame([], $nothing->toArray());
        self::assertSame(204, $nothing->lastResponse?->status);
    }

    public function testAnAnswerOfAnotherKindThanTheOneTheOperationGivesIsAnErrorNotAnObjectReadWrong(): void
    {
        [$venti] = $this->client([['body' => [['id' => 'chk_1']]], ['body' => ['currency' => 'clp']]]);

        $this->caught(VentiPayUnknownError::class, static fn() => $venti->checkouts->retrieve('chk_1'), 'a body that is not an object');
        $this->caught(VentiPayUnknownError::class, static fn() => $venti->balance->retrieve(), 'a body that is not a list');
        // Nor is a list of anything but objects the one a caller is about to read fields from.
        [$venti] = $this->client([['body' => ['clp', 'clf']], ['body' => ['clp', 'clf']], ['body' => ['data' => ['cus_1'], 'has_more' => false]]]);
        $this->caught(VentiPayUnknownError::class, static fn() => $venti->balance->retrieve(), 'a body that is not a list of objects');
        $this->caught(VentiPayUnknownError::class, static fn() => $venti->request('GET', '/things'), 'a body that is not a list of objects');
        $this->caught(VentiPayUnknownError::class, static fn() => $venti->customers->list(), 'with a body that is not a page of a list');
    }

    public function testAWriteIsSentWithAnIdempotencyKeyTheSameOneOnEveryAttemptAndAReadHasNone(): void
    {
        [$venti, $written] = $this->client([self::BUSY, self::BUSY, ['body' => ['id' => 'chk_1']]]);
        $venti->request('POST', '/checkouts', body: ['a' => 1]);

        $keys = array_map(static fn(Sent $request): string => $request->headers['idempotency-key'], $written->sent);
        self::assertCount(3, $keys);
        self::assertMatchesRegularExpression(self::UUID, $keys[0]);
        self::assertCount(1, array_unique($keys));

        [$venti, $read] = $this->client([['body' => ['id' => 'chk_1']]]);
        $venti->request('GET', '/checkouts/chk_1');
        self::assertArrayNotHasKey('idempotency-key', $read->sent[0]->headers);

        [$venti, $own] = $this->client([['body' => ['id' => 'chk_1']]]);
        $venti->request('POST', '/checkouts', options: ['idempotency_key' => 'order-1042']);
        self::assertSame('order-1042', $own->sent[0]->headers['idempotency-key']);

        // Each call has a key of its own: with one for two, the API would answer the second with the first.
        [$venti, $two] = $this->client([['body' => ['id' => 'chk_1']], ['body' => ['id' => 'chk_2']]]);
        $venti->request('POST', '/checkouts', body: ['a' => 1]);
        $venti->request('POST', '/checkouts', body: ['a' => 1]);
        self::assertNotSame($two->sent[0]->headers['idempotency-key'], $two->sent[1]->headers['idempotency-key']);
    }

    public function testWhatDidNotRunIsTriedAgainAGatewayErrorADroppedConnectionARateLimitAKeyInUse(): void
    {
        [$venti, $script] = $this->client([
            ['status' => 502, 'body' => '<html>Bad Gateway</html>', 'headers' => self::RETRY_NOW],
            self::BUSY,
            ['status' => 504, 'body' => 'Gateway Timeout', 'headers' => self::RETRY_NOW],
            new VentiPayConnectionError('connection refused'),
            ['status' => 429, 'body' => ['error' => ['type' => 'rate_limit_error']], 'headers' => self::RETRY_NOW],
            [...self::IN_USE, 'headers' => self::RETRY_NOW],
            ['body' => ['id' => 'pay_1']],
        ], maxRetries: 6);

        $payment = $venti->request('POST', '/payments');

        self::assertSame(['id' => 'pay_1'], $payment->toArray());
        self::assertCount(7, $script->sent);
    }

    public function testEveryVerbButGetIsAWriteItCarriesAKeyAndItsFailureOnTheServerIsFinal(): void
    {
        foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
            [$venti, $script] = $this->client([['status' => 500, 'body' => ['error' => ['type' => 'api_error']]]]);

            $this->caught(VentiPayUnknownError::class, static fn() => $venti->request($method, '/things/th_1'));

            self::assertCount(1, $script->sent, $method);
            self::assertMatchesRegularExpression(self::UUID, $script->sent[0]->headers['idempotency-key'], $method);
        }
    }

    /** @return list<array{array<string, mixed>}> */
    public static function finalAnswers(): array
    {
        return [
            [['status' => 402, 'body' => ['error' => ['type' => 'charge_error', 'code' => 'insufficient_funds']]]],
            [['status' => 400, 'body' => ['error' => ['type' => 'invalid_request_error', 'code' => 'invalid_amount']]]],
            [['status' => 500, 'body' => ['error' => ['type' => 'api_error']]]],
        ];
    }

    /** @param array<string, mixed> $answer */
    #[DataProvider('finalAnswers')]
    public function testAnAnswerTheApiGaveIsFinalADeclinedChargeABadRequestAFailedWrite(array $answer): void
    {
        [$venti, $script] = $this->client([$answer]);

        $this->caught(VentiPayError::class, static fn() => $venti->request('POST', '/payments/pay_1/authorize'));

        self::assertCount(1, $script->sent);
    }

    public function testAReadThatFailedOnTheServerIsTriedAgainAStoredFailureIsNot(): void
    {
        $failed = ['status' => 500, 'body' => ['error' => ['type' => 'api_error']], 'headers' => self::RETRY_NOW];
        [$venti, $read] = $this->client([$failed, ['body' => ['id' => 'pay_1']]]);
        $venti->request('GET', '/payments/pay_1');
        self::assertCount(2, $read->sent);

        [$venti, $replayed] = $this->client([[...$failed, 'headers' => [...self::RETRY_NOW, 'Idempotent-Replayed' => 'true']]]);
        $this->caught(VentiPayUnknownError::class, static fn() => $venti->request('GET', '/payments/pay_1'));
        self::assertCount(1, $replayed->sent);

        // An answer that says it is not a stored one is a failure like any other.
        [$venti, $fresh] = $this->client([[...$failed, 'headers' => [...self::RETRY_NOW, 'Idempotent-Replayed' => 'false']], ['body' => ['id' => 'pay_1']]]);
        $venti->request('GET', '/payments/pay_1');
        self::assertCount(2, $fresh->sent);
    }

    public function testRetriesStopAtMaxRetriesAndAWriteThatIsNeverRetriedStillCarriesItsKey(): void
    {
        [$venti, $exhausted] = $this->client([self::BUSY, self::BUSY], maxRetries: 1);
        $this->caught(VentiPayUnknownError::class, static fn() => $venti->request('GET', '/balance'));
        self::assertCount(2, $exhausted->sent);

        [$venti, $once] = $this->client([self::BUSY], maxRetries: 0);
        $this->caught(VentiPayUnknownError::class, static fn() => $venti->request('POST', '/checkouts'));
        self::assertCount(1, $once->sent);
        self::assertMatchesRegularExpression(self::UUID, $once->sent[0]->headers['idempotency-key']);

        // The retries of one request are its own, whatever the client's.
        [$venti, $overridden] = $this->client([self::BUSY, self::BUSY, self::BUSY], maxRetries: 0);
        $this->caught(VentiPayUnknownError::class, static fn() => $venti->request('GET', '/balance', options: ['max_retries' => 2]));
        self::assertCount(3, $overridden->sent);
    }

    public function testEachRetryWaitsTwiceAsLongAsTheOneBeforeUpToACeilingAndNeverAllOfIt(): void
    {
        [$venti] = $this->client([...array_fill(0, 6, ['status' => 503]), ['body' => []]], maxRetries: 6, timeout: 0);

        $venti->request('GET', '/balance');

        // Half of 0.5, 1, 2, 4, 8 and 8 seconds: the jitter takes up to half away.
        self::assertSame([0.25, 0.5, 1.0, 2.0, 4.0, 4.0], $this->waits);
    }

    public function testTheJitterNeverMakesAWaitLongerThanItsBackoff(): void
    {
        \VentiPay\Internal\Clock::$jitter = static fn(): float => 0.999;
        [$venti] = $this->client([['status' => 503], ['body' => []]]);

        $venti->request('GET', '/balance');

        self::assertGreaterThan(0.49, $this->waits[0]);
        self::assertLessThanOrEqual(0.5, $this->waits[0]);
    }

    public function testTheWaitTheApiAsksForIsTheOneKeptUpToAMinute(): void
    {
        [$venti] = $this->client([
            ['status' => 429, 'headers' => ['retry-after' => '3']],
            ['status' => 503, 'headers' => ['Retry-After' => '3600']],
            ['body' => []],
        ]);

        $venti->request('GET', '/balance');

        self::assertSame([3.0, 60.0], $this->waits);
    }

    public function testAWaitTheApiDidNotWriteAsSecondsIsNotFollowed(): void
    {
        [$venti] = $this->client([
            ['status' => 503, 'headers' => ['retry-after' => 'Wed, 21 Oct 2026 07:28:00 GMT']],
            ['status' => 503, 'headers' => ['retry-after' => '-5']],
            ['body' => []],
        ]);

        $venti->request('GET', '/balance');

        self::assertSame([0.25, 0.5], $this->waits);
    }

    public function testAKeyStillInUseIsNotAskedAboutAgainBeforeTwoSeconds(): void
    {
        [$venti] = $this->client([self::IN_USE, ['body' => []]]);

        $venti->request('POST', '/payments');

        self::assertSame([2.0], $this->waits);
    }

    public function testAHeaderOfTheCallerReplacesTheOneTheClientSendsHoweverItsNameIsWritten(): void
    {
        [$venti, $script] = $this->client([['body' => []]]);

        $venti->request('GET', '/balance', options: ['headers' => ['accept' => 'application/problem+json', 'X-Trace' => 'abc']]);

        self::assertSame('application/problem+json', $script->sent[0]->headers['accept']);
        self::assertSame('abc', $script->sent[0]->headers['x-trace']);
        self::assertCount(4, $script->sent[0]->headers);
    }

    public function testTheKeyOfARequestIsTheOneOfItsClientNotAHeaderGivenWithTheRequest(): void
    {
        [$venti, $script] = $this->client();

        // What a request is given is shown in the trace of its error. A client for each key keeps every key out of it.
        foreach (['Authorization', 'authorization', 'AUTHORIZATION'] as $name) {
            $this->caught(
                VentiPayError::class,
                static fn() => $venti->request('GET', '/balance', options: ['headers' => [$name => 'Bearer key_live_other']]),
                'create a client for each key',
            );
        }
        self::assertCount(0, $script->sent);
    }

    public function testAnIdempotencyKeyOrAContentTypeTheCallerWroteAsAHeaderIsTheOneSent(): void
    {
        [$venti, $script] = $this->client([self::BUSY, ['body' => []], ['body' => []]]);

        $headers = ['idempotency-key' => 'pedido-1042', 'content-type' => 'application/json; charset=utf-8'];
        $venti->request('POST', '/checkouts', body: ['a' => 1], options: ['headers' => $headers]);
        self::assertSame(['pedido-1042', 'pedido-1042'], [$script->sent[0]->headers['idempotency-key'], $script->sent[1]->headers['idempotency-key']]);
        self::assertSame('application/json; charset=utf-8', $script->sent[0]->headers['content-type']);

        // The option is the documented way, and wins when both are given.
        $venti->request('POST', '/checkouts', options: ['idempotency_key' => 'pedido-1043', 'headers' => ['Idempotency-Key' => 'pedido-1042']]);
        self::assertSame('pedido-1043', $script->sent[2]->headers['idempotency-key']);

        $this->caught(
            VentiPayError::class,
            static fn() => $venti->request('POST', '/checkouts', options: ['headers' => ['Idempotency-Key' => str_repeat('k', 256)]]),
            'at most 255',
        );
    }

    public function testAnErrorCarriesWhatTheApiSaidAndWhichRequestItWas(): void
    {
        $error = [
            'type' => 'invalid_request_error',
            'code' => 'invalid_amount',
            'message' => 'El monto no es válido.',
            'detail' => 'amount',
            'messages' => [['path' => 'amount']],
        ];
        [$venti] = $this->client([['status' => 400, 'headers' => ['X-Request-Id' => 'req_42'], 'body' => ['error' => $error]]]);

        $caught = $this->caught(VentiPayInvalidError::class, static fn() => $venti->request('POST', '/checkouts'));

        self::assertSame(VentiPayInvalidError::class, $caught::class);
        self::assertSame('invalid_request_error', $caught->type);
        self::assertSame('invalid_amount', $caught->errorCode);
        self::assertSame('El monto no es válido.', $caught->getMessage());
        self::assertSame('amount', $caught->detail);
        self::assertSame([['path' => 'amount']], $caught->messages);
        self::assertSame(400, $caught->status);
        self::assertSame('req_42', $caught->requestId);
        self::assertSame('req_42', $caught->headers['x-request-id']);
        // What PHP itself keeps as the code of an exception stays a number, for code that passes it on.
        self::assertSame(0, $caught->getCode());
    }

    public function testAnErrorWithoutAMessageOfTheApiStillSaysSomething(): void
    {
        [$venti] = $this->client([
            ['status' => 400, 'body' => ['error' => ['type' => 'invalid_request_error', 'message' => '']]],
            ['status' => 502, 'body' => '<html>Bad Gateway</html>'],
        ], maxRetries: 0);

        foreach ([VentiPayInvalidError::class, VentiPayUnknownError::class] as $class) {
            $caught = $this->caught($class, static fn() => $venti->request('GET', '/x'));
            self::assertSame('An error occurred while communicating with the Venti API', $caught->getMessage());
        }
    }

    /** @return list<array{int, mixed, class-string<VentiPayError>}> */
    public static function errors(): array
    {
        return [
            [401, ['error' => ['type' => 'authentication_error']], VentiPayAuthError::class],
            [402, ['error' => ['type' => 'request_error']], VentiPayRequestError::class],
            [402, ['error' => ['type' => 'charge_error']], VentiPayChargeError::class],
            // "Not found" is a code of an invalid request: under another type it is that type.
            [402, ['error' => ['type' => 'charge_error', 'code' => 'not_found']], VentiPayChargeError::class],
            [400, ['error' => ['type' => 'invalid_request_error', 'code' => 'not_found']], VentiPayNotFoundError::class],
            [409, ['error' => ['type' => 'idempotency_error', 'code' => 'something_else']], VentiPayIdempotencyError::class],
            [429, ['error' => ['type' => 'rate_limit_error']], VentiPayRateLimitError::class],
            [500, ['error' => ['type' => 'api_error']], VentiPayUnknownError::class],
            [403, '<html>Forbidden</html>', VentiPayAuthError::class],
            [401, '<html>Unauthorized</html>', VentiPayAuthError::class],
            [409, 'Conflict', VentiPayIdempotencyError::class],
            [429, 'Too Many Requests', VentiPayRateLimitError::class],
            [404, null, VentiPayNotFoundError::class],
            [404, ['error' => ['type' => 'invalid_request_error', 'code' => 'not_found']], VentiPayNotFoundError::class],
            [400, ['error' => ['type' => 'invalid_request_error', 'code' => 'not_found_elsewhere']], VentiPayInvalidError::class],
            [504, 'Gateway Timeout', VentiPayUnknownError::class],
            // A type the library does not know gets its class by status.
            [400, ['error' => ['type' => '__class__']], VentiPayInvalidError::class],
            // An error that is not written the way the API writes one is read for what it has.
            [422, ['error' => 'nope'], VentiPayInvalidError::class],
            [400, ['error' => ['type' => 7, 'code' => ['x'], 'message' => ['es' => 'no']]], VentiPayInvalidError::class],
            [301, null, VentiPayUnknownError::class],
        ];
    }

    /** @param class-string<VentiPayError> $class */
    #[DataProvider('errors')]
    public function testEachErrorTypeHasItsClassAndABodyThatIsNotTheApisStillGetsOneByStatus(int $status, mixed $body, string $class): void
    {
        [$venti] = $this->client([['status' => $status, 'body' => $body]], maxRetries: 0);

        $caught = $this->caught($class, static fn() => $venti->request('GET', '/x'));

        self::assertSame($class, $caught::class);
        self::assertSame($status, $caught->status);
        self::assertNotSame('', $caught->getMessage());
    }

    public function testAnAttemptThatTakesTooLongIsATimeoutAKindOfLostConnection(): void
    {
        [$venti, $script] = $this->client([new VentiPayTimeoutError('The Venti API did not answer within 0.02 s')], timeout: 0.02, maxRetries: 0);

        $caught = $this->caught(VentiPayTimeoutError::class, static fn() => $venti->request('GET', '/balance'), '0.02 s');

        self::assertInstanceOf(VentiPayConnectionError::class, $caught);
        self::assertSame(0.02, $script->sent[0]->timeout);
    }

    public function testAConnectionThatKeepsFailingEndsAsAConnectionError(): void
    {
        $lost = new VentiPayConnectionError('Could not reach the Venti API: connection refused');
        [$venti, $script] = $this->client([$lost, $lost, $lost]);

        $caught = $this->caught(VentiPayConnectionError::class, static fn() => $venti->request('GET', '/balance'));

        self::assertNotInstanceOf(VentiPayTimeoutError::class, $caught);
        self::assertCount(3, $script->sent);
        self::assertSame([0.25, 0.5], $this->waits);
    }

    public function testAFailureThatIsNotTheNetworksIsNotTakenForOne(): void
    {
        [$venti, $script] = $this->client([new \RuntimeException('a bug in a transport')]);

        $this->caught(\RuntimeException::class, static fn() => $venti->request('GET', '/balance'), 'a bug in a transport');

        self::assertCount(1, $script->sent);
    }

    public function testAnApiKeyIsRequired(): void
    {
        $this->caught(VentiPayError::class, static fn() => new VentiPay(''), 'API key is required');
        $this->caught(VentiPayError::class, static fn() => new VentiPay('   '), 'API key is required');
        // One read from a file with its line break would be sent with it, and answered as a wrong key.
        foreach (["key_test_123\n", ' key_test_123', "key_test\t123"] as $apiKey) {
            $this->caught(VentiPayError::class, static fn() => new VentiPay($apiKey), 'must not carry spaces or line breaks');
        }
    }

    public function testTheErrorNamesAreTheOnesVentisOtherLibrariesUse(): void
    {
        $names = array_map(static fn(string $file): string => basename($file, '.php'), glob(__DIR__ . '/../src/VentiPay*Error.php') ?: []);

        self::assertSame([
            'VentiPayAuthError',
            'VentiPayChargeError',
            'VentiPayConnectionError',
            'VentiPayError',
            'VentiPayIdempotencyError',
            'VentiPayInvalidError',
            'VentiPayNotFoundError',
            'VentiPayRateLimitError',
            'VentiPayRequestError',
            'VentiPaySignatureVerificationError',
            'VentiPayTimeoutError',
            'VentiPayUnknownError',
        ], $names);
        self::assertSame(VentiPayInvalidError::class, get_parent_class(VentiPayNotFoundError::class));
        self::assertSame(VentiPayConnectionError::class, get_parent_class(VentiPayTimeoutError::class));
    }

    public function testTheServerIsTheOneAskedForAndSomethingThatIsNotOneIsRefused(): void
    {
        self::assertSame('https://api.ventipay.com/v1', (new VentiPay('key_test'))->baseUrl);
        self::assertSame('http://localhost:9000/v1', (new VentiPay('key_test', baseUrl: 'http://localhost:9000/v1'))->baseUrl);
        self::assertSame('http://localhost:9000/v1', (new VentiPay('key_test', baseUrl: 'http://localhost:9000/v1//'))->baseUrl);
        $refused = [
            'localhost:8081', 'not a url', 'ftp://api.ventipay.com', 'https://', '', 'http://localhost:abc/v1',
            ' https://api.ventipay.com/v1', "https://api.ventipay.com/v1\n",
            // What would write into the request, or cut the URL short.
            "https://api.ventipay.com/v1\r\nX-Injected: 1", "https://api.ventipay.com/\x00v1", 'https://api.ventipay.com/v 1', "https://api.ventipay.com/v1\x7F",
        ];
        foreach ($refused as $baseUrl) {
            $this->caught(VentiPayError::class, static fn() => new VentiPay('key_test', baseUrl: $baseUrl), 'baseUrl must be an http or https URL');
        }
        // The path of a request would end up inside them.
        foreach (['https://api.ventipay.com/v1?tenant=t1', 'https://api.ventipay.com/v1#top', 'https://api.ventipay.com/v1?'] as $baseUrl) {
            $this->caught(VentiPayError::class, static fn() => new VentiPay('key_test', baseUrl: $baseUrl), 'must not carry a query string or a fragment');
        }
        // It would send other credentials in the place of the key.
        $this->caught(
            VentiPayError::class,
            static fn() => new VentiPay('key_test', baseUrl: 'https://user:secret@api.ventipay.com/v1'),
            'must not carry a user or a password',
        );
    }

    public function testADateInTheQueryIsSentAsIso8601AndAValueThatCannotBeSentIsRefusedNotDropped(): void
    {
        [$venti, $script] = $this->client(array_fill(0, 3, ['body' => ['object' => 'list', 'data' => [], 'has_more' => false]]));

        $venti->request('GET', '/payments', query: ['created' => ['gte' => new \DateTimeImmutable('2026-01-01T00:00:00Z')], 'limit' => 5]);
        self::assertSame('created%5Bgte%5D=2026-01-01T00%3A00%3A00.000Z&limit=5', $script->sent[0]->search);

        // An instant is the same one whatever zone it was written in.
        $santiago = new \DateTime('2025-12-31T21:00:00.250-03:00');
        $venti->request('GET', '/payments', query: ['created' => ['gte' => $santiago, 'lt' => '2026-02-01']]);
        self::assertSame('created%5Bgte%5D=2026-01-01T00%3A00%3A00.250Z&created%5Blt%5D=2026-02-01', $script->sent[1]->search);

        $venti->request('GET', '/payments', query: ['amount' => 1500.0, 'rate' => 0.5, 'tags' => ['a', 'b'], 'none' => []]);
        self::assertSame('amount=1500&rate=0.5&tags%5B%5D=a&tags%5B%5D=b', $script->sent[2]->search);

        $refused = [
            ['created' => new \ArrayObject([1, 2])],
            ['status' => static fn(): string => 'paid'],
            ['amount' => NAN],
            ['amount' => INF],
        ];
        foreach ($refused as $query) {
            $this->caught(VentiPayError::class, static fn() => $venti->request('GET', '/payments', query: $query), '" must be');
        }
        self::assertCount(3, $script->sent);
    }

    public function testANumberThatIsAnEnumGoesIntoTheQueryAsItsNumber(): void
    {
        [$venti, $script] = $this->client([['body' => []]]);

        $venti->request('GET', '/payments', query: ['limit' => PageSize::Large, 'status' => Status::Paid]);

        self::assertSame('limit=200&status=paid', $script->sent[0]->search);
    }

    public function testABodyIsSentAsJsonWithItsDatesAndOneThatCannotBeIsRefused(): void
    {
        [$venti, $script] = $this->client([['body' => []]]);

        $venti->request('POST', '/subscriptions/sub_1/end', body: [
            'note' => 'Café ñandú',
            'url' => 'https://tienda.cl/gracias',
            'cancel_at' => '2027-01-31',
            'at' => new \DateTimeImmutable('2027-01-31T00:00:00Z'),
            'status' => Status::Paid,
            'metadata' => new \stdClass(),
            'ratio' => 1.0,
        ]);

        self::assertSame(
            '{"note":"Café ñandú","url":"https://tienda.cl/gracias","cancel_at":"2027-01-31","at":"2027-01-31T00:00:00.000Z","status":"paid","metadata":{},"ratio":1.0}',
            $script->sent[0]->content,
        );

        foreach ([NAN, new \ArrayObject([1]), static fn(): int => 1, "\xB1\x31", fopen('php://memory', 'r')] as $value) {
            $this->caught(VentiPayError::class, static fn() => $venti->request('POST', '/checkouts', body: ['value' => $value]), 'cannot be sent as JSON');
        }
        self::assertCount(1, $script->sent);
    }

    public function testAWriteThatTimedOutAndThenOnlyFindsItsKeyInUseReportsTheTimeout(): void
    {
        $inUse = [...self::IN_USE, 'headers' => self::RETRY_NOW];
        [$venti, $script] = $this->client([new VentiPayTimeoutError('timed out'), $inUse, $inUse], timeout: 0.02);

        // The timeout is what happened; the 409 only says the first attempt is still running.
        $this->caught(VentiPayTimeoutError::class, static fn() => $venti->request('POST', '/payments/pay_1/authorize'));
        self::assertCount(3, $script->sent);

        // Of several attempts that got no answer, the first is the one that says what happened.
        [$venti] = $this->client([new VentiPayTimeoutError('timed out'), new VentiPayConnectionError('connection refused'), $inUse]);
        $this->caught(VentiPayTimeoutError::class, static fn() => $venti->request('POST', '/payments/pay_1/authorize'));

        // Without a lost attempt before it, a key in use is reported as itself.
        [$venti] = $this->client([$inUse, $inUse, $inUse]);
        $this->caught(VentiPayIdempotencyError::class, static fn() => $venti->request('POST', '/payments'));
    }

    public function testAStoredAnswerIsNeverAskedForAgainWhateverItsStatus(): void
    {
        [$venti, $script] = $this->client([['status' => 503, 'headers' => [...self::RETRY_NOW, 'Idempotent-Replayed' => 'true']]]);

        $this->caught(VentiPayUnknownError::class, static fn() => $venti->request('POST', '/checkouts'));

        self::assertCount(1, $script->sent);
    }

    public function testAMistakeInTheCallIsReportedAsOneAtOnceAndNotRetriedAsANetworkFailure(): void
    {
        [$venti, $script] = $this->client();

        $mistakes = [
            [['idempotency_key' => 'pedido-€1042'], 'idempotency_key must be'],
            [['idempotency_key' => str_repeat('k', 256)], 'at most 255'],
            [['idempotency_key' => 1042], 'idempotency_key must be'],
            [['idempotency_key' => ''], 'idempotency_key must be'],
            [['headers' => ['X-Note' => 'ñandú']], 'The header "X-Note" must be'],
            [['headers' => ['X-Note' => "a\r\nX-Other: b"]], 'The header "X-Note" must be'],
            [['headers' => ["X-Note: a\r\nX-Other" => 'b']], 'The name of a header must be'],
            [['headers' => ['X-Note: a' => 'b']], 'The name of a header must be'],
            [['headers' => 'X-Note: a'], 'headers must be an array'],
            // An idempotency key under a name the library does not read would leave the request without the one given.
            [['idempotencyKey' => 'pedido-1042'], 'idempotencyKey is not an option of a request'],
        ];
        foreach ($mistakes as [$options, $message]) {
            /** @phpstan-ignore argument.type (the mistakes a caller without static analysis makes) */
            $this->caught(VentiPayError::class, static fn() => $venti->request('POST', '/checkouts', body: ['a' => 1], options: $options), $message);
        }

        // More than curl can count is not a longer wait: it is one curl refuses.
        foreach ([NAN, INF, -1, '5', true, 2_147_484, PHP_INT_MAX, 1e16] as $timeout) {
            /** @phpstan-ignore argument.type */
            $this->caught(VentiPayError::class, static fn() => $venti->request('GET', '/balance', options: ['timeout' => $timeout]), 'timeout must be');
        }
        foreach ([1.5, -1, '2', true] as $maxRetries) {
            /** @phpstan-ignore argument.type */
            $this->caught(VentiPayError::class, static fn() => $venti->request('GET', '/balance', options: ['max_retries' => $maxRetries]), 'max_retries must be');
        }
        foreach ([NAN, INF, -1, PHP_INT_MAX] as $timeout) {
            $this->caught(VentiPayError::class, fn() => $this->client(timeout: $timeout), 'timeout must be');
        }
        // Each is named the way the caller wrote it: an argument of the client here, an option of a request above.
        $this->caught(VentiPayError::class, fn() => $this->client(maxRetries: -1), 'maxRetries must be');
        $this->caught(VentiPayError::class, static fn() => $venti->request('GET', '/balance', body: ['a' => 1]), 'GET request cannot carry a body');
        $this->caught(VentiPayError::class, static fn() => $venti->request('TRACE', '/balance'), 'The method must be one of');
        $this->caught(VentiPayError::class, static fn() => $venti->request('GET', 'balance'), 'The path must start with /');
        foreach (["/balance\r\nX-Injected: 1", '/customers/cus 1', "/balance\x00"] as $path) {
            $this->caught(VentiPayError::class, static fn() => $venti->request('GET', $path), 'must not carry spaces or control characters');
        }
        // The query would be written after them, and end up inside one or cut by the other.
        foreach (['/checkouts?limit=5', '/checkouts#top', '/checkouts?'] as $path) {
            $this->caught(VentiPayError::class, static fn() => $venti->request('GET', $path, query: ['expand' => ['customer']]), 'must not carry a query string or a fragment');
        }
        // What sends the request would resolve them, out of the paths of the API.
        foreach (['/v1/../../admin/users', '/checkouts/..', '/checkouts/./chk_1', '/..'] as $path) {
            $this->caught(VentiPayError::class, static fn() => $venti->request('GET', $path), 'must not carry "." or ".." as a segment');
        }
        $this->caught(
            VentiPayError::class,
            static fn() => $venti->request('POST', '/disputes/dis_1/upload', body: ['a' => 1], form: ['note' => 'x']),
            'a JSON body or a form, not both',
        );
        /** @phpstan-ignore argument.type */
        $this->caught(VentiPayError::class, static fn() => $venti->request('POST', '/disputes/dis_1/upload', form: ['amount' => 7]), '"amount" must be a VentiPay\File');
        $this->caught(VentiPayError::class, fn() => $this->client(appInfo: ['name' => 'plugin ñ']), 'appInfo.name must be');
        $this->caught(VentiPayError::class, fn() => $this->client(appInfo: ['name' => 'plugin', 'version' => "1.0\n"]), 'appInfo.version must be');

        self::assertCount(0, $script->sent);
    }

    public function testATimeoutOf0WaitsWithoutLimitAndTheDefaultIsAMinute(): void
    {
        [$venti, $script] = $this->client([['body' => ['id' => 'pay_1']], ['body' => ['id' => 'pay_1']]], timeout: 0);
        $venti->request('GET', '/payments/pay_1');
        self::assertSame(0.0, $script->sent[0]->timeout);
        // The longest one curl takes is still one.
        $venti->request('GET', '/payments/pay_1', options: ['timeout' => 2_147_483]);
        self::assertSame(2_147_483.0, $script->sent[1]->timeout);

        [$venti, $script] = $this->client([['body' => []], ['body' => []]]);
        $venti->request('GET', '/balance');
        $venti->request('GET', '/balance', options: ['timeout' => 5]);
        self::assertSame([60.0, 5.0], [$script->sent[0]->timeout, $script->sent[1]->timeout]);
    }

    public function testTheKeyIsNotInWhatTheClientShowsOfItself(): void
    {
        $venti = new VentiPay('key_test_secret_value');

        // Unlike the script of the other tests, it keeps nothing of what it is sent, as the library's own does not.
        $http = new class implements HttpClient {
            public function send(string $method, string $url, #[\SensitiveParameter] array $headers, ?string $body, float $timeout): HttpResponse
            {
                return new HttpResponse(200, [], '{"object":"list","data":[{"id":"cus_1"}],"has_more":true}');
            }
        };
        $venti = new VentiPay('key_test_secret_value', httpClient: $http);
        $page = $venti->customers->list();
        ob_start();
        var_dump($venti, $page);
        $shown = ob_get_clean() . print_r($venti, true) . @var_export($venti, true) . json_encode($venti)
            // The dumpers of frameworks read the properties themselves, and everything they lead to.
            . self::walked($venti) . self::walked($venti->customers) . self::walked($page);

        self::assertStringContainsString('https://api.ventipay.com/v1', $shown);
        self::assertStringNotContainsString('key_test_secret_value', $shown);
        self::assertStringNotContainsString(base64_encode('key_test_secret_value:'), $shown);
        // Nor does it go where a client would be stored (a queue, a cache, a session), or come back from there without it.
        $this->caught(VentiPayError::class, static fn() => serialize($venti), 'A client cannot be stored or restored');
        $this->caught(VentiPayError::class, static fn() => serialize($page), 'A client cannot be stored or restored');
        $this->caught(VentiPayError::class, static fn() => unserialize('O:17:"VentiPay\VentiPay":0:{}'), 'A client cannot be stored or restored');
    }

    public function testACopyOfTheClientSendsItsKeyToo(): void
    {
        [$venti, $script] = $this->client([['body' => []], ['body' => []]]);

        (clone $venti)->request('GET', '/balance');
        $venti->request('GET', '/balance');

        self::assertSame('Basic ' . base64_encode('key_test_123:'), $script->sent[0]->headers['authorization']);
        self::assertSame($script->sent[0]->headers['authorization'], $script->sent[1]->headers['authorization']);
    }

    /**
     * Everything a value leads to through its properties, private ones and what a closure holds too:
     * what a dumper that does not ask the object how to show itself prints.
     *
     * @param array<int, true> $seen
     */
    private static function walked(mixed $value, array &$seen = []): string
    {
        if (is_object($value)) {
            if (isset($seen[spl_object_id($value)])) {
                return '';
            }
            $seen[spl_object_id($value)] = true;
            $value = $value instanceof \Closure ? (new \ReflectionFunction($value))->getStaticVariables() : (array) $value;
        }
        if (!is_array($value)) {
            return is_scalar($value) ? "{$value}\n" : '';
        }
        $text = '';
        foreach ($value as $key => $item) {
            $text .= "{$key}\n" . self::walked($item, $seen);
        }

        return $text;
    }

    // PHP 8.1 has no way to keep an argument out of a trace: there it is the server's settings that do.
    #[RequiresPhp('>= 8.2.0')]
    public function testTheKeyIsNotInTheTraceOfAClientThatCouldNotBeMade(): void
    {
        $trace = self::traceOf(static fn() => new VentiPay('key_live_secret_value', baseUrl: 'not-a-url'));

        // The trace does hold the arguments PHP is not told to keep out.
        self::assertStringContainsString('not-a-url', $trace);
        self::assertStringNotContainsString('key_live_secret_value', $trace);
    }

    public function testAnUploadWithNoMethodOfItsOwnIsAFormOfStringsAndFiles(): void
    {
        [$venti, $script] = $this->client([['body' => ['id' => 'dis_1']]]);

        // `timeout` is a field of this form: only what goes in the options is an option.
        $venti->request('POST', '/disputes/dis_1/upload', form: ['note' => 'Guía', 'timeout' => '30', 'files' => [File::fromString('%PDF', 'a.pdf')], 'cover' => File::fromString('JPG')]);

        $sent = $script->sent[0];
        self::assertMatchesRegularExpression('#^multipart/form-data; boundary=[0-9a-f]{32}$#', $sent->headers['content-type']);
        $boundary = substr($sent->headers['content-type'], strlen('multipart/form-data; boundary='));
        self::assertSame(
            "--{$boundary}\r\nContent-Disposition: form-data; name=\"note\"\r\n\r\nGuía\r\n"
            . "--{$boundary}\r\nContent-Disposition: form-data; name=\"timeout\"\r\n\r\n30\r\n"
            . "--{$boundary}\r\nContent-Disposition: form-data; name=\"files\"; filename=\"a.pdf\"\r\nContent-Type: application/octet-stream\r\n\r\n%PDF\r\n"
            . "--{$boundary}\r\nContent-Disposition: form-data; name=\"cover\"; filename=\"upload\"\r\nContent-Type: application/octet-stream\r\n\r\nJPG\r\n"
            . "--{$boundary}--\r\n",
            $sent->content,
        );
        self::assertArrayHasKey('idempotency-key', $sent->headers);

        // The header that says how to read a form is the form's: one of the caller would lose its boundary.
        [$venti, $script] = $this->client([['body' => ['id' => 'dis_1']]]);
        // A name that is a number is one PHP hands over as a number.
        $venti->request('POST', '/disputes/dis_1/upload', form: ['123' => 'abc'], options: ['headers' => ['Content-Type' => 'multipart/form-data']]);
        self::assertMatchesRegularExpression('#^multipart/form-data; boundary=[0-9a-f]{32}$#', $script->sent[0]->headers['content-type']);
        self::assertStringContainsString("Content-Disposition: form-data; name=\"123\"\r\n\r\nabc\r\n", (string) $script->sent[0]->content);
    }

    public function testANameOrAContentTypeWithALineBreakCannotStartAHeaderOfItsOwnInTheForm(): void
    {
        [$venti, $script] = $this->client([['body' => ['id' => 'dis_1']]]);

        $venti->request('POST', '/disputes/dis_1/upload', form: [
            "note\r\nX-Injected: 1" => 'x',
            'files' => File::fromString('%PDF', "a\r\nX-Injected: 2\".pdf", "application/pdf\r\nX-Injected: 3"),
        ]);

        $boundary = substr($script->sent[0]->headers['content-type'], strlen('multipart/form-data; boundary='));
        self::assertSame(
            "--{$boundary}\r\nContent-Disposition: form-data; name=\"note%0D%0AX-Injected: 1\"\r\n\r\nx\r\n"
            . "--{$boundary}\r\nContent-Disposition: form-data; name=\"files\"; filename=\"a%0D%0AX-Injected: 2%22.pdf\"\r\nContent-Type: application/pdfX-Injected: 3\r\n\r\n%PDF\r\n"
            . "--{$boundary}--\r\n",
            $script->sent[0]->content,
        );
    }

    public function testWithoutATestInTheirPlaceTheWaitIsARealOneInSecondsAndTheJitterGoesFrom0To1(): void
    {
        Clock::$sleep = null;
        Clock::$jitter = null;

        $started = microtime(true);
        Clock::sleep(0.05);
        $waited = microtime(true) - $started;
        self::assertGreaterThanOrEqual(0.04, $waited);
        self::assertLessThan(1.0, $waited);

        $draws = array_map(static fn(): float => Clock::jitter(), range(1, 200));
        self::assertGreaterThanOrEqual(0.0, min($draws));
        self::assertLessThanOrEqual(1.0, max($draws));
        // Spread over the whole range, not kept at one end of it.
        self::assertLessThan(0.2, min($draws));
        self::assertGreaterThan(0.8, max($draws));
    }

    public function testAnAnswerIsAListOfObjectsOrAnObjectForAnOperationTheLibraryHasNoMethodFor(): void
    {
        [$venti] = $this->client([['body' => [['id' => 'a'], ['id' => 'b']]]]);

        $things = $venti->request('GET', '/things');

        self::assertInstanceOf(Collection::class, $things);
        self::assertSame([['id' => 'a'], ['id' => 'b']], $things->toArray());
        self::assertSame('[{"id":"a"},{"id":"b"}]', json_encode($things));
        // What it hands to `json_encode` is a copy: changing it changes nothing of the list.
        $written = $things->jsonSerialize();
        self::assertInstanceOf(\stdClass::class, $written[0]);
        $written[0]->id = 'z';
        self::assertSame('[{"id":"a"},{"id":"b"}]', json_encode($things));
    }
}
