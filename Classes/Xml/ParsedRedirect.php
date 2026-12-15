<?php

declare(strict_types=1);

namespace Medienreaktor\ContentRepository\Commands\Xml;

/**
 * One <crm:redirect>: an old URL path of the site and what it leads to now.
 *
 * The target is one of three kinds, so that a manifest never has to know the URL a document or a
 * file gets on the server it is imported on:
 *
 * - node:  a document by node aggregate id, in the file's dimension space point, optionally in a
 *          format ("xml" for a feed);
 * - asset: an asset of the file by its manifest id, at its public URL;
 * - url:   a URL as it is, absolute or a path.
 */
final readonly class ParsedRedirect
{
    public const string NODE = 'node';
    public const string ASSET = 'asset';
    public const string URL = 'url';

    public function __construct(
        public string $from,
        public string $kind,
        public string $target,
        public ?string $format,
        public int $status,
        public int $line,
    ) {
    }
}
