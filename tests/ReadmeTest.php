<?php

declare(strict_types=1);

namespace VentiPay\Tests;

use VentiPay\HttpResponse;
use VentiPay\Internal\Call;
use VentiPay\Internal\Params;
use VentiPay\VentiPay;
use VentiPay\VentiPayError;
use VentiPay\Webhooks;

/** What the README shows is what the library does: an example that stopped being true fails here. */
final class ReadmeTest extends TestCase
{
    /** What the analysis is strict about in an example: its types, but not every value PHP itself gives as `mixed`. */
    private const ANALYSIS_LEVEL = '8';

    private static function readme(): string
    {
        return (string) file_get_contents(__DIR__ . '/../README.md');
    }

    /** @return list<string> The PHP examples, without the line that loads the library. */
    private static function examples(): array
    {
        preg_match_all('/```php\n(.*?)```/s', self::readme(), $examples);
        self::assertGreaterThan(10, count($examples[1]));

        return str_replace("require 'vendor/autoload.php';\n", '', $examples[1]);
    }

    /** Any object, or a list of them for a path that is one of a resource alone. */
    private static function answer(Sent $sent): HttpResponse
    {
        $object = ['id' => 'obj_1', 'url' => 'https://pay.ventipay.com/c/1', 'amount' => 1000, 'email' => 'ana@example.com', 'customer' => ['id' => 'cus_1', 'email' => 'ana@example.com']];
        $isList = $sent->method === 'GET' && preg_match('#^/v1/[a-z_]+$#', $sent->path) === 1;

        return new HttpResponse(200, ['x-request-id' => 'req_1'], json_encode($isList ? ['object' => 'list', 'data' => [$object], 'has_more' => false] : $object, JSON_THROW_ON_ERROR));
    }

    /** What the examples read from the environment, and what a test gives them there. */
    private const ENVIRONMENT = ['VENTI_API_KEY' => 'key_test_123', 'VENTI_WEBHOOK_SECRET' => 'whsec_test_secret'];

    public function testEveryExampleRunsAgainstTheLibrary(): void
    {
        $found = array_map(getenv(...), array_combine(array_keys(self::ENVIRONMENT), array_keys(self::ENVIRONMENT)));
        foreach (self::ENVIRONMENT as $name => $value) {
            putenv("{$name}={$value}");
        }
        // The file an example reads from where it runs.
        $directory = sys_get_temp_dir() . '/ventipay-readme-' . bin2hex(random_bytes(6));
        mkdir($directory);
        file_put_contents("{$directory}/boleta.pdf", '%PDF');
        $startedIn = (string) getcwd();
        chdir($directory);

        try {
            $this->runExamples();
        } finally {
            chdir($startedIn);
            unlink("{$directory}/boleta.pdf");
            rmdir($directory);
            // The environment is left as it was found, for the tests after this one.
            foreach ($found as $name => $value) {
                putenv($value === false ? $name : "{$name}={$value}");
            }
        }
    }

    private function runExamples(): void
    {
        $examples = self::examples();
        foreach ($examples as $example) {
            $this->shown($example, array_fill(0, 5, self::answer(...)));
        }
        $this->addToAssertionCount(count($examples));

        // The example of the errors, with each error it tells apart: what it writes for one is what it says it does.
        $ofErrors = array_values(array_filter($examples, static fn(string $example): bool => str_contains($example, 'catch (VentiPayChargeError $error)')));
        self::assertCount(1, $ofErrors);
        $failures = [
            'Cargo rechazado: insufficient_funds' => ['status' => 402, 'body' => ['error' => ['type' => 'charge_error', 'code' => 'insufficient_funds']]],
            'Solicitud inválida: parameter_missing payment_method_id' => ['status' => 400, 'body' => ['error' => ['type' => 'invalid_request_error', 'code' => 'parameter_missing', 'detail' => 'payment_method_id']]],
            '401 authentication_error req_1' => ['status' => 401, 'headers' => ['x-request-id' => 'req_1'], 'body' => ['error' => ['type' => 'authentication_error']]],
        ];
        foreach ($failures as $written => $failure) {
            self::assertSame($written, $this->shown($ofErrors[0], [$failure]));
        }
    }

    /**
     * Runs an example and returns what it wrote.
     *
     * @param list<array<string, mixed>|\Closure(Sent): HttpResponse> $answers What the API answers its requests with.
     */
    private function shown(string $example, array $answers): string
    {
        // What an example takes as given: a client, here one whose requests are answered by the test, and a file's contents.
        [$venti] = $this->client($answers);
        $despacho = '%PDF';
        ob_start();
        try {
            eval($example);
        } catch (\Throwable $error) {
            self::fail($error::class . ": {$error->getMessage()}, in the example:\n{$example}");
        } finally {
            $written = (string) ob_get_clean();
        }

        return $written;
    }

    public function testEveryExamplePassesTheStaticAnalysisTheReadmeSpeaksOf(): void
    {
        $directory = sys_get_temp_dir() . '/ventipay-readme-' . bin2hex(random_bytes(6));
        mkdir($directory);
        foreach (self::examples() as $number => $example) {
            // The imports stay at the top of the file, and the rest is the body of a function that is given what the example takes as given.
            // An example that declares a function of its own is a file as it is.
            preg_match_all('/^use [^;]+;\n/m', $example, $imports);
            $body = (string) preg_replace('/^use [^;]+;\n/m', '', $example);
            $declaresAFunction = preg_match('/^function /m', $body) === 1;
            $wrapped = "function example{$number}(\\VentiPay\\VentiPay \$venti, string \$despacho): void\n{\n{$body}}\n";
            file_put_contents("{$directory}/example{$number}.php", "<?php\n\n" . implode('', $imports[0]) . "\n" . ($declaresAFunction ? $body : $wrapped));
        }

        $root = dirname(__DIR__);
        $command = [PHP_BINARY, "{$root}/vendor/bin/phpstan", 'analyse', '--no-progress', '--error-format=raw', '--level=' . self::ANALYSIS_LEVEL, $directory];
        try {
            // Both of its outputs into one, so neither waits for the other to be read.
            /** @phpstan-ignore argument.type (PHP sends an output into another this way, which the analysis does not know) */
            $analysis = proc_open($command, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $root);
            self::assertIsResource($analysis);
            $report = stream_get_contents($pipes[1]);
            $status = proc_close($analysis);
        } finally {
            array_map(unlink(...), glob("{$directory}/*.php") ?: []);
            rmdir($directory);
        }

        self::assertSame(0, $status, (string) $report);
    }

    public function testEveryMethodAnExampleCallsIsOneTheClientHas(): void
    {
        $venti = new VentiPay('key_test');

        preg_match_all('/\$venti->(\w+)->(\w+)\(/', self::readme(), $calls, PREG_SET_ORDER);

        self::assertGreaterThanOrEqual(5, count(array_unique(array_column($calls, 0))));
        foreach ($calls as [, $resource, $method]) {
            self::assertTrue(property_exists($venti, $resource), "{$resource}.{$method}");
            self::assertIsObject($venti->{$resource});
            self::assertTrue(method_exists($venti->{$resource}, $method), "{$resource}.{$method}");
        }
    }

    public function testEveryClassAndEveryOptionTheTextNamesExists(): void
    {
        $readme = self::readme();
        preg_match_all('/^use (VentiPay\\\\[\w\\\\]+);$/m', $readme, $imports);
        preg_match_all('/`(VentiPay\\\\[\w\\\\]+)[`:]/', $readme, $mentions);
        $classes = array_unique([...$imports[1], ...$mentions[1]]);

        self::assertGreaterThan(5, count($classes));
        foreach ($classes as $class) {
            $isNamespace = is_dir(__DIR__ . '/../src/' . str_replace('\\', '/', substr($class, strlen('VentiPay\\'))));
            self::assertTrue(class_exists($class) || interface_exists($class) || $isNamespace, $class);
        }

        // The errors are named without their namespace, in the table and in the text around it.
        preg_match_all('/`(VentiPay\w*Error)`/', $readme, $errors);
        self::assertGreaterThan(10, count(array_unique($errors[1])));
        foreach (array_unique($errors[1]) as $error) {
            self::assertTrue(is_a("VentiPay\\{$error}", VentiPayError::class, true), $error);
        }

        // The options of the client an example names are arguments of its constructor, and the ones of a request are the ones it takes.
        $arguments = array_column((new \ReflectionMethod(VentiPay::class, '__construct'))->getParameters(), 'name');
        foreach (['baseUrl', 'timeout', 'maxRetries', 'appInfo', 'httpClient'] as $option) {
            self::assertStringContainsString("{$option}: ", $readme);
            self::assertContains($option, $arguments);
        }
        foreach (Params::REQUEST_OPTIONS as $option) {
            self::assertStringContainsString("`{$option}`", $readme);
        }
    }

    public function testTheDefaultsTheTextGivesAreTheOnesOfTheLibrary(): void
    {
        $readme = self::readme();

        self::assertStringContainsString('segundos por intento; ' . (int) VentiPay::DEFAULT_TIMEOUT_SECONDS . ' por defecto', $readme);
        self::assertStringContainsString('reintentos; ' . VentiPay::DEFAULT_MAX_RETRIES . ' por defecto', $readme);
        self::assertStringContainsString('Lo hace hasta ' . VentiPay::DEFAULT_MAX_RETRIES . ' veces', $readme);
        self::assertStringContainsString('con más de ' . intdiv(Webhooks::DEFAULT_TOLERANCE_SECONDS, 60) . ' minutos de antigüedad', $readme);
        self::assertStringContainsString("baseUrl: '" . VentiPay::DEFAULT_BASE_URL . "'", $readme);
        self::assertStringContainsString('(`v' . VentiPay::VERSION . '`)', $readme);

        // What the client tries again, which the library keeps to itself.
        $retried = (new \ReflectionClassConstant(Call::class, 'RETRYABLE_STATUSES'))->getValue();
        $keyInUse = (new \ReflectionClassConstant(Call::class, 'IDEMPOTENCY_KEY_IN_USE'))->getValue();
        self::assertSame([429, 502, 503, 504], $retried);
        self::assertStringContainsString('respuestas `429`, `502`, `503` y `504`', $readme);
        self::assertIsString($keyInUse);
        self::assertStringContainsString("(`{$keyInUse}`)", $readme);
    }

    public function testThePagesTheTextSpeaksOfAreTheOnesOfTheApi(): void
    {
        /** @var array{paths: array<string, array<string, array{parameters?: list<array{name: string, schema: array<string, mixed>}>}>>} $document */
        $document = json_decode((string) file_get_contents(__DIR__ . '/../openapi/venti.json'), true, 512, JSON_THROW_ON_ERROR);
        $limit = array_column($document['paths']['/customers']['get']['parameters'] ?? [], 'schema', 'name')['limit'];

        self::assertSame(['maximum' => 200, 'default' => 10], array_intersect_key($limit, ['maximum' => true, 'default' => true]));
        self::assertStringContainsString('páginas de hasta 200 objetos (10 por defecto)', self::readme());
    }
}
