<?php

declare(strict_types=1);

namespace Medienreaktor\ContentRepository\Commands\Import;

use Medienreaktor\ContentRepository\Commands\Xml\ParsedSite;
use Medienreaktor\ContentRepository\Commands\Xml\SiteDomain;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Persistence\PersistenceManagerInterface;
use Neos\Neos\Domain\Model\Domain;
use Neos\Neos\Domain\Model\Site;
use Neos\Neos\Domain\Repository\DomainRepository;
use Neos\Neos\Domain\Repository\SiteRepository;
use Neos\Neos\Domain\Service\SiteService;

/**
 * Finds the site a manifest describes, and creates it if the manifest says how.
 *
 * A site with a domain is found by that domain first, then by its node name — and gets the domain
 * if it lacks it — and is created otherwise. So the same file sets a site up on a fresh server and
 * finds it again on the next import; moving the file to another server means changing the domain.
 */
#[Flow\Scope('singleton')]
final class SiteResolver
{
    public function __construct(
        private readonly SiteRepository $siteRepository,
        private readonly DomainRepository $domainRepository,
        private readonly SiteService $siteService,
        private readonly PersistenceManagerInterface $persistenceManager,
    ) {
    }

    /**
     * @param \Closure(string):void $onMessage
     * @return Site|null null only on a dry run that would create the site, or for a site without a
     *   domain that does not exist (the pages then fail to resolve, as they always have)
     */
    public function resolve(ParsedSite $parsed, bool $dryRun, \Closure $onMessage, ImportReport $report): ?Site
    {
        $byName = $this->siteRepository->findOneByNodeName($parsed->siteNodeName);

        if ($parsed->domain === null) {
            return $byName;
        }

        $domain = $this->findDomain($parsed->domain->host);

        if ($domain !== null) {
            $site = $domain->getSite();

            if ($site->getNodeName()->value !== $parsed->siteNodeName) {
                throw new \RuntimeException(
                    sprintf('Line %d: the domain %s belongs to the site "%s", not to "%s" as the file says.', $parsed->line, $parsed->domain->host, $site->getNodeName()->value, $parsed->siteNodeName),
                    1796500010
                );
            }

            return $site;
        }

        if ($byName !== null) {
            $onMessage(sprintf('Site "%s": %s domain %s', $parsed->siteNodeName, $dryRun ? 'would add the' : 'adding the', $parsed->domain));

            if (!$dryRun) {
                $this->addDomain($byName, $parsed->domain);
                $report->domainsAdded++;
            }

            return $byName;
        }

        if ($parsed->nodeTypeName === null || $parsed->packageKey === null) {
            throw new \RuntimeException(
                sprintf('Line %d: there is no site "%s" and no site with the domain %s. To have it created, give the <site> a "nodeType" and a "package".', $parsed->line, $parsed->siteNodeName, $parsed->domain->host),
                1796500011
            );
        }

        $onMessage(sprintf('Site "%s": %s, %s, with the domain %s', $parsed->siteNodeName, $dryRun ? 'would be created' : 'creating', $parsed->nodeTypeName, $parsed->domain));

        if ($dryRun) {
            return null;
        }

        $site = $this->siteService->createSite($parsed->packageKey, $parsed->title ?? $parsed->siteNodeName, $parsed->nodeTypeName, $parsed->siteNodeName);
        $this->addDomain($site, $parsed->domain);
        $report->sitesCreated++;
        $report->domainsAdded++;

        return $site;
    }

    /**
     * The domain with exactly this host. DomainRepository::findOneByHost() also matches a domain
     * that is only a suffix of the host, which here would mean finding the wrong site.
     */
    public function findDomain(string $host): ?Domain
    {
        foreach ($this->domainRepository->findByHost($host) as $domain) {
            if (strcasecmp($domain->getHostname(), $host) === 0) {
                return $domain;
            }
        }

        return null;
    }

    private function addDomain(Site $site, SiteDomain $siteDomain): void
    {
        $domain = new Domain();
        $domain->setHostname($siteDomain->host);
        $domain->setScheme($siteDomain->scheme);
        $domain->setPort($siteDomain->port);
        $domain->setSite($site);
        $this->domainRepository->add($domain);

        if ($site->getPrimaryDomain(false) === null) {
            $site->setPrimaryDomain($domain);
            $this->siteRepository->update($site);
        }

        // The site and its domain are looked up by query further on, which reads the database.
        $this->persistenceManager->persistAll();
    }
}
