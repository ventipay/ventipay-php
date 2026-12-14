<?php

declare(strict_types=1);

namespace VentiPay;

use VentiPay\Internal\Json;

/**
 * An object of the API. Its fields are read as properties, by the name the API
 * gives them:
 *
 *     $checkout = $venti->checkouts->retrieve('chk_...');
 *     $checkout->status;
 *     $checkout->customer?->email;
 *
 * A field the API left out reads as `null`. A field that holds another object
 * of the API is one of these too; anything else (a list of values, metadata)
 * is what PHP decodes it to, with objects as arrays by key.
 *
 * The classes of `VentiPay\Types` say which fields each object has. They are
 * generated from the API's document and declare the fields for your editor and
 * for static analysis; an object keeps whatever the API sent, so a field newer
 * than this version of the library is still there to read.
 *
 * A field also reads by key (`$checkout['status']`), and `foreach` goes over
 * the fields. An object this version of the library has no class for is an
 * array, and becomes an object once a later version has one: what reads it by
 * key, or goes over it, works with both.
 *
 * @implements \ArrayAccess<int|string, mixed>
 * @implements \IteratorAggregate<int|string, mixed>
 */
class VentiObject implements \ArrayAccess, \IteratorAggregate, \JsonSerializable
{
    /**
     * The fields that hold objects of the API: the class of each, or `[class]` for a list of them.
     *
     * @var array<string, class-string<VentiObject>|array{class-string<VentiObject>}>
     */
    protected const OBJECTS = [];

    /** @var array<string, mixed> The fields already read, as they were handed out. */
    private array $read = [];

    /**
     * @param \stdClass $values The object as the API sent it, decoded.
     * @param LastResponse|null $lastResponse The HTTP response it came in, on the object a method returned.
     */
    final public function __construct(
        private readonly \stdClass $values,
        public readonly ?LastResponse $lastResponse = null,
    ) {}

    public function __get(string $name): mixed
    {
        if (!array_key_exists($name, $this->read)) {
            $this->read[$name] = self::hydrate(static::OBJECTS[$name] ?? null, $this->values->{$name} ?? null);
        }

        return $this->read[$name];
    }

    public function __isset(string $name): bool
    {
        return isset($this->values->{$name});
    }

    public function __set(string $name, mixed $value): never
    {
        throw new VentiPayError("An object of the API cannot be changed: \"{$name}\" was not set. Send the change with a method of the client");
    }

    public function __unset(string $name): never
    {
        throw new VentiPayError("An object of the API cannot be changed: \"{$name}\" was not removed");
    }

    public function offsetExists(mixed $offset): bool
    {
        return $this->__isset(self::key($offset));
    }

    public function offsetGet(mixed $offset): mixed
    {
        return $this->__get(self::key($offset));
    }

    public function offsetSet(mixed $offset, mixed $value): never
    {
        $this->__set(self::key($offset), $value);
    }

    public function offsetUnset(mixed $offset): never
    {
        $this->__unset(self::key($offset));
    }

    /** Every field the API sent, as it reads by name. */
    public function getIterator(): \Generator
    {
        foreach (array_keys(get_object_vars($this->values)) as $name) {
            yield $name => $this->__get((string) $name);
        }
    }

    /**
     * The object with every field, as arrays by key all the way down.
     *
     * @return array<array-key, mixed>
     */
    public function toArray(): array
    {
        return Json::plainObject($this->values);
    }

    /** What `json_encode` writes: the object as the API sent it. A copy, so the object stays what the API sent. */
    public function jsonSerialize(): \stdClass
    {
        return (object) Json::copy($this->values);
    }

    /** @return array<array-key, mixed> */
    public function __debugInfo(): array
    {
        return $this->toArray();
    }

    /**
     * The items of a list the API answered, each as the object it is documented to be.
     * Null when one of them is not an object: the list is then not the one that was promised.
     *
     * @internal
     *
     * @template T of VentiObject
     *
     * @param class-string<T> $class
     * @param array<array-key, mixed> $items
     *
     * @return list<T>|null
     */
    public static function listOf(string $class, array $items): ?array
    {
        $objects = [];
        foreach ($items as $item) {
            if (!$item instanceof \stdClass) {
                return null;
            }
            $objects[] = new $class($item);
        }

        return $objects;
    }

    /** A key of the API is a string; PHP hands over one that is a number as a number. */
    private static function key(mixed $offset): string
    {
        return is_string($offset) || is_int($offset) ? (string) $offset : throw new VentiPayError('A field of an object of the API is read by its name');
    }

    /**
     * @param class-string<VentiObject>|array{class-string<VentiObject>}|null $class
     */
    private static function hydrate(string|array|null $class, mixed $value): mixed
    {
        // A value that is not what the document says is handed out as it came, not refused.
        if (is_string($class) && $value instanceof \stdClass) {
            return new $class($value);
        }
        if (is_array($class) && is_array($value)) {
            return array_map(static fn(mixed $item): mixed => self::hydrate($class[0], $item), $value);
        }

        return Json::plain($value);
    }
}
