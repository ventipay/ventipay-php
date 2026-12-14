<?php

declare(strict_types=1);

namespace VentiPay\Internal;

use VentiPay\File;

/**
 * A form with files (`multipart/form-data`), written here so every attempt of a
 * call sends the same bytes.
 *
 * @internal
 */
final class Multipart
{
    public readonly string $contentType;
    public readonly string $body;

    /**
     * @param array<array-key, string> $fields A name that is a number is one PHP hands over as a number.
     * @param list<array{string, File}> $files Each with the name of its field.
     */
    public function __construct(array $fields, array $files)
    {
        $boundary = bin2hex(random_bytes(16));
        $parts = [];
        foreach ($fields as $name => $value) {
            $parts[] = 'Content-Disposition: form-data; name="' . self::quoted((string) $name) . "\"\r\n\r\n{$value}";
        }
        foreach ($files as [$name, $file]) {
            $parts[] = 'Content-Disposition: form-data; name="' . self::quoted($name) . '"; filename="' . self::quoted($file->filename) . "\"\r\n"
                . 'Content-Type: ' . self::line($file->contentType) . "\r\n\r\n{$file->contents()}";
        }
        $this->contentType = "multipart/form-data; boundary={$boundary}";
        $this->body = implode('', array_map(static fn(string $part): string => "--{$boundary}\r\n{$part}\r\n", $parts)) . "--{$boundary}--\r\n";
    }

    /** A name as it goes between quotes in a header of a part, the way browsers write it. */
    private static function quoted(string $name): string
    {
        return strtr($name, ['"' => '%22', "\r" => '%0D', "\n" => '%0A']);
    }

    private static function line(string $value): string
    {
        return strtr($value, ["\r" => '', "\n" => '']);
    }
}
