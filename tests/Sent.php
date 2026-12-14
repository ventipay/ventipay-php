<?php

declare(strict_types=1);

namespace VentiPay\Tests;

/** A request as it left the client. */
final class Sent
{
    public readonly string $path;
    public readonly string $search;

    /** @var array<string, string> By name in lower case, which is how they travel. */
    public readonly array $headers;

    /** What the body says, when it is JSON. */
    public readonly mixed $body;

    /** @param array<string, string> $headers */
    public function __construct(
        public readonly string $method,
        public readonly string $url,
        array $headers,
        public readonly ?string $content,
        public readonly float $timeout,
    ) {
        $withoutServer = (string) preg_replace('#^https?://[^/]+#', '', $url);
        [$this->path, $this->search] = explode('?', $withoutServer, 2) + [1 => ''];
        $this->headers = array_change_key_case($headers, CASE_LOWER);
        $isJson = str_starts_with($this->headers['content-type'] ?? '', 'application/json');
        $this->body = $content !== null && $isJson ? json_decode($content, true, 512, JSON_THROW_ON_ERROR) : null;
    }

    /**
     * The query string as the names and values the API reads from it, in order.
     *
     * @return list<array{string, string}>
     */
    public function query(): array
    {
        $pairs = [];
        foreach ($this->search === '' ? [] : explode('&', $this->search) as $pair) {
            [$name, $value] = explode('=', $pair, 2) + [1 => ''];
            $pairs[] = [rawurldecode($name), rawurldecode($value)];
        }

        return $pairs;
    }
}
