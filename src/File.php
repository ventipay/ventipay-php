<?php

declare(strict_types=1);

namespace VentiPay;

/**
 * A file to upload:
 *
 *     $venti->disputes->uploadEvidence('dis_...', [
 *         'files' => [File::fromPath('boleta.pdf'), File::fromString($pdf, 'guia-de-despacho.pdf')],
 *     ]);
 */
final class File
{
    private const DEFAULT_CONTENT_TYPE = 'application/octet-stream';

    private function __construct(
        private readonly ?string $path,
        private readonly ?string $contents,
        public readonly string $filename,
        public readonly string $contentType,
    ) {}

    /** A file on disk. It is read when the request is sent, and its name is the one it has there unless given. */
    public static function fromPath(string $path, ?string $filename = null, string $contentType = self::DEFAULT_CONTENT_TYPE): self
    {
        return new self($path, null, $filename ?? basename($path), $contentType);
    }

    /** The bytes of a file you already hold. */
    public static function fromString(string $contents, string $filename = 'upload', string $contentType = self::DEFAULT_CONTENT_TYPE): self
    {
        return new self(null, $contents, $filename, $contentType);
    }

    /** @internal */
    public function contents(): string
    {
        if ($this->path === null) {
            return (string) $this->contents;
        }
        $contents = is_file($this->path) ? @file_get_contents($this->path) : false;
        if ($contents === false) {
            throw new VentiPayError("The file \"{$this->path}\" cannot be read");
        }

        return $contents;
    }
}
