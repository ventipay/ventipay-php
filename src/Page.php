<?php

declare(strict_types=1);

namespace VentiPay;

use VentiPay\Internal\Answer;
use VentiPay\Internal\Json;
use VentiPay\Internal\Listing;

/**
 * One page of a list. The API answers a list one page at a time, at most 200
 * items a page. A list method returns the first page, which is also every item
 * of the list to iterate, asking for the following pages as it goes:
 *
 *     $page = $venti->customers->list(['limit' => 50]);
 *     foreach ($venti->customers->list() as $customer) { ... }
 *     $customers = $venti->customers->list()->toList(limit: 1000);
 *
 * A list started with `ending_before` is walked the other way: towards the start
 * of the list, each page from its last item to its first, so the items keep
 * coming in one continuous order away from the cursor.
 *
 * @template T of VentiObject
 *
 * @implements \IteratorAggregate<int, T>
 */
final class Page implements \IteratorAggregate, \JsonSerializable
{
    private const MAX_PAGE_SIZE = 200;

    /** @var list<T> The items of this page. */
    public readonly array $data;
    public readonly bool $hasMore;
    public readonly ?bool $hasPrevious;
    public readonly ?string $nextCursor;
    public readonly ?string $previousCursor;
    public readonly LastResponse $lastResponse;

    /** The page as the API sent it, decoded. */
    private readonly \stdClass $body;

    /**
     * @param Listing<T> $listing
     * @param array<array-key, mixed> $query The query this page was asked with.
     */
    private function __construct(private readonly Listing $listing, private readonly array $query, Answer $answer)
    {
        $body = $answer->body;
        $data = $body instanceof \stdClass && is_array($body->data ?? null) ? VentiObject::listOf($listing->class, $body->data) : null;
        if (!$body instanceof \stdClass || $data === null) {
            throw $answer->unexpected('a page of a list');
        }
        $this->body = $body;
        $this->data = $data;
        $this->hasMore = ($body->has_more ?? null) === true;
        $this->hasPrevious = is_bool($body->has_previous ?? null) ? $body->has_previous : null;
        $this->nextCursor = is_string($body->next_cursor ?? null) ? $body->next_cursor : null;
        $this->previousCursor = is_string($body->previous_cursor ?? null) ? $body->previous_cursor : null;
        $this->lastResponse = $answer->lastResponse;
    }

    /**
     * The first page of a list, asked for now. What a generated `list` method calls.
     *
     * @internal
     *
     * @template TItem of VentiObject
     *
     * @param class-string<TItem> $class
     * @param array<array-key, mixed> $query
     * @param array<array-key, mixed> $options
     *
     * @return self<TItem>
     */
    public static function first(VentiPay $client, string $class, string $path, array $query, array $options): self
    {
        return self::fetch(new Listing($client, $class, $path, $options), $query);
    }

    /**
     * Every item from this page on, across pages.
     *
     * @return \Generator<int, T>
     */
    public function getIterator(): \Generator
    {
        return $this->walk(null);
    }

    /**
     * This page as arrays by key all the way down, the way the API sent it: its items under `data`.
     *
     * @return array<array-key, mixed>
     */
    public function toArray(): array
    {
        return Json::plainObject($this->body);
    }

    /** What `json_encode` writes: this page as the API sent it. */
    public function jsonSerialize(): \stdClass
    {
        return (object) Json::copy($this->body);
    }

    /**
     * Every item from this page on, across pages, up to `$limit`.
     *
     * @return list<T>
     */
    public function toList(int $limit): array
    {
        if ($limit < 0) {
            throw new VentiPayError('toList needs a limit, 0 or more: toList(limit: 1000)');
        }
        $taken = [];
        foreach ($limit === 0 ? [] : $this->walk($limit) as $item) {
            $taken[] = $item;
            if (count($taken) >= $limit) {
                break;
            }
        }

        return $taken;
    }

    /**
     * @param int|null $limit How many items the walk is for, when it has an end.
     *
     * @return \Generator<int, T>
     */
    private function walk(?int $limit): \Generator
    {
        $position = 0;
        for ($page = $this; $page !== null; $page = $page->following($limit)) {
            foreach ($page->isBackward() ? array_reverse($page->data) : $page->data as $item) {
                yield $position++ => $item;
            }
        }
    }

    /**
     * The page after this one in the direction of the walk, or null when this is the last.
     *
     * @return self<T>|null
     */
    private function following(?int $limit): ?self
    {
        // The API reports each direction on its own: has_more and next_cursor
        // forward, has_previous and previous_cursor backward.
        $isBackward = $this->isBackward();
        if ($this->data === [] || !($isBackward ? $this->hasPrevious : $this->hasMore)) {
            return null;
        }
        $cursor = $isBackward
            ? $this->previousCursor ?? self::idOf($this->data[0])
            : $this->nextCursor ?? self::idOf($this->data[count($this->data) - 1]);
        if ($cursor === null) {
            return null;
        }
        $query = $this->query;
        if ($isBackward) {
            $query['ending_before'] = $cursor;
        } else {
            unset($query['ending_before']);
            $query['starting_after'] = $cursor;
        }
        // Without a page size of its own, a list is fetched in pages as large as the limit allows, not the API's 10.
        if ($limit !== null && !isset($query['limit'])) {
            $query['limit'] = min($limit, self::MAX_PAGE_SIZE);
        }

        return self::fetch($this->listing, $query);
    }

    /**
     * @template TItem of VentiObject
     *
     * @param Listing<TItem> $listing
     * @param array<array-key, mixed> $query
     *
     * @return self<TItem>
     */
    private static function fetch(Listing $listing, array $query): self
    {
        return new self($listing, $query, $listing->client->call('GET', $listing->path, $query, options: $listing->options));
    }

    private function isBackward(): bool
    {
        return isset($this->query['ending_before']) && !isset($this->query['starting_after']);
    }

    private static function idOf(VentiObject $item): ?string
    {
        $id = $item->__get('id');

        return is_string($id) ? $id : null;
    }
}
