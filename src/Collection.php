<?php

declare(strict_types=1);

namespace VentiPay;

use VentiPay\Internal\Json;

/**
 * A list the API answers whole, without pages:
 *
 *     foreach ($venti->balance->retrieve() as $balance) { ... }
 *
 * @template T of VentiObject
 *
 * @implements \IteratorAggregate<int, T>
 */
final class Collection implements \IteratorAggregate, \Countable, \JsonSerializable
{
    /**
     * @internal
     *
     * @param list<T> $data The items of the list.
     * @param array<array-key, mixed> $items The list as the API sent it, decoded.
     */
    public function __construct(public readonly array $data, private readonly array $items, public readonly LastResponse $lastResponse) {}

    /** @return \ArrayIterator<int, T> */
    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->data);
    }

    public function count(): int
    {
        return count($this->data);
    }

    /**
     * Every item as arrays by key all the way down.
     *
     * @return list<array<array-key, mixed>>
     */
    public function toArray(): array
    {
        return array_map(static fn(VentiObject $item): array => $item->toArray(), $this->data);
    }

    /**
     * What `json_encode` writes: the list as the API sent it. A copy, so the list stays what the API sent.
     *
     * @return array<array-key, mixed>
     */
    public function jsonSerialize(): array
    {
        return array_map(Json::copy(...), $this->items);
    }
}
