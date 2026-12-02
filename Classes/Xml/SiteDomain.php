<?php

declare(strict_types=1);

namespace Medienreaktor\ContentRepository\Commands\Xml;

/**
 * The domain a manifest's site is served under: a host, with the scheme and port when given.
 *
 * Written as a URL ("https://blog.example.com") or a bare host ("blog.example.com").
 */
final readonly class SiteDomain
{
    public function __construct(
        public string $host,
        public ?string $scheme = null,
        public ?int $port = null,
    ) {
    }

    /**
     * @throws \InvalidArgumentException if the value names no host, or more than one
     */
    public static function fromString(string $value): self
    {
        $value = trim($value);
        $parts = parse_url(str_contains($value, '://') ? $value : 'placeholder://' . $value) ?: [];
        $host = strtolower((string)($parts['host'] ?? ''));
        $path = trim((string)($parts['path'] ?? ''), '/');

        if ($host === '' || $path !== '' || isset($parts['query']) || isset($parts['fragment']) || isset($parts['user'])) {
            throw new \InvalidArgumentException(sprintf('"%s" is not a domain: write a host, or a URL with nothing after the host.', $value), 1796500001);
        }

        $scheme = str_contains($value, '://') ? strtolower((string)($parts['scheme'] ?? '')) : null;

        if ($scheme !== null && $scheme !== 'http' && $scheme !== 'https') {
            throw new \InvalidArgumentException(sprintf('"%s" is not a domain: the scheme has to be http or https.', $value), 1796500002);
        }

        return new self($host, $scheme, isset($parts['port']) ? (int)$parts['port'] : null);
    }

    public function __toString(): string
    {
        return ($this->scheme !== null ? $this->scheme . '://' : '') . $this->host . ($this->port !== null ? ':' . $this->port : '');
    }
}
