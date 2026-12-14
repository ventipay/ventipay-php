<?php

declare(strict_types=1);

namespace VentiPay\Internal;

use VentiPay\Collection;
use VentiPay\LastResponse;
use VentiPay\VentiObject;
use VentiPay\VentiPayUnknownError;

/**
 * The answer to a call that succeeded: what the API said, decoded, and the
 * response it came in.
 *
 * @internal
 */
final class Answer
{
    public function __construct(
        public readonly mixed $body,
        public readonly LastResponse $lastResponse,
        private readonly bool $isWrite,
    ) {}

    /**
     * The answer as the object the operation is documented to give.
     *
     * @template T of VentiObject
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    public function object(string $class): VentiObject
    {
        return $this->body instanceof \stdClass ? new $class($this->body, $this->lastResponse) : throw $this->unexpected('an object');
    }

    /**
     * The answer as the list the operation is documented to give, when it is one that has no pages.
     *
     * @template T of VentiObject
     *
     * @param class-string<T> $class
     *
     * @return Collection<T>
     */
    public function collection(string $class): Collection
    {
        if (!is_array($this->body)) {
            throw $this->unexpected('a list of objects');
        }

        return new Collection(VentiObject::listOf($class, $this->body) ?? throw $this->unexpected('a list of objects'), $this->body, $this->lastResponse);
    }

    /**
     * The answer of an operation the library has no method for.
     *
     * @return VentiObject|Collection<VentiObject>
     */
    public function any(): VentiObject|Collection
    {
        return is_array($this->body) ? $this->collection(VentiObject::class) : $this->object(VentiObject::class);
    }

    /**
     * The API answers a success with JSON, an object or a list. Anything else
     * under a 2xx (a page of a proxy, an answer cut short) is not what the caller
     * was promised, and passing it on as one would hide that until a field is read.
     *
     * @internal
     */
    public function unexpected(string $expected): VentiPayUnknownError
    {
        $carriedOut = $this->isWrite ? '. The operation may have been carried out' : '';

        return new VentiPayUnknownError(
            "The Venti API answered {$this->lastResponse->status} with a body that is not {$expected}{$carriedOut}",
            status: $this->lastResponse->status,
            requestId: $this->lastResponse->requestId,
            headers: $this->lastResponse->headers,
        );
    }
}
