<?php

declare(strict_types=1);

namespace Medienreaktor\ContentRepository\Commands\Tests\Unit\Xml;

use Medienreaktor\ContentRepository\Commands\Xml\SiteDomain;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SiteDomainTest extends TestCase
{
    /**
     * @return iterable<string, array{string, SiteDomain}>
     */
    public static function domains(): iterable
    {
        yield 'bare host' => ['blog.example.com', new SiteDomain('blog.example.com')];
        yield 'URL' => ['https://blog.example.com', new SiteDomain('blog.example.com', 'https')];
        yield 'URL with slash and port' => ['http://Blog.Example.com:8080/', new SiteDomain('blog.example.com', 'http', 8080)];
    }

    #[DataProvider('domains')]
    public function testADomainIsReadFromAHostOrAUrl(string $value, SiteDomain $expected): void
    {
        self::assertEquals($expected, SiteDomain::fromString($value));
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function notDomains(): iterable
    {
        yield 'empty' => ['', 1796500001];
        yield 'with a path' => ['https://example.com/blog', 1796500001];
        yield 'with a query' => ['https://example.com/?a=b', 1796500001];
        yield 'another scheme' => ['ftp://example.com', 1796500002];
    }

    #[DataProvider('notDomains')]
    public function testAnythingElseIsNotADomain(string $value, int $code): void
    {
        $this->expectExceptionCode($code);

        SiteDomain::fromString($value);
    }
}
