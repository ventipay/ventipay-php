<?php

declare(strict_types=1);

namespace VentiPay\Tests;

use VentiPay\Collection;
use VentiPay\File;

use const VentiPay\Generator\EXTENDED_RESOURCES;

use function VentiPay\Generator\generate;

use VentiPay\Generator\Operation;

use const VentiPay\Generator\RESERVED_PARAMETERS;
use const VentiPay\Generator\RESERVED_RESOURCES;

use VentiPay\Internal\Params;
use VentiPay\Page;
use VentiPay\Resources;
use VentiPay\Types;
use VentiPay\VentiPay;
use VentiPay\VentiPayError;
use VentiPay\Webhooks;

require_once __DIR__ . '/../scripts/generate.php';

final class ResourcesTest extends TestCase
{
    private const EMPTY_LIST = ['body' => ['object' => 'list', 'data' => [], 'has_more' => false]];

    /** @var list<Operation>|null */
    private static ?array $operations = null;

    /** @return list<Operation> */
    private static function operations(): array
    {
        return self::$operations ??= generate()['operations'];
    }

    public function testTheGeneratedFilesAreWhatTheGeneratorWritesFromTheDocument(): void
    {
        $files = generate()['files'];

        foreach ($files as $path => $source) {
            self::assertStringEqualsFile(__DIR__ . "/../src/{$path}", $source, "{$path} is stale: run `composer generate`");
        }
        $onDisk = array_map(
            static fn(string $file): string => basename(dirname($file)) . '/' . basename($file),
            [...(glob(__DIR__ . '/../src/Resources/*.php') ?: []), ...(glob(__DIR__ . '/../src/Types/*.php') ?: [])],
        );
        self::assertSame([], array_values(array_diff($onDisk, array_keys($files))), 'files the generator no longer writes: run `composer generate`');
    }

    public function testEveryMethodHasTheNameVentisOtherLibrariesGiveIt(): void
    {
        // tests/fixtures/names.json holds the names of the Node.js library: a call reads the same
        // in both. scripts/node-names.php writes it from that library's generator.
        $expected = json_decode((string) file_get_contents(__DIR__ . '/fixtures/names.json'), true, 512, JSON_THROW_ON_ERROR);

        $names = [];
        foreach (self::operations() as $operation) {
            $names[$operation->key()] = "{$operation->resource}.{$operation->name}";
        }
        ksort($names);

        self::assertSame($expected, $names);
    }

    public function testEveryMethodAsksForTheOperationItIsGeneratedFromAndSaysSo(): void
    {
        foreach (self::operations() as $operation) {
            $script = new Script([]);
            $resource = (new VentiPay('key_test_123', maxRetries: 0, httpClient: $script))->{$operation->resource};
            self::assertIsObject($resource);
            $method = new \ReflectionMethod($resource, $operation->name);
            // The one answer that is a list written whole is refused when it comes as anything else.
            $script->answers = [(string) $method->getReturnType() === Collection::class ? ['body' => '[]'] : self::EMPTY_LIST];

            $method->invoke($resource, ...($operation->hasId ? ['id_1'] : []), ...[[]]);

            $sent = $script->sent[0];
            self::assertSame(strtoupper($operation->method), $sent->method, $operation->key());
            self::assertSame('/v1' . str_replace('{id}', 'id_1', $operation->route), $sent->path, $operation->key());
            self::assertSame('', $sent->search, $operation->key());
            self::assertNull($sent->content, $operation->key());
            self::assertStringContainsString("`{$operation->key()}`", (string) $method->getDocComment());
        }
    }

    public function testAReadSendsItsParametersInTheQueryString(): void
    {
        [$venti, $script] = $this->client([['body' => ['id' => 'chk_1', 'object' => 'checkout']]]);

        $checkout = $venti->checkouts->retrieve('chk_1', ['expand' => ['customer']]);

        self::assertInstanceOf(Types\Checkout::class, $checkout);
        self::assertSame('chk_1', $checkout->id);
        self::assertSame('GET', $script->sent[0]->method);
        self::assertSame('https://api.ventipay.com/v1/checkouts/chk_1?expand%5B%5D=customer', $script->sent[0]->url);
        self::assertNull($script->sent[0]->content);
    }

    public function testACreateSendsItsParametersAsTheBody(): void
    {
        [$venti, $script] = $this->client([['body' => ['id' => 'chk_1', 'object' => 'checkout']]]);
        $params = ['currency' => 'clp', 'items' => [['name' => 'Pedido #1042', 'unit_price' => 19990, 'quantity' => 1]]];

        $venti->checkouts->create($params, ['idempotency_key' => 'pedido-1042']);

        self::assertSame('POST', $script->sent[0]->method);
        self::assertSame('https://api.ventipay.com/v1/checkouts', $script->sent[0]->url);
        self::assertSame($params, $script->sent[0]->body);
        self::assertSame('pedido-1042', $script->sent[0]->headers['idempotency-key']);
    }

    public function testAWritePutsWhatTheApiReadsFromTheQueryThereAndTheRestInTheBody(): void
    {
        [$venti, $script] = $this->client([['body' => ['id' => 'inv_1', 'object' => 'invoice']], ['body' => ['id' => 'sub_1', 'object' => 'subscription']]]);

        $venti->invoices->authorize('inv_1', ['payment_method_id' => 'pm_1', 'expand' => ['customer']]);
        self::assertSame('https://api.ventipay.com/v1/invoices/inv_1/authorize?expand%5B%5D=customer', $script->sent[0]->url);
        self::assertSame(['payment_method_id' => 'pm_1'], $script->sent[0]->body);

        $venti->subscriptions->suspend('sub_1', ['expand' => ['customer']]);
        self::assertSame('https://api.ventipay.com/v1/subscriptions/sub_1/suspend?expand%5B%5D=customer', $script->sent[1]->url);
        self::assertNull($script->sent[1]->content);
        self::assertArrayNotHasKey('content-type', $script->sent[1]->headers);
    }

    public function testAParameterTheReferenceDoesNotNameIsStillSentWhereTheRestOfThemGo(): void
    {
        [$venti, $script] = $this->client([['body' => ['id' => 'sub_1']], ['body' => ['id' => 'cus_1']]]);

        $venti->subscriptions->suspend('sub_1', ['expand' => ['customer'], 'reason' => 'fraud']);
        self::assertSame('https://api.ventipay.com/v1/subscriptions/sub_1/suspend?expand%5B%5D=customer', $script->sent[0]->url);
        self::assertSame(['reason' => 'fraud'], $script->sent[0]->body);

        $venti->customers->retrieve('cus_1', ['fields' => 'id']);
        self::assertSame('fields=id', $script->sent[1]->search);
    }

    public function testADeleteSendsInTheBodyWhatTheApiReadsFromTheBody(): void
    {
        [$venti, $script] = $this->client([['body' => ['id' => 'sub_1', 'object' => 'subscription']], ['body' => ['id' => 'wh_1', 'object' => 'webhook']]]);

        $venti->subscriptions->cancel('sub_1', ['cancel_at' => '2027-01-31', 'expand' => ['customer']]);
        self::assertSame('DELETE', $script->sent[0]->method);
        self::assertSame('https://api.ventipay.com/v1/subscriptions/sub_1?expand%5B%5D=customer', $script->sent[0]->url);
        self::assertSame(['cancel_at' => '2027-01-31'], $script->sent[0]->body);

        $venti->webhooks->delete('wh_1');
        self::assertSame('DELETE', $script->sent[1]->method);
        self::assertSame('https://api.ventipay.com/v1/webhooks/wh_1', $script->sent[1]->url);
        self::assertNull($script->sent[1]->content);
    }

    public function testAnUpdateAndADeleteAreWritesTooEachIsSentWithAnIdempotencyKey(): void
    {
        [$venti, $script] = $this->client([['body' => ['id' => 'cus_1', 'object' => 'customer']], ['body' => ['id' => 'sub_1', 'object' => 'subscription']]]);

        $venti->customers->update('cus_1', ['name' => 'Ana']);
        $venti->subscriptions->cancel('sub_1', options: ['idempotency_key' => 'baja-1042']);

        self::assertSame(['PUT', 'DELETE'], [$script->sent[0]->method, $script->sent[1]->method]);
        self::assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $script->sent[0]->headers['idempotency-key']);
        self::assertSame('baja-1042', $script->sent[1]->headers['idempotency-key']);
    }

    public function testANullTheApiGivesAMeaningToIsSentNotLeftOutItRevertsAScheduledCancellation(): void
    {
        [$venti, $script] = $this->client([['body' => ['id' => 'sub_1', 'object' => 'subscription']]]);

        $venti->subscriptions->cancel('sub_1', ['cancel_at' => null]);

        self::assertSame('{"cancel_at":null}', $script->sent[0]->content);
    }

    public function testAParameterIsPassedByItsNameInTheApiWhateverThatNameIs(): void
    {
        [$venti, $script] = $this->client([self::EMPTY_LIST]);

        $venti->balanceTransactions->list(['-type' => ['payout'], 'limit' => 5]);

        self::assertSame('-type%5B%5D=payout&limit=5', $script->sent[0]->search);
    }

    public function testAnUploadGoesAsAFormWithItsFilesAndIsSentWholeAgainOnARetry(): void
    {
        $path = sys_get_temp_dir() . '/ventipay-' . bin2hex(random_bytes(6)) . '-boleta.pdf';
        file_put_contents($path, '%PDF-on-disk');
        [$venti, $script] = $this->client([['status' => 503, 'headers' => self::RETRY_NOW], ['body' => ['id' => 'dis_1', 'object' => 'dispute']]]);

        try {
            $venti->disputes->uploadEvidence('dis_1', [
                'files' => [File::fromPath($path), File::fromString('%PDF-in-memory', 'guia "1".pdf', 'application/pdf'), File::fromString("\x00\xFF")],
            ]);
        } finally {
            unlink($path);
        }

        [$first, $second] = $script->sent;
        self::assertSame('POST', $first->method);
        self::assertSame('/v1/disputes/dis_1/upload', $first->path);
        self::assertMatchesRegularExpression('#^multipart/form-data; boundary=[0-9a-f]{32}$#', $first->headers['content-type']);
        $boundary = substr($first->headers['content-type'], strlen('multipart/form-data; boundary='));
        self::assertSame(
            "--{$boundary}\r\nContent-Disposition: form-data; name=\"files\"; filename=\"" . basename($path) . "\"\r\nContent-Type: application/octet-stream\r\n\r\n%PDF-on-disk\r\n"
            . "--{$boundary}\r\nContent-Disposition: form-data; name=\"files\"; filename=\"guia %221%22.pdf\"\r\nContent-Type: application/pdf\r\n\r\n%PDF-in-memory\r\n"
            . "--{$boundary}\r\nContent-Disposition: form-data; name=\"files\"; filename=\"upload\"\r\nContent-Type: application/octet-stream\r\n\r\n\x00\xFF\r\n"
            . "--{$boundary}--\r\n",
            $first->content,
        );
        // The retry is the same request: the same bytes under the same key.
        self::assertSame($first->content, $second->content);
        self::assertSame($first->headers, $second->headers);
        self::assertArrayHasKey('idempotency-key', $second->headers);
    }

    public function testAFileThatIsNotOneIsRefusedBeforeAnyRequest(): void
    {
        [$venti, $script] = $this->client();

        /** @phpstan-ignore argument.type */
        $this->caught(VentiPayError::class, static fn() => $venti->disputes->uploadEvidence('dis_1', ['files' => ['%PDF']]), '"files" must be a VentiPay\File');
        /** @phpstan-ignore argument.type */
        $this->caught(VentiPayError::class, static fn() => $venti->disputes->uploadEvidence('dis_1', ['files' => 'boleta.pdf']), '"files" must be a VentiPay\File');
        $this->caught(
            VentiPayError::class,
            static fn() => $venti->disputes->uploadEvidence('dis_1', ['files' => [File::fromPath(__DIR__ . '/not-there.pdf')]]),
            'not-there.pdf" cannot be read',
        );
        $this->caught(
            VentiPayError::class,
            static fn() => $venti->disputes->uploadEvidence('dis_1', ['files' => [File::fromPath(__DIR__)]]),
            'cannot be read',
        );
        $this->caught(VentiPayError::class, static fn() => $venti->disputes->uploadEvidence('dis_1', ['files' => [File::fromString('%PDF')], 'note' => 7]), '"note" must be a string');
        self::assertCount(0, $script->sent);
    }

    public function testAListIsAPageToReadAndEveryItemToIterate(): void
    {
        [$venti, $script] = $this->client([
            ['body' => ['object' => 'list', 'data' => [['id' => 'cus_1'], ['id' => 'cus_2']], 'has_more' => true]],
            ['body' => ['object' => 'list', 'data' => [['id' => 'cus_3']], 'has_more' => false]],
        ]);

        $customers = $venti->customers->list(['limit' => 2]);

        self::assertInstanceOf(Page::class, $customers);
        self::assertCount(2, $customers->data);
        self::assertInstanceOf(Types\Customer::class, $customers->data[0]);
        $ids = [];
        foreach ($customers as $customer) {
            $ids[] = $customer->id;
        }
        self::assertSame(['cus_1', 'cus_2', 'cus_3'], $ids);
        self::assertCount(2, $script->sent);
    }

    public function testAnIdIsEscapedBeforeItGoesIntoThePath(): void
    {
        [$venti, $script] = $this->client([['body' => '{}'], ['body' => '{}']]);

        $venti->payments->retrieve('pay_1/../../customers');
        $venti->payments->retrieve('pay_1?expand[]=customer#ñ');

        self::assertSame('/v1/payments/pay_1%2F..%2F..%2Fcustomers', $script->sent[0]->path);
        self::assertSame('/v1/payments/pay_1%3Fexpand%5B%5D%3Dcustomer%23%C3%B1', $script->sent[1]->path);
        self::assertSame('', $script->sent[1]->search);
    }

    public function testAnIdThatWouldAskForSomethingElseIsRefusedBeforeAnyRequest(): void
    {
        [$venti, $script] = $this->client();

        // Empty, the path is the list's. A dot or two are resolved away by the URL, to the list or to another resource.
        $this->caught(VentiPayError::class, static fn() => $venti->checkouts->retrieve(''), 'An id is required');
        $this->caught(VentiPayError::class, static fn() => $venti->checkouts->retrieve('.'), '"." is not an id');
        $this->caught(VentiPayError::class, static fn() => $venti->payments->refund('..', ['amount' => 5000]), '".." is not an id');
        $this->caught(VentiPayError::class, static fn() => $venti->customers->listPaymentMethods('..'), '".." is not an id');
        $this->caught(VentiPayError::class, static fn() => $venti->customers->listPaymentMethods(''), 'An id is required');
        self::assertCount(0, $script->sent);
    }

    public function testTheOptionsOfARequestAreTheLastArgumentOfEveryMethodAndNeverAParameterOfTheApi(): void
    {
        [$venti, $script] = $this->client([['body' => '{}'], ['body' => '{}'], self::EMPTY_LIST]);

        $venti->customers->retrieve('cus_1', options: ['headers' => ['X-Test' => 'a']]);
        $venti->customers->update('cus_1', ['metadata' => ['plan' => 'pro']], ['headers' => ['X-Test' => 'b']]);
        $venti->customers->list(options: ['headers' => ['X-Test' => 'c']]);

        self::assertSame(['a', 'b', 'c'], array_map(static fn(Sent $request): string => $request->headers['x-test'], $script->sent));
        self::assertSame('', $script->sent[0]->search);
        self::assertSame(['metadata' => ['plan' => 'pro']], $script->sent[1]->body);
        self::assertSame('', $script->sent[2]->search);
    }

    public function testTheWebhooksResourceAndTheWebhookHelpersLiveOnTheSameProperty(): void
    {
        [$venti, $script] = $this->client([self::EMPTY_LIST]);

        $venti->webhooks->list();
        self::assertSame('/v1/webhooks', $script->sent[0]->path);

        $body = (string) json_encode(['id' => 'evt_1', 'type' => 'checkout.paid', 'live' => false, 'data' => ['id' => 'chk_1']]);
        $event = $venti->webhooks->constructEvent($body, Webhooks::generateTestHeader($body, 'whsec_test'), 'whsec_test');
        self::assertSame('evt_1', $event->id);
    }

    public function testNoOperationOfTheWebhooksResourceTakesTheNameOfAHelperItSharesThePropertyWith(): void
    {
        $helpers = array_filter(
            (new \ReflectionClass(Webhooks::class))->getMethods(\ReflectionMethod::IS_PUBLIC),
            static fn(\ReflectionMethod $method): bool => $method->class === Webhooks::class,
        );

        self::assertSame(['constructEvent', 'verifySignature', 'generateTestHeader'], array_column($helpers, 'name'));
        foreach ($helpers as $helper) {
            self::assertFalse(method_exists(Resources\Webhooks::class, $helper->name), 'name the operation in OVERRIDES of scripts/generate.php');
        }
        self::assertSame(['webhooks' => '\\' . Webhooks::class], EXTENDED_RESOURCES);
    }

    public function testAMetadataFilterGoesIntoTheQueryStringTheWayTheApiReadsIt(): void
    {
        [$venti, $script] = $this->client([self::EMPTY_LIST]);

        $venti->invoices->list(['metadata' => ['order_id' => '1042']]);

        self::assertSame('https://api.ventipay.com/v1/invoices?metadata%5Border_id%5D=1042', $script->sent[0]->url);
    }

    public function testAResourceSendsThroughTheClientItBelongsTo(): void
    {
        [$venti, $script] = $this->client([['body' => ['id' => 'chk_1']]]);
        [$other, $otherScript] = $this->client([['body' => ['id' => 'chk_2']]], baseUrl: 'http://localhost:8081/v1');

        $other->checkouts->retrieve('chk_2');

        self::assertSame('https://api.ventipay.com/v1', $venti->baseUrl);
        self::assertCount(0, $script->sent);
        self::assertSame('http://localhost:8081/v1/checkouts/chk_2', $otherScript->sent[0]->url);
    }

    public function testAnOptionOfTheRequestGivenAsAParameterIsRefusedNotSentToTheApi(): void
    {
        [$venti, $script] = $this->client();

        $calls = [
            'idempotency_key' => static fn() => $venti->checkouts->create(['currency' => 'clp', 'items' => [], 'idempotency_key' => 'pedido-1042']),
            'timeout' => static fn() => $venti->checkouts->retrieve('chk_1', ['timeout' => 5]),
            'max_retries' => static fn() => $venti->customers->retrieve('cus_1', ['max_retries' => 0]),
            'headers' => static fn() => $venti->customers->list(['headers' => ['X-Trace' => 'abc']]),
        ];
        foreach ($calls as $option => $call) {
            $this->caught(VentiPayError::class, $call, "{$option} is an option of the request, not a parameter of the API");
        }
        $this->caught(
            VentiPayError::class,
            static fn() => $venti->invoices->authorize('inv_1', ['payment_method_id' => 'pm_1', 'idempotency_key' => 'pedido-1042']),
            "['idempotency_key' => ...]",
        );
        $this->caught(
            VentiPayError::class,
            static fn() => $venti->disputes->uploadEvidence('dis_1', ['files' => [File::fromString('%PDF')], 'idempotency_key' => 'pedido-1042']),
            'idempotency_key is an option of the request',
        );
        self::assertCount(0, $script->sent);
    }

    public function testTheOptionsRefusedAsParametersAreTheOnesARequestTakesAndTheApiNamesNoParameterLikeThem(): void
    {
        self::assertSame(Params::REQUEST_OPTIONS, RESERVED_PARAMETERS);
        $documented = (string) (new \ReflectionMethod(VentiPay::class, 'request'))->getDocComment();
        foreach (Params::REQUEST_OPTIONS as $option) {
            self::assertStringContainsString("{$option}?:", $documented);
        }

        // And no resource takes the name of something the client has of its own: a property, or a method a caller uses.
        $client = new \ReflectionClass(VentiPay::class);
        $resources = array_map(static fn(Operation $operation): string => $operation->resource, self::operations());
        $callable = array_filter(
            array_column($client->getMethods(\ReflectionMethod::IS_PUBLIC), 'name'),
            static fn(string $name): bool => !str_starts_with($name, '__'),
        );
        $own = array_values(array_diff([...array_column($client->getProperties(), 'name'), ...$callable], $resources));
        sort($own);
        $reserved = RESERVED_RESOURCES;
        sort($reserved);
        self::assertSame($reserved, $own);
    }
}
