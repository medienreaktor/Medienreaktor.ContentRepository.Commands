<?php

declare(strict_types=1);

namespace Medienreaktor\ContentRepository\Commands\Import;

use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepositoryRegistry\ContentRepositoryRegistry;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Mvc\Routing\Dto\RouteParameters;
use Neos\Neos\Domain\Model\Site;
use Neos\Neos\FrontendRouting\DimensionResolution\DelegatingResolver;
use Neos\Neos\FrontendRouting\DimensionResolution\RequestToDimensionSpacePointContext;
use Neos\Neos\FrontendRouting\Exception\NodeNotFoundException;
use Neos\Neos\FrontendRouting\Projection\DocumentUriPathFinder;
use Neos\Neos\FrontendRouting\SiteDetection\SiteDetectionResult;

/**
 * Finds the document a URL shows, the way Neos does when the URL is requested.
 *
 * The host names the site — a path without one means the site of the manifest — the site's
 * dimension resolver reads the dimension from the URL (a language prefix, say), and what remains is
 * looked up among the URL paths of the site's documents in the live workspace.
 *
 * A URL survives moving content between servers where a node aggregate id does not: ids of
 * documents created there differ, paths do not, and a domain is replaced by search and replace.
 */
#[Flow\Scope('singleton')]
final class UrlResolver
{
    public function __construct(
        private readonly SiteResolver $siteResolver,
        private readonly DelegatingResolver $dimensionResolver,
        private readonly ContentRepositoryRegistry $contentRepositoryRegistry,
    ) {
    }

    /**
     * Whether a reference target is written as a URL rather than as a node aggregate id.
     */
    public static function isUrl(string $target): bool
    {
        return str_starts_with($target, '/') || preg_match('#^https?://#i', $target) === 1;
    }

    /**
     * @throws \RuntimeException naming what the URL failed on
     */
    public function resolve(string $url, ?Site $currentSite): NodeAggregateId
    {
        $parts = parse_url($url);

        if ($parts === false) {
            throw new \RuntimeException(sprintf('"%s" is not a URL.', $url), 1796500020);
        }

        if (isset($parts['host'])) {
            $site = $this->siteResolver->findDomain($parts['host'])?->getSite()
                ?? throw new \RuntimeException(sprintf('No site has the domain %s.', $parts['host']), 1796500021);
        } else {
            $site = $currentSite ?? throw new \RuntimeException(
                sprintf('"%s" is relative to the site of the file, and that site does not exist yet.', $url),
                1796500022
            );
        }

        $path = ltrim((string)($parts['path'] ?? ''), '/');
        $configuration = $site->getConfiguration();
        $suffix = $configuration->uriPathSuffix;

        if ($suffix !== '' && str_ends_with($path, $suffix)) {
            $path = substr($path, 0, -strlen($suffix));
        }

        $routeParameters = SiteDetectionResult::create($site->getNodeName(), $configuration->contentRepositoryId)
            ->storeInRouteParameters(RouteParameters::createEmpty());
        $resolved = $this->dimensionResolver->fromRequestToDimensionSpacePoint(
            RequestToDimensionSpacePointContext::fromUriPathAndRouteParametersAndResolvedSite($path, $routeParameters, $site)
        );

        $finder = $this->contentRepositoryRegistry->get($configuration->contentRepositoryId)->projectionState(DocumentUriPathFinder::class);

        try {
            return $finder->getEnabledBySiteNodeNameUriPathAndDimensionSpacePointHash(
                $site->getNodeName(),
                trim($resolved->remainingUriPath, '/'),
                $resolved->resolvedDimensionSpacePoint->hash
            )->getNodeAggregateId();
        } catch (NodeNotFoundException $exception) {
            throw new \RuntimeException(
                sprintf('No document of the site "%s" has the URL %s (in %s).', $site->getNodeName()->value, $url, json_encode($resolved->resolvedDimensionSpacePoint->coordinates)),
                1796500023,
                $exception
            );
        }
    }
}
