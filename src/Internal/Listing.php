<?php

declare(strict_types=1);

namespace VentiPay\Internal;

use VentiPay\VentiObject;
use VentiPay\VentiPay;

/**
 * Where a list is and how it was asked for: what it takes to ask for another of its pages.
 *
 * @internal
 *
 * @template T of VentiObject
 */
final class Listing
{
    /**
     * @param class-string<T> $class The class of each item.
     * @param array<array-key, mixed> $options
     */
    public function __construct(
        public readonly VentiPay $client,
        public readonly string $class,
        public readonly string $path,
        public readonly array $options,
    ) {}
}
