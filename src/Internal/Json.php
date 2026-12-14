<?php

declare(strict_types=1);

namespace VentiPay\Internal;

use VentiPay\VentiPayError;

/**
 * JSON as it travels. An answer is decoded with its objects kept apart from its
 * lists (`{}` is not `[]`), so what the library hands back says what the API said.
 *
 * @internal
 */
final class Json
{
    /** The body of an answer: what its JSON says, or its text when it is not JSON. */
    public static function parse(string $content): mixed
    {
        try {
            return json_decode($content, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $content;
        }
    }

    /**
     * A decoded value with its objects turned into arrays by key, all the way down.
     */
    public static function plain(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            return self::plainObject($value);
        }

        return is_array($value) ? array_map(self::plain(...), $value) : $value;
    }

    /**
     * A decoded object as an array by key, with the objects inside it turned into arrays too.
     * PHP reads a key that is a number as one, so not every key is a string.
     *
     * @return array<array-key, mixed>
     */
    public static function plainObject(\stdClass $object): array
    {
        return array_map(self::plain(...), get_object_vars($object));
    }

    /** A decoded value apart from the one it was copied from, all the way down. */
    public static function copy(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            return (object) array_map(self::copy(...), get_object_vars($value));
        }

        return is_array($value) ? array_map(self::copy(...), $value) : $value;
    }

    /**
     * The JSON of a body. Dates go as the API writes them; a value JSON has no
     * place for is refused, not sent as something else.
     */
    public static function encode(mixed $body): string
    {
        try {
            return json_encode(
                self::sendable($body),
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
            );
        } catch (\JsonException $error) {
            throw new VentiPayError("The body cannot be sent as JSON: {$error->getMessage()}", previous: $error);
        }
    }

    private static function sendable(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(self::sendable(...), $value);
        }
        if (!is_object($value)) {
            if (is_resource($value)) {
                throw new VentiPayError('The body cannot be sent as JSON: a resource is not a JSON value');
            }

            return $value;
        }
        if ($value instanceof \DateTimeInterface) {
            return Query::isoDateTime($value);
        }
        if ($value instanceof \JsonSerializable) {
            return self::sendable($value->jsonSerialize());
        }
        if ($value instanceof \BackedEnum) {
            return $value->value;
        }
        if ($value instanceof \stdClass) {
            // Kept an object, so one without fields is sent as `{}`.
            return (object) array_map(self::sendable(...), get_object_vars($value));
        }

        throw new VentiPayError('The body cannot be sent as JSON: ' . $value::class . ' is not a JSON value');
    }
}
