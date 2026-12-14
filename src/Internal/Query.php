<?php

declare(strict_types=1);

namespace VentiPay\Internal;

use VentiPay\VentiPayError;

/**
 * Query strings the way the API reads them: lists as `key[]=a&key[]=b`, nested
 * objects as `key[sub]=value`, dates as ISO 8601. An object or a list inside a
 * list takes its position (`key[0][sub]=value`), so each one stays apart from
 * the next. `null` and an empty list are left out: they name no value. Anything
 * else that is not a plain value is refused: a filter that silently disappears
 * returns a list nobody asked for.
 *
 * @internal
 */
final class Query
{
    /** What `encodeURIComponent` leaves as it is, so every library of Venti writes the same URL. */
    private const UNRESERVED = ['%21' => '!', '%2A' => '*', '%27' => "'", '%28' => '(', '%29' => ')'];

    /** @param array<array-key, mixed> $query */
    public static function serialize(array $query): string
    {
        $pairs = [];
        foreach ($query as $key => $value) {
            self::append($pairs, (string) $key, $value);
        }

        return implode('&', $pairs);
    }

    public static function encode(string $text): string
    {
        return strtr(rawurlencode($text), self::UNRESERVED);
    }

    /** An instant as the API writes it: UTC, to the millisecond. */
    public static function isoDateTime(\DateTimeInterface $value): string
    {
        return \DateTimeImmutable::createFromInterface($value)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
    }

    /** @param list<string> $pairs */
    private static function append(array &$pairs, string $key, mixed $value): void
    {
        if ($value === null) {
            return;
        }
        if (is_array($value)) {
            $isList = array_is_list($value);
            foreach ($value as $name => $item) {
                $isNested = is_array($item) || $item instanceof \stdClass;
                self::append($pairs, $isList && !$isNested ? "{$key}[]" : "{$key}[{$name}]", $item);
            }

            return;
        }
        if ($value instanceof \stdClass) {
            foreach (get_object_vars($value) as $name => $item) {
                self::append($pairs, "{$key}[{$name}]", $item);
            }

            return;
        }

        $pairs[] = self::encode($key) . '=' . self::encode(self::text($key, $value));
    }

    private static function text(string $key, mixed $value): string
    {
        if ($value instanceof \BackedEnum) {
            $value = $value->value;
        }

        return match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            is_string($value) => $value,
            is_int($value) => (string) $value,
            is_float($value) && is_finite($value) => self::number($value),
            $value instanceof \DateTimeInterface => self::isoDateTime($value),
            default => throw new VentiPayError(
                "The query parameter \"{$key}\" must be a string, number, boolean, date or array",
            ),
        };
    }

    private static function number(float $value): string
    {
        $isWhole = floor($value) === $value && abs($value) < PHP_INT_MAX;

        // json_encode writes the shortest text that reads back as the same number.
        return $isWhole ? (string) (int) $value : json_encode($value, JSON_THROW_ON_ERROR);
    }
}
