<?php

declare(strict_types=1);

namespace VentiPay\Tests;

use VentiPay\Types;
use VentiPay\VentiObject;
use VentiPay\VentiPayError;

final class ObjectTest extends TestCase
{
    private const CHECKOUT = '{"id":"chk_1","object":"checkout","status":"paid","amount":19990,"refunded":false,"discount":0.0,'
        . '"customer":{"id":"cus_1","object":"customer","email":"ana@example.com"},"payment_method":null,'
        . '"items":[{"name":"Pedido #1042","unit_price":19990,"quantity":1}],"metadata":{},"urls":{"success":"https://tienda.cl/gracias"},'
        . '"newer_than_the_library":{"a":[1,{"b":null}]}}';

    private function checkout(): Types\Checkout
    {
        [$venti] = $this->client([['body' => self::CHECKOUT, 'headers' => ['X-Request-Id' => 'req_1']]]);

        return $venti->checkouts->retrieve('chk_1');
    }

    public function testAFieldIsReadAsAPropertyByTheNameTheApiGivesIt(): void
    {
        $checkout = $this->checkout();

        self::assertSame('chk_1', $checkout->id);
        self::assertSame('paid', $checkout->status);
        self::assertSame(19990, $checkout->amount);
        self::assertFalse($checkout->refunded);
        self::assertSame('req_1', $checkout->lastResponse?->requestId);
    }

    public function testAFieldThatHoldsAnObjectOfTheApiIsOneTooAndTheSameOneEveryTimeItIsRead(): void
    {
        $checkout = $this->checkout();

        self::assertInstanceOf(Types\Customer::class, $checkout->customer);
        self::assertSame('ana@example.com', $checkout->customer->email);
        self::assertSame($checkout->customer, $checkout->customer);
        // Only the object a method returned came in a response of its own.
        self::assertNull($checkout->customer->lastResponse);
    }

    public function testAFieldTheApiLeftOutOrSentEmptyReadsAsNullAndIssetTellsThemFromOneThatIsThere(): void
    {
        $checkout = $this->checkout();

        self::assertNull($checkout->payment_method?->id);
        self::assertNull($checkout->payment_method);
        self::assertNull($checkout->__get('not_a_field'));
        self::assertTrue(isset($checkout->id));
        self::assertTrue(isset($checkout->customer->email));
        self::assertFalse(isset($checkout->payment_method));
        self::assertFalse(isset($checkout->not_a_field));
        self::assertTrue(empty($checkout->refunded));
    }

    public function testAValueThatIsNotAnObjectOfTheApiIsWhatPhpDecodesItToWithObjectsAsArrays(): void
    {
        $checkout = $this->checkout();

        self::assertSame([], $checkout->metadata);
        self::assertSame(['a' => [1, ['b' => null]]], $checkout->__get('newer_than_the_library'));
    }

    public function testAFieldAlsoReadsByKeySoWhatReadAnArrayStillReadsTheObjectALaterVersionMakesOfIt(): void
    {
        $checkout = $this->checkout();

        self::assertSame('paid', $checkout['status']);
        self::assertInstanceOf(Types\Customer::class, $checkout['customer']);
        // The same read, on a field this version has a class for and on one it does not.
        self::assertSame('ana@example.com', $checkout['customer']['email']);
        $newer = $checkout['newer_than_the_library'];
        self::assertIsArray($newer);
        self::assertSame([1, ['b' => null]], $newer['a']);
        self::assertTrue(isset($checkout['id'], $checkout['customer']['email']));
        self::assertFalse(isset($checkout['payment_method']));
        self::assertFalse(isset($checkout['not_a_field']));
        self::assertNull($checkout['not_a_field']);
        /** @phpstan-ignore offsetAccess.notFound (the mistake a caller without static analysis makes) */
        $this->caught(VentiPayError::class, static fn() => $checkout[1.5], 'is read by its name');

        // A key that is a number is one PHP hands over as a number.
        [$venti] = $this->client([['body' => '{"3":{"amount":1000},"6":{"amount":2000}}']]);
        $preview = $venti->loans->previewInstallments('loan_1');
        self::assertSame(['amount' => 2000], $preview[6]);
        self::assertSame(['amount' => 1000], $preview['3']);
    }

    public function testGoingOverAnObjectGivesItsFieldsAsTheyReadByName(): void
    {
        $checkout = $this->checkout();

        $fields = iterator_to_array($checkout);

        self::assertSame(array_keys($checkout->toArray()), array_keys($fields));
        self::assertSame('paid', $fields['status']);
        self::assertSame($checkout->customer, $fields['customer']);
        self::assertSame(['a' => [1, ['b' => null]]], $fields['newer_than_the_library']);
        self::assertArrayNotHasKey('lastResponse', $fields);
    }

    public function testAnObjectCannotBeChanged(): void
    {
        $checkout = $this->checkout();
        $this->caught(VentiPayError::class, static function () use ($checkout): void {
            $checkout['status'] = 'cancelled';
        }, '"status" was not set');
        $this->caught(VentiPayError::class, static function () use ($checkout): void {
            unset($checkout['status']);
        }, '"status" was not removed');
        // Nor through what it hands to `json_encode`.
        $written = $checkout->jsonSerialize();
        self::assertInstanceOf(\stdClass::class, $written->customer);
        $written->status = 'cancelled';
        $written->customer->email = 'otra@example.com';
        self::assertSame('paid', $checkout->status);
        self::assertSame('ana@example.com', $checkout->customer?->email);

        /** @phpstan-ignore assign.propertyReadOnly */
        $this->caught(VentiPayError::class, static fn() => $checkout->status = 'cancelled', '"status" was not set');
        $this->caught(VentiPayError::class, static function () use ($checkout): void {
            unset($checkout->status);
        }, '"status" was not removed');
        self::assertSame('paid', $checkout->status);
    }

    public function testAnObjectIsWrittenBackAsTheJsonTheApiSentAndAsArraysWhenAskedTo(): void
    {
        $checkout = $this->checkout();

        // An empty object stays one and a float stays a float, which arrays cannot say.
        self::assertSame(self::CHECKOUT, json_encode($checkout, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION));
        $array = $checkout->toArray();
        self::assertSame('chk_1', $array['id']);
        self::assertSame(['id' => 'cus_1', 'object' => 'customer', 'email' => 'ana@example.com'], $array['customer']);
        self::assertSame([['name' => 'Pedido #1042', 'unit_price' => 19990, 'quantity' => 1]], $array['items']);
        self::assertSame([], $array['metadata']);
        self::assertSame($array, $checkout->__debugInfo());
        self::assertStringContainsString('[id] => chk_1', print_r($checkout, true));
    }

    public function testAValueThatIsNotWhatTheDocumentSaysIsHandedOutAsItCameNotRefused(): void
    {
        [$venti] = $this->client([['body' => '{"id":"chk_1","customer":"cus_1","items":{"0":{"name":"a"}},"amount":"19990"}']]);

        $checkout = $venti->checkouts->retrieve('chk_1');

        self::assertSame('cus_1', $checkout->__get('customer'));
        self::assertSame([['name' => 'a']], $checkout->__get('items'));
        self::assertSame('19990', $checkout->__get('amount'));
    }

    public function testEveryTypeNamesItsFieldsForAnEditorAndHoldsTheObjectsItSaysItHolds(): void
    {
        $types = glob(__DIR__ . '/../src/Types/*.php') ?: [];
        self::assertGreaterThan(100, count($types));
        $extended = array_map(static fn(string $file): string|false => get_parent_class('VentiPay\\Types\\' . basename($file, '.php')), $types);
        self::assertContains(Types\Product::class, $extended);

        foreach ($types as $file) {
            /** @var class-string<VentiObject> $class */
            $class = 'VentiPay\\Types\\' . basename($file, '.php');
            $reflection = new \ReflectionClass($class);
            self::assertTrue($reflection->isSubclassOf(VentiObject::class), $class);
            // Only an object another one is made from is left open, for the class of that other one.
            self::assertSame(!in_array($class, $extended, true), $reflection->isFinal(), $class);
            /** @var array<string, string|array{string}> $objects */
            $objects = $reflection->getConstant('OBJECTS');
            foreach ($objects as $field => $held) {
                $heldClass = is_array($held) ? $held[0] : $held;
                self::assertTrue(is_subclass_of($heldClass, VentiObject::class), "{$class}::{$field}");
                self::assertMatchesRegularExpression('/@property-read \S.* \$' . preg_quote($field, '/') . '\b/', (string) $reflection->getDocComment(), "{$class}::{$field}");
            }
        }
    }
}
