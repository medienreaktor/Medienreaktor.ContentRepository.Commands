<?php

declare(strict_types=1);

namespace Medienreaktor\ContentRepository\Commands\Import;

use GuzzleHttp\Psr7\ServerRequest;
use Medienreaktor\ContentRepository\Commands\Xml\ParsedRedirect;
use Neos\ContentRepository\Core\DimensionSpace\DimensionSpacePoint;
use Neos\ContentRepository\Core\SharedModel\ContentRepository\ContentRepositoryId;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAddress;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Core\Bootstrap;
use Neos\Flow\Http\HttpRequestHandlerInterface;
use Neos\Flow\Http\ServerRequestAttributes;
use Neos\Flow\Mvc\ActionRequest;
use Neos\Flow\Mvc\Routing\Dto\RouteParameters;
use Neos\Flow\ObjectManagement\ObjectManagerInterface;
use Neos\Flow\Persistence\PersistenceManagerInterface;
use Neos\Flow\ResourceManagement\ResourceManager;
use Neos\Media\Domain\Model\AssetInterface;
use Neos\Neos\Domain\Model\Site;
use Neos\Neos\FrontendRouting\NodeUriBuilder;
use Neos\Neos\FrontendRouting\NodeUriBuilderFactory;
use Neos\Neos\FrontendRouting\Options;
use Neos\Neos\FrontendRouting\SiteDetection\SiteDetectionResult;
use Neos\RedirectHandler\Storage\RedirectStorageInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Writes a site's <crm:redirect>s into the redirect handler (neos/redirecthandler), once its
 * pages are imported.
 *
 * Targets are resolved on the server the file is imported on, which is what keeps the file free of
 * its URLs: a document into the URL Neos builds for it in the file's dimension space point, an
 * asset into its public URL, a URL as it is. Each redirect applies to the site's primary domain.
 *
 * Two kinds are left out on purpose: an old path the site answers itself, because a redirect would
 * hide the page; and one leading to itself. A target that cannot be resolved (no such document, or a
 * hidden one) is a warning rather than an error, so the other redirects still get written.
 *
 * Redirects are added and updated, never removed: the redirect handler holds editors' redirects
 * too, and it cannot tell which of the others an earlier import wrote.
 */
#[Flow\Scope('singleton')]
final class RedirectWriter
{
    public const string CREATOR = 'cr:importxml';

    public function __construct(
        private readonly ObjectManagerInterface $objectManager,
        private readonly NodeUriBuilderFactory $nodeUriBuilderFactory,
        private readonly ResourceManager $resourceManager,
        private readonly PersistenceManagerInterface $persistenceManager,
        private readonly Bootstrap $bootstrap,
        private readonly UrlResolver $urlResolver,
    ) {
    }

    /**
     * @param array<int,ParsedRedirect> $redirects
     * @param array<string,AssetInterface> $assets the file's assets by manifest id
     * @param array<string,int> $declaredAssetIds manifest id => the line it is declared on
     * @param \Closure(string):void $onMessage
     */
    public function write(
        array $redirects,
        ?Site $site,
        ContentRepositoryId $contentRepositoryId,
        DimensionSpacePoint $dimensionSpacePoint,
        WorkspaceName $workspace,
        array $assets,
        array $declaredAssetIds,
        \Closure $onMessage,
        ImportReport $report,
        bool $dryRun,
    ): void {
        if ($redirects === []) {
            return;
        }

        if (!interface_exists(RedirectStorageInterface::class)) {
            throw new \RuntimeException('The manifest has redirects, which need the package neos/redirecthandler and a storage for it.', 1796500050);
        }

        foreach ($redirects as $redirect) {
            if ($redirect->kind === ParsedRedirect::ASSET && !isset($declaredAssetIds[$redirect->target])) {
                throw new \RuntimeException(
                    sprintf('Line %d: the redirect from %s leads to the asset "%s", which is not declared in <manifest>.', $redirect->line, $redirect->from, $redirect->target),
                    1796500051
                );
            }
        }

        if ($dryRun) {
            $onMessage(sprintf('Redirects: %d, written once the pages are.', count($redirects)));

            return;
        }

        if (!$workspace->isLive()) {
            // Redirects are not workspace-aware, and a document's URL exists only in live.
            $report->warnings[] = sprintf('The %d redirects were not written: they apply to the website, and this import went into the workspace "%s".', count($redirects), $workspace->value);

            return;
        }

        $domain = $site?->getPrimaryDomain();

        if ($site === null || $domain === null) {
            throw new \RuntimeException('The site has no primary domain for its redirects to apply to.', 1796500052);
        }

        $host = $domain->getHostname();
        $baseUri = sprintf('%s://%s%s/', $domain->getScheme() ?? 'https', $host, $domain->getPort() !== null ? ':' . $domain->getPort() : '');

        /** @var RedirectStorageInterface $storage */
        $storage = $this->objectManager->get(RedirectStorageInterface::class);
        $request = (new ServerRequest('GET', $baseUri))->withAttribute(
            ServerRequestAttributes::ROUTING_PARAMETERS,
            SiteDetectionResult::create($site->getNodeName(), $contentRepositoryId)->storeInRouteParameters(RouteParameters::createEmpty())
        );
        $uriBuilder = $this->nodeUriBuilderFactory->forActionRequest(ActionRequest::fromHttpRequest($request));

        // A resource's public URL is built from the base URI of the current request, and a command
        // has none: stand in a request to the site, which is where the files are served.
        $previousHandler = $this->bootstrap->getActiveRequestHandler();
        $this->bootstrap->setActiveRequestHandler(self::requestHandlerFor($request));

        try {
            foreach ($redirects as $redirect) {
                if ($this->isAnsweredBy($site, $redirect->from)) {
                    $report->redirectsSkipped++;
                    continue;
                }

                $target = $this->targetOf($redirect, $uriBuilder, $contentRepositoryId, $dimensionSpacePoint, $assets, $baseUri, $report);

                if ($target === null) {
                    continue;
                }

                if (trim((string)parse_url($target, PHP_URL_PATH), '/') === trim($redirect->from, '/') && !str_contains($target, '://')) {
                    $report->redirectsSkipped++;
                    continue;
                }

                $source = trim($redirect->from, '/');
                $existing = $storage->getOneBySourceUriPathAndHost($source, $host, false);

                if ($existing !== null && self::sameTarget($existing->getTargetUriPath(), $target) && $existing->getStatusCode() === $redirect->status) {
                    $report->redirectsUnchanged++;
                    continue;
                }

                if ($existing !== null) {
                    $storage->removeOneBySourceUriPathAndHost($source, $host);
                    $report->redirectsUpdated++;
                } else {
                    $report->redirectsAdded++;
                }

                $storage->addRedirect($source, $target, $redirect->status, [$host], self::CREATOR);
            }
        } finally {
            $this->bootstrap->setActiveRequestHandler($previousHandler);
        }

        $this->persistenceManager->persistAll();
        $onMessage(sprintf(
            'Redirects for %s: %d added, %d updated, %d unchanged, %d left out (answered by the site, or leading to themselves).',
            $host,
            $report->redirectsAdded,
            $report->redirectsUpdated,
            $report->redirectsUnchanged,
            $report->redirectsSkipped
        ));
    }

    /** The redirect handler stores a relative target without the slashes at either end. */
    private static function sameTarget(string $stored, string $target): bool
    {
        return str_contains($target, '://') ? $stored === $target : trim($stored, '/') === trim($target, '/');
    }

    /** Whether the site answers a path with one of its documents. */
    private function isAnsweredBy(Site $site, string $path): bool
    {
        try {
            $this->urlResolver->resolve($path, $site);

            return true;
        } catch (\RuntimeException) {
            return false;
        }
    }

    /**
     * The URL a redirect leads to: a path for the site's own host, absolute for any other.
     *
     * @param array<string,AssetInterface> $assets
     */
    private function targetOf(
        ParsedRedirect $redirect,
        NodeUriBuilder $uriBuilder,
        ContentRepositoryId $contentRepositoryId,
        DimensionSpacePoint $dimensionSpacePoint,
        array $assets,
        string $baseUri,
        ImportReport $report,
    ): ?string {
        $unresolved = static function (string $why) use ($redirect, $report): null {
            $report->warnings[] = sprintf('Line %d: the redirect from %s was not written: %s', $redirect->line, $redirect->from, $why);

            return null;
        };

        switch ($redirect->kind) {
            case ParsedRedirect::NODE:
                $options = Options::createEmpty();

                if ($redirect->format !== null) {
                    $options = $options->withCustomFormat($redirect->format);
                }

                try {
                    $uri = (string)$uriBuilder->uriFor(
                        NodeAddress::create($contentRepositoryId, WorkspaceName::forLive(), $dimensionSpacePoint, NodeAggregateId::fromString($redirect->target)),
                        $options
                    );
                } catch (\Exception $exception) {
                    return $unresolved(sprintf('the document %s has no URL in %s (%s).', $redirect->target, $dimensionSpacePoint->toJson(), $exception->getMessage()));
                }
                break;
            case ParsedRedirect::ASSET:
                $resource = isset($assets[$redirect->target]) ? $assets[$redirect->target]->getResource() : null;
                $uri = $resource === null ? false : $this->resourceManager->getPublicPersistentResourceUri($resource);

                if ($uri === false) {
                    return $unresolved(sprintf('the asset "%s" has no public URL.', $redirect->target));
                }
                break;
            default:
                $uri = $redirect->target;
        }

        // The site's own URLs as paths: the redirect applies to its host anyway, and a path keeps
        // working when the domain changes.
        return str_starts_with($uri, $baseUri) ? '/' . substr($uri, strlen($baseUri)) : $uri;
    }

    private static function requestHandlerFor(ServerRequestInterface $request): HttpRequestHandlerInterface
    {
        return new class ($request) implements HttpRequestHandlerInterface {
            public function __construct(private readonly ServerRequestInterface $request)
            {
            }

            public function getHttpRequest(): ServerRequestInterface
            {
                return $this->request;
            }

            public function handleRequest(): void
            {
            }

            public function canHandleRequest(): bool
            {
                return false;
            }

            public function getPriority(): int
            {
                return 0;
            }
        };
    }
}
