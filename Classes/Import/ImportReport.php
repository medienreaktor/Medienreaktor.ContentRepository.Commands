<?php

declare(strict_types=1);

namespace Medienreaktor\ContentRepository\Commands\Import;

/**
 * What an import did, for the closing summary.
 */
final class ImportReport
{
    public int $assetsImported = 0;
    public int $assetsReused = 0;
    public int $assetsReferenced = 0;
    public int $nodesRemoved = 0;
    public int $nodesCreated = 0;
    public int $pagesVisited = 0;
    public int $nodesReconciled = 0;
    /** Matched nodes whose properties already were what the file says. */
    public int $nodesUnchanged = 0;
    /** Content nodes that already were what the file describes and were left as they are. */
    public int $nodesKept = 0;
    public int $documentsCreated = 0;
    public int $documentsRemoved = 0;
    public int $variantsCreated = 0;
    public int $referencesSet = 0;
    public int $referencesUnchanged = 0;
    public int $sitesCreated = 0;
    public int $domainsAdded = 0;
    public int $nodesHidden = 0;
    public int $nodesShown = 0;
    public int $redirectsAdded = 0;
    public int $redirectsUpdated = 0;
    public int $redirectsUnchanged = 0;
    public int $redirectsSkipped = 0;

    /**
     * Things the file asked for that were skipped rather than done.
     *
     * A warning is for what the format cannot express yet, not for what the author got wrong: a
     * misspelled property is an error, because it is a typo and the import should stop. Reaching a
     * limit of the importer should not stop the other 47 nodes from being seeded, but it must not
     * pass in silence either.
     *
     * @var array<int,string>
     */
    public array $warnings = [];
}
