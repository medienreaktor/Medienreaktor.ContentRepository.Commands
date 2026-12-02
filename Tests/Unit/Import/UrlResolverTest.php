<?php

declare(strict_types=1);

namespace Medienreaktor\ContentRepository\Commands\Tests\Unit\Import;

use Medienreaktor\ContentRepository\Commands\Import\UrlResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class UrlResolverTest extends TestCase
{
    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function targets(): iterable
    {
        yield 'site root' => ['/', true];
        yield 'path' => ['/en/about', true];
        yield 'absolute URL' => ['https://example.com/imprint', true];
        yield 'node aggregate id' => ['post-1', false];
        yield 'uuid' => ['6f288de6-640f-4145-bfbb-c594af2b2b88', false];
    }

    #[DataProvider('targets')]
    public function testAUrlIsToldFromANodeAggregateId(string $target, bool $isUrl): void
    {
        self::assertSame($isUrl, UrlResolver::isUrl($target));
    }
}
