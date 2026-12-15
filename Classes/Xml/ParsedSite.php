<?php

declare(strict_types=1);

namespace Medienreaktor\ContentRepository\Commands\Xml;

/**
 * One <site> of a manifest: which site and dimension it describes, and its pages.
 *
 * Its redirects lead the site's old URLs to what replaced them; they are written once the pages are.
 *
 * With a domain, the site is found by it, and created with it if it does not exist yet — which is
 * what node type, package and title are for. The domain is what differs between the servers a
 * manifest is imported on, and so the one value to change when moving it.
 *
 * Assets are not here — they belong to the {@see ParsedManifest}, because the media library is
 * global rather than per-site.
 *
 * @see ManifestXmlParser for the format
 */
final readonly class ParsedSite
{
    /**
     * @param array<string,string> $dimensionSpacePoint
     * @param array<int,ParsedPage> $pages
     * @param array<int,ParsedRedirect> $redirects
     */
    public function __construct(
        public string $siteNodeName,
        public string $contentRepositoryId,
        public array $dimensionSpacePoint,
        public array $pages,
        public int $line,
        public ?SiteDomain $domain = null,
        public ?string $nodeTypeName = null,
        public ?string $packageKey = null,
        public ?string $title = null,
        public array $redirects = [],
    ) {
    }
}
