<?php

declare(strict_types=1);

namespace Medienreaktor\ContentRepository\Commands\Import;

use Medienreaktor\ContentRepository\Commands\Input\PropertyStringConverter;
use Medienreaktor\ContentRepository\Commands\Media\AssetImporter;
use Medienreaktor\ContentRepository\Commands\Xml\PageNode;
use Medienreaktor\ContentRepository\Commands\Xml\PagePath;
use Medienreaktor\ContentRepository\Commands\Xml\ParsedAsset;
use Medienreaktor\ContentRepository\Commands\Xml\ParsedExistingAsset;
use Medienreaktor\ContentRepository\Commands\Xml\ParsedManifest;
use Medienreaktor\ContentRepository\Commands\Xml\ParsedNode;
use Medienreaktor\ContentRepository\Commands\Xml\ParsedPage;
use Medienreaktor\ContentRepository\Commands\Xml\ParsedSite;
use Neos\ContentRepository\Core\ContentRepository;
use Neos\ContentRepository\Core\DimensionSpace\DimensionSpacePoint;
use Neos\ContentRepository\Core\DimensionSpace\OriginDimensionSpacePoint;
use Neos\ContentRepository\Core\Feature\NodeCreation\Command\CreateNodeAggregateWithNode;
use Neos\ContentRepository\Core\Feature\NodeModification\Command\SetNodeProperties;
use Neos\ContentRepository\Core\Feature\NodeModification\Dto\PropertyValuesToWrite;
use Neos\ContentRepository\Core\Feature\NodeReferencing\Command\SetNodeReferences;
use Neos\ContentRepository\Core\Feature\NodeReferencing\Dto\NodeReferencesForName;
use Neos\ContentRepository\Core\Feature\NodeReferencing\Dto\NodeReferencesToWrite;
use Neos\ContentRepository\Core\Feature\NodeVariation\Command\CreateNodeVariant;
use Neos\ContentRepository\Core\Feature\NodeRemoval\Command\RemoveNodeAggregate;
use Neos\ContentRepository\Core\Feature\SubtreeTagging\Command\TagSubtree;
use Neos\ContentRepository\Core\Feature\SubtreeTagging\Command\UntagSubtree;
use Neos\ContentRepository\Core\Feature\SubtreeTagging\Dto\SubtreeTag;
use Neos\ContentRepository\Core\NodeType\NodeType;
use Neos\ContentRepository\Core\NodeType\NodeTypeName;
use Neos\ContentRepository\Core\NodeType\TetheredNodeTypeDefinition;
use Neos\ContentRepository\Core\Projection\ContentGraph\AbsoluteNodePath;
use Neos\ContentRepository\Core\Projection\ContentGraph\ContentSubgraphInterface;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindChildNodesFilter;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindReferencesFilter;
use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\ContentRepository\Core\Projection\ContentGraph\VisibilityConstraints;
use Neos\ContentRepository\Core\SharedModel\ContentRepository\ContentRepositoryId;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateIds;
use Neos\ContentRepository\Core\SharedModel\Node\NodeName;
use Neos\ContentRepository\Core\SharedModel\Node\NodeVariantSelectionStrategy;
use Neos\ContentRepository\Core\SharedModel\Node\ReferenceName;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\ContentRepositoryRegistry\ContentRepositoryRegistry;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Configuration\ConfigurationManager;
use Neos\Flow\Persistence\PersistenceManagerInterface;
use Neos\Media\Domain\Model\AssetInterface;
use Neos\Neos\Domain\Model\Site;

/**
 * Makes the content tree a {@see ParsedManifest} describes exist.
 *
 * The site itself is found or created first ({@see SiteResolver}), and references written as URLs
 * are resolved like requested URLs ({@see UrlResolver}).
 *
 * The file is the desired state, so the importer's job is to make the graph match it. What that
 * means differs by level, and the level says which without the file having to:
 *
 * - **A document addressed by a page path is matched, never created.** In Neos 9 the site node is
 *   itself a document — the homepage — and `site:create` made it. Recreating it would take the site
 *   with it.
 * - **A document inside a document is found by its crm:id, and created if it is not there.** Its
 *   id is what other content links to, so it has to survive a rebuild. A document the file does not
 *   mention is left alone: pages are where editors work, and a file that removed what it did not
 *   know about would take their pages with it.
 * - **Content ends up as the file describes it, and only what differs is written.** The children
 *   of every container the file describes are compared with the file position by position: a node
 *   that already is what the file says -- same type, same crm:id if it has one, same properties,
 *   hidden or not -- stays as it is, and one that differs is replaced where it stands. When the
 *   number of children differs, the container is rebuilt: removed and written again in document
 *   order, because a seed that appended would double its content on the second run and one that
 *   merged would need identity the file does not carry. Editor changes under a seeded collection
 *   are therefore lost on import, which is the trade a seed makes; an import of an unchanged file
 *   writes nothing, so that a re-run does not touch every page it describes.
 * - **The file speaks for its dimension and what inherits from it.** A document it reaches only
 *   through fallback gets a variant of its own first, so that its properties are written there and
 *   not into the dimension it falls back to. Content is removed for the file's dimension space point
 *   and its specializations, never for a peer or a generalization. So a general manifest followed by
 *   a special one (German, then English as German's specialization) leaves both intact.
 * - **crm:hidden is part of what the file says.** A node marked hidden is disabled for the file's
 *   dimension space point and its specializations, as the Neos UI's "hide" does; a matched node
 *   the file does not mark is shown again.
 * - **Redirects come after everything else** ({@see RedirectWriter}), because their targets are
 *   the URLs of what the import just wrote.
 * - **References are set last**, once every node the file creates exists, so a node may point at
 *   one written further down.
 *
 * **Where content goes is derived from the node type, never hardcoded.** `main` is not a Neos fact:
 * core declares no tethered node by that name, and each site package repeats the convention for
 * itself. So for a node whose children are content:
 *
 * 1. the node type *is* a content collection — children go directly into it;
 * 2. it has exactly one tethered content collection — children go there;
 * 3. it has several — the file has to say which, with crm:name;
 * 4. it has none — children go directly into it.
 *
 * That covers `main` on every document type without naming it, `content` on a hero, and the columns
 * element whose two collections make a guess a coin toss.
 */
#[Flow\Scope('singleton')]
final class XmlManifestImporter
{
    /**
     * The node type every content collection is one of, and the root the site nodes sit under.
     *
     * Written out rather than taken from Neos.Neos' NodeTypeNameFactory, which would make this
     * package depend on the whole of Neos.Neos for two strings it can spell.
     */
    private const string CONTENT_COLLECTION_NODE_TYPE = 'Neos.Neos:ContentCollection';
    private const string SITES_NODE_TYPE = 'Neos.Neos:Sites';
    private const string DOCUMENT_NODE_TYPE = 'Neos.Neos:Document';

    /**
     * The crm:reference blocks of the nodes written so far, applied once the whole tree exists.
     *
     * @var list<array{nodeAggregateId:NodeAggregateId,parsed:ParsedNode,matched:bool}>
     */
    private array $pendingReferences = [];

    /** The site being imported into, which a reference written as a relative URL points into. */
    private ?Site $currentSite = null;

    private ?PropertyValueComparison $comparison = null;

    public function __construct(
        private readonly ContentRepositoryRegistry $contentRepositoryRegistry,
        private readonly AssetImporter $assetImporter,
        private readonly PropertyStringConverter $propertyStringConverter,
        private readonly SiteResolver $siteResolver,
        private readonly UrlResolver $urlResolver,
        private readonly RedirectWriter $redirectWriter,
        private readonly PersistenceManagerInterface $persistenceManager,
        private readonly ConfigurationManager $configurationManager,
    ) {
    }

    /**
     * The properties of a node type that other code computes (setting import.derivedProperties),
     * including those configured for the types it inherits from.
     *
     * @return array<string,true>
     */
    private function derivedPropertiesOf(NodeType $nodeType): array
    {
        $configured = $this->configurationManager->getConfiguration(
            ConfigurationManager::CONFIGURATION_TYPE_SETTINGS,
            'Medienreaktor.ContentRepository.Commands.import.derivedProperties'
        );
        $derived = [];

        foreach (is_array($configured) ? $configured : [] as $nodeTypeName => $propertyNames) {
            if (!is_array($propertyNames) || !$nodeType->isOfType((string)$nodeTypeName)) {
                continue;
            }

            foreach ($propertyNames as $propertyName) {
                $derived[(string)$propertyName] = true;
            }
        }

        return $derived;
    }

    private function comparison(): PropertyValueComparison
    {
        return $this->comparison ??= new PropertyValueComparison(
            function (object $object): ?string {
                try {
                    $identifier = $this->persistenceManager->getIdentifierByObject($object);
                } catch (\Throwable) {
                    return null;
                }

                return is_string($identifier) && $identifier !== '' ? $identifier : null;
            }
        );
    }

    /**
     * @param \Closure(string):void $onMessage Called with each progress line
     * @throws \RuntimeException with a message naming the line in the file that caused it
     */
    public function import(
        ParsedManifest $manifest,
        string $workspaceName,
        string $baseDirectory,
        \Closure $onMessage,
        bool $dryRun = false,
    ): ImportReport {
        $report = new ImportReport();
        $this->pendingReferences = [];

        // Assets first, and independently of any site: the media library is global, and a manifest
        // is allowed to seed it and nothing else.
        $assets = $this->importAssets($manifest->assets, $baseDirectory, $onMessage, $report, $dryRun, $manifest->assetCollection);
        $declaredAssetIds = [];

        foreach ($manifest->assets as $asset) {
            $declaredAssetIds[$asset->id] = $asset->line;
        }

        $site = $manifest->site;

        if ($site === null) {
            return $report;
        }

        $this->currentSite = $this->siteResolver->resolve($site, $dryRun, $onMessage, $report);

        if ($this->currentSite === null && $site->domain !== null) {
            // Only a dry run gets here: the site would be created, and its pages cannot be looked
            // up before it is.
            $onMessage('The pages are checked once the site exists.');

            return $report;
        }

        $contentRepository = $this->contentRepositoryRegistry->get(ContentRepositoryId::fromString($site->contentRepositoryId));
        $workspace = WorkspaceName::fromString($workspaceName);
        $dimensionSpacePoint = DimensionSpacePoint::fromArray($site->dimensionSpacePoint);
        $origin = OriginDimensionSpacePoint::fromDimensionSpacePoint($dimensionSpacePoint);

        $subgraph = $contentRepository->getContentGraph($workspace)->getSubgraph(
            $dimensionSpacePoint,
            // createEmpty() rather than the default: a soft-removed node still occupies the
            // collection, and a rebuild that cannot see it leaves it behind.
            VisibilityConstraints::createEmpty()
        );

        foreach ($site->pages as $page) {
            $document = $this->resolveDocument($site, $page, $subgraph);
            $report->pagesVisited++;

            $onMessage(sprintf('Page %s: %s', $page->address->describe(), $document->nodeTypeName->value));

            if ($dryRun) {
                $documentNodeType = self::requireNodeType($contentRepository, $document->nodeTypeName, $page->document->line);

                $this->propertyValuesOf($page->document, $documentNodeType, $assets, $declaredAssetIds, true, $report);
                self::validateReferenceNames($page->document, $documentNodeType);
                $this->validateChildren($page->document, $documentNodeType, $contentRepository, $declaredAssetIds, $report);

                continue;
            }

            $document = $this->occupy($document, $contentRepository, $subgraph, $workspace, $origin, $page->document->line, $report);
            $this->reconcileProperties($page->document, $document, $contentRepository, $workspace, $assets, $declaredAssetIds, $report);
            $this->reconcileHidden($page->document, $document, $contentRepository, $workspace, $dimensionSpacePoint, $report);
            $this->pendingReferences[] = ['nodeAggregateId' => $document->aggregateId, 'parsed' => $page->document, 'matched' => true];

            $this->importChildren(
                $page->document,
                $document,
                $contentRepository,
                $subgraph,
                $workspace,
                $origin,
                $dimensionSpacePoint,
                $assets,
                $declaredAssetIds,
                $onMessage,
                $report,
            );
        }

        if (!$dryRun) {
            $this->applyReferences($contentRepository, $workspace, $origin, $report);
        }

        $this->redirectWriter->write(
            $site->redirects,
            $this->currentSite,
            $contentRepository->id,
            $dimensionSpacePoint,
            $workspace,
            $assets,
            $declaredAssetIds,
            $onMessage,
            $report,
            $dryRun,
        );

        return $report;
    }

    /**
     * @param array<int,ParsedAsset|ParsedExistingAsset> $declared
     * @return array<string,AssetInterface>
     */
    private function importAssets(array $declared, string $baseDirectory, \Closure $onMessage, ImportReport $report, bool $dryRun, ?string $collection = null): array
    {
        $assets = [];
        // The ones this file imports (or would have, had they not been there): an asset it only
        // names by identifier belongs to whoever put it in the media library.
        $imported = [];

        foreach ($declared as $asset) {
            if ($asset instanceof ParsedExistingAsset) {
                // Looked up on a dry run too: it only reads, and an identifier that names nothing
                // is exactly what a proofread is for.
                $assets[$asset->id] = $this->findExistingAsset($asset);
                $report->assetsReferenced++;

                continue;
            }

            if ($dryRun) {
                // Nothing is imported, but a manifest pointing at a file that is not there is worth
                // knowing about now rather than halfway through a real run. A URL is left alone —
                // checking it would mean fetching it, which a dry run should not do.
                if (!str_contains($asset->href, '://')) {
                    $file = str_starts_with($asset->href, '/') ? $asset->href : rtrim($baseDirectory, '/') . '/' . $asset->href;

                    if (!is_file($file) || !is_readable($file)) {
                        throw new \RuntimeException(
                            sprintf('Line %d: the asset "%s" points at "%s", which does not exist or cannot be read.', $asset->line, $asset->id, $file),
                            1787097670
                        );
                    }
                }

                continue;
            }

            try {
                $result = $this->assetImporter->import($asset->href, $asset->title, $baseDirectory, $asset->caption);
            } catch (\Exception $exception) {
                throw new \RuntimeException(
                    sprintf('Line %d: the asset "%s" could not be imported: %s', $asset->line, $asset->id, $exception->getMessage()),
                    1787097671,
                    $exception
                );
            }

            $assets[$asset->id] = $result['asset'];
            $imported[] = $result['asset'];
            $result['reused'] ? $report->assetsReused++ : $report->assetsImported++;
        }

        if (!$dryRun && $collection !== null && $imported !== []) {
            $added = $this->assetImporter->collect($imported, $collection);
            $onMessage(sprintf('Asset collection "%s": %d added.', $collection, $added));
        }

        if (!$dryRun && $declared !== []) {
            // The nodes referencing these assets are written in this same process, but the
            // Content Repository serializes a reference by identifier and the object has to be
            // findable under it.
            $this->assetImporter->persist();
            $onMessage(sprintf('Assets: %d imported, %d reused, %d referenced.', $report->assetsImported, $report->assetsReused, $report->assetsReferenced));
        }

        return $assets;
    }

    private function findExistingAsset(ParsedExistingAsset $asset): AssetInterface
    {
        $existing = $this->assetImporter->find($asset->identifier);

        if ($existing === null) {
            throw new \RuntimeException(
                sprintf('Line %d: the asset "%s" names the identifier %s, and the media library holds no asset under it.', $asset->line, $asset->id, $asset->identifier),
                1787097692
            );
        }

        return $existing;
    }

    /**
     * The document a page names, which has to be there already.
     */
    private function resolveDocument(ParsedSite $site, ParsedPage $page, ContentSubgraphInterface $subgraph): Node
    {
        $document = match (true) {
            $page->address instanceof PagePath => $this->findByPath($site, $page->address, $page->line, $subgraph),
            $page->address instanceof PageNode => $this->findById($page->address, $page->line, $subgraph),
        };

        // The file names the document's node type, so a file written for a different page — or a
        // site created with another type than the file assumes — is caught before anything is
        // removed, rather than after.
        if ($document->nodeTypeName->value !== $page->document->nodeTypeName) {
            throw new \RuntimeException(
                sprintf('Line %d: the document at %s is a %s, but the file describes a %s.', $page->document->line, $page->address->describe(), $document->nodeTypeName->value, $page->document->nodeTypeName),
                1787097673
            );
        }

        return $document;
    }

    private function findByPath(ParsedSite $site, PagePath $address, int $line, ContentSubgraphInterface $subgraph): Node
    {
        $path = self::absolutePathOf($site->siteNodeName, $address->value);
        $document = $subgraph->findNodeByAbsolutePath(AbsoluteNodePath::fromString($path));

        if ($document === null) {
            throw new \RuntimeException(
                sprintf('Line %d: no document exists at "%s" (%s in workspace %s). A seed fills a page in; it does not create one.', $line, $address->value, $path, $subgraph->getWorkspaceName()->value),
                1787097672
            );
        }

        return $document;
    }

    /**
     * Not checked against the site the file names: a node aggregate id is unique across the whole
     * content repository, so it cannot land on a same-named page of another site the way a path can.
     */
    private function findById(PageNode $address, int $line, ContentSubgraphInterface $subgraph): Node
    {
        try {
            $nodeAggregateId = NodeAggregateId::fromString($address->nodeAggregateId);
        } catch (\InvalidArgumentException $exception) {
            throw new \RuntimeException(
                sprintf('Line %d: "%s" is not a node aggregate id.', $line, $address->nodeAggregateId),
                1787097693,
                $exception
            );
        }

        $document = $subgraph->findNodeById($nodeAggregateId);

        if ($document === null) {
            throw new \RuntimeException(
                sprintf('Line %d: no node %s exists (in workspace %s). A seed fills a page in; it does not create one.', $line, $address->nodeAggregateId, $subgraph->getWorkspaceName()->value),
                1787097694
            );
        }

        return $document;
    }

    /**
     * Writes the children of one parsed node under the node that stands for it.
     *
     * @param array<string,AssetInterface> $assets
     * @param array<string,int> $declaredAssetIds
     */
    private function importChildren(
        ParsedNode $parsed,
        Node $node,
        ContentRepository $contentRepository,
        ContentSubgraphInterface $subgraph,
        WorkspaceName $workspace,
        OriginDimensionSpacePoint $origin,
        DimensionSpacePoint $dimensionSpacePoint,
        array $assets,
        array $declaredAssetIds,
        \Closure $onMessage,
        ImportReport $report,
    ): void {
        $nodeType = self::requireNodeType($contentRepository, $node->nodeTypeName, $parsed->line);

        [$tethered, $content] = self::partitionChildren($parsed->children);
        [$documents, $content] = self::partitionDocuments($content, $contentRepository);

        // Which content collections the file spoke about. Whatever is left over is emptied below:
        // the file is the whole truth about this node, so a collection it says nothing about holds
        // nothing, and an import onto a populated instance ends up where a fresh one does.
        $addressed = [];

        foreach ($tethered as $child) {
            $definition = self::tetheredDefinitionFor($child, $nodeType, $node->nodeTypeName->value);
            $target = $this->requireChildByName($node, $definition->name, $subgraph, $child->line);
            $target = $this->occupy($target, $contentRepository, $subgraph, $workspace, $origin, $child->line, $report);
            $addressed[$definition->name->value] = true;

            $this->reconcileProperties($child, $target, $contentRepository, $workspace, $assets, $declaredAssetIds, $report);
            $this->pendingReferences[] = ['nodeAggregateId' => $target->aggregateId, 'parsed' => $child, 'matched' => true];
            $this->importChildren($child, $target, $contentRepository, $subgraph, $workspace, $origin, $dimensionSpacePoint, $assets, $declaredAssetIds, $onMessage, $report);
        }

        if ($content !== []) {
            $collection = $this->contentCollectionOf($parsed, $nodeType, $contentRepository);
            $container = $collection === null ? $node : $this->requireChildByName($node, $collection->name, $subgraph, $parsed->line);

            if ($collection !== null) {
                $addressed[$collection->name->value] = true;
            }

            $this->upsertContent($content, $container, $contentRepository, $subgraph, $workspace, $origin, $dimensionSpacePoint, $assets, $declaredAssetIds, $onMessage, $report);
        } elseif ($nodeType->isOfType(self::CONTENT_COLLECTION_NODE_TYPE)) {
            // The node is a collection and the file gives it nothing, so it holds nothing.
            $this->removeChildrenOf($node, $subgraph, $contentRepository, $workspace, $dimensionSpacePoint, $report);
        }

        // Pruned first: a document that goes may hold the URL path one of the listed ones is to get.
        if ($parsed->prune) {
            $this->pruneDocuments($parsed, $documents, $node, $nodeType, $subgraph, $contentRepository, $workspace, $dimensionSpacePoint, $onMessage, $report);
        }

        foreach ($documents as $child) {
            $this->importDocument($child, $node, $contentRepository, $subgraph, $workspace, $origin, $dimensionSpacePoint, $assets, $declaredAssetIds, $onMessage, $report);
        }

        // contentCollectionOf() is deliberately not consulted here: it refuses to choose between
        // several collections, and emptying does not have to choose -- every one of them that the
        // file left unmentioned is cleared.
        foreach ($nodeType->tetheredNodeTypeDefinitions as $definition) {
            if (isset($addressed[$definition->name->value])) {
                continue;
            }

            $tetheredNodeType = $contentRepository->getNodeTypeManager()->getNodeType($definition->nodeTypeName);

            if ($tetheredNodeType?->isOfType(self::CONTENT_COLLECTION_NODE_TYPE) !== true) {
                continue;
            }

            $this->removeChildrenOf(
                $this->requireChildByName($node, $definition->name, $subgraph, $parsed->line),
                $subgraph,
                $contentRepository,
                $workspace,
                $dimensionSpacePoint,
                $report
            );
        }
    }

    /**
     * Makes the content children of a container what the file lists, writing only what differs.
     *
     * Compared by position, because content carries no identity the file could match it by but its
     * place (and a crm:id, where it has one). A child that already is what the file says is kept
     * and its own children are compared in turn; one that differs is replaced where it stands. When
     * children were added or taken out, the ones before and after the change that are as described
     * stay, and everything between is written again: telling an insertion from a change in there
     * would be guesswork. A crm:id that moved to another position has the container rebuilt.
     *
     * @param array<int,ParsedNode> $content
     * @param array<string,AssetInterface> $assets
     * @param array<string,int> $declaredAssetIds
     */
    private function upsertContent(
        array $content,
        Node $container,
        ContentRepository $contentRepository,
        ContentSubgraphInterface $subgraph,
        WorkspaceName $workspace,
        OriginDimensionSpacePoint $origin,
        DimensionSpacePoint $dimensionSpacePoint,
        array $assets,
        array $declaredAssetIds,
        \Closure $onMessage,
        ImportReport $report,
    ): void {
        $existing = [];

        foreach ($subgraph->findChildNodes($container->aggregateId, FindChildNodesFilter::create()) as $child) {
            if (!$child->classification->isTethered()) {
                $existing[] = $child;
            }
        }

        $content = array_values($content);
        $keep = function (ParsedNode $child, Node $node) use ($contentRepository, $subgraph, $workspace, $origin, $dimensionSpacePoint, $assets, $declaredAssetIds, $onMessage, $report): void {
            $report->nodesKept++;
            $this->reconcileHidden($child, $node, $contentRepository, $workspace, $dimensionSpacePoint, $report);
            $this->pendingReferences[] = ['nodeAggregateId' => $node->aggregateId, 'parsed' => $child, 'matched' => true];
            $this->importChildren($child, $node, $contentRepository, $subgraph, $workspace, $origin, $dimensionSpacePoint, $assets, $declaredAssetIds, $onMessage, $report);
        };

        if (self::idsMoved($content, $existing)) {
            $this->removeChildrenOf($container, $subgraph, $contentRepository, $workspace, $dimensionSpacePoint, $report);

            foreach ($content as $child) {
                $this->create($child, $container, $contentRepository, $subgraph, $workspace, $origin, $dimensionSpacePoint, $assets, $declaredAssetIds, $onMessage, $report);
            }

            return;
        }

        if (count($existing) === count($content)) {
            foreach ($content as $position => $child) {
                $node = $existing[$position];

                if ($this->isAsDescribed($child, $node, $contentRepository, $origin, $assets, $declaredAssetIds, $report)) {
                    $keep($child, $node);

                    continue;
                }

                // Removed first, so that a crm:id it holds is free for its replacement, which goes
                // in before the next child -- not yet touched, so still where it was.
                $this->removeNode($node, $contentRepository, $workspace, $dimensionSpacePoint, $report);
                $this->create($child, $container, $contentRepository, $subgraph, $workspace, $origin, $dimensionSpacePoint, $assets, $declaredAssetIds, $onMessage, $report, ($existing[$position + 1] ?? null)?->aggregateId);
            }

            return;
        }

        // Something was added or taken out. The children before and after it that are as the file
        // describes stay; what lies between is written again.
        $shorter = min(count($existing), count($content));
        $prefix = 0;

        while ($prefix < $shorter && $this->isAsDescribed($content[$prefix], $existing[$prefix], $contentRepository, $origin, $assets, $declaredAssetIds, $report)) {
            $prefix++;
        }

        $suffix = 0;

        while (
            $suffix < $shorter - $prefix
            && $this->isAsDescribed($content[count($content) - 1 - $suffix], $existing[count($existing) - 1 - $suffix], $contentRepository, $origin, $assets, $declaredAssetIds, $report)
        ) {
            $suffix++;
        }

        for ($position = 0; $position < $prefix; $position++) {
            $keep($content[$position], $existing[$position]);
        }

        for ($position = $prefix; $position < count($existing) - $suffix; $position++) {
            $this->removeNode($existing[$position], $contentRepository, $workspace, $dimensionSpacePoint, $report);
        }

        $before = ($existing[count($existing) - $suffix] ?? null)?->aggregateId;

        for ($position = $prefix; $position < count($content) - $suffix; $position++) {
            $this->create($content[$position], $container, $contentRepository, $subgraph, $workspace, $origin, $dimensionSpacePoint, $assets, $declaredAssetIds, $onMessage, $report, $before);
        }

        for ($offset = 0; $offset < $suffix; $offset++) {
            $keep($content[count($content) - $suffix + $offset], $existing[count($existing) - $suffix + $offset]);
        }
    }

    /**
     * Whether a crm:id the file gives is held by a child at another position: replacing in place
     * would then create a node under an id that is still taken.
     *
     * @param array<int,ParsedNode> $content
     * @param array<int,Node> $existing
     */
    private static function idsMoved(array $content, array $existing): bool
    {
        $positions = [];

        foreach ($existing as $position => $node) {
            $positions[$node->aggregateId->value] = $position;
        }

        foreach ($content as $position => $child) {
            if ($child->nodeAggregateId !== null && ($positions[$child->nodeAggregateId] ?? $position) !== $position) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a content node already is what the file describes, as far as the node itself goes:
     * its node type, its crm:id if the file gives one, the dimension it originates in, and every
     * property -- the file's values over the node type's defaults, as creating
     * it would set them. References are not part of it; they are brought to the file's for every
     * node written once the tree exists, and whether it is hidden is set on the node that is kept.
     *
     * @param array<string,AssetInterface> $assets
     * @param array<string,int> $declaredAssetIds
     */
    private function isAsDescribed(
        ParsedNode $parsed,
        Node $node,
        ContentRepository $contentRepository,
        OriginDimensionSpacePoint $origin,
        array $assets,
        array $declaredAssetIds,
        ImportReport $report,
    ): bool {
        if ($node->nodeTypeName->value !== $parsed->nodeTypeName || !$node->originDimensionSpacePoint->equals($origin)) {
            return false;
        }

        $nodeAggregateId = self::nodeAggregateIdOf($parsed);

        if ($nodeAggregateId !== null && !$nodeAggregateId->equals($node->aggregateId)) {
            return false;
        }

        // Its own tags only: one inherited from a hidden ancestor is the ancestor's. Hiding is
        // reconciled on the kept node; any other tag it carries itself, a soft removal say, is not
        // something a created node would have.
        if ($node->tags->withoutInherited()->without(SubtreeTag::disabled())->count() > 0) {
            return false;
        }

        $nodeType = self::requireNodeType($contentRepository, $node->nodeTypeName, $parsed->line);
        $expected = array_merge(
            $nodeType->getDefaultValuesForProperties(),
            $this->propertyValuesOf($parsed, $nodeType, $assets, $declaredAssetIds, false, $report),
        );
        $actual = iterator_to_array($node->properties);
        $derived = $this->derivedPropertiesOf($nodeType);

        foreach (array_keys($expected + $actual) as $propertyName) {
            if (isset($derived[$propertyName])) {
                continue;
            }

            if (!$this->comparison()->equals($actual[$propertyName] ?? null, $expected[$propertyName] ?? null)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Creates one node and, recursively, everything beneath it.
     *
     * @param array<string,AssetInterface> $assets
     * @param array<string,int> $declaredAssetIds
     * @param NodeAggregateId|null $succeedingSibling the child it goes in before, null for last
     */
    private function create(
        ParsedNode $parsed,
        Node $parent,
        ContentRepository $contentRepository,
        ContentSubgraphInterface $subgraph,
        WorkspaceName $workspace,
        OriginDimensionSpacePoint $origin,
        DimensionSpacePoint $dimensionSpacePoint,
        array $assets,
        array $declaredAssetIds,
        \Closure $onMessage,
        ImportReport $report,
        ?NodeAggregateId $succeedingSibling = null,
    ): void {
        $nodeTypeName = NodeTypeName::fromString($parsed->nodeTypeName);
        $nodeType = self::requireNodeType($contentRepository, $nodeTypeName, $parsed->line);
        $propertyValues = PropertyValuesToWrite::fromArray($this->propertyValuesOf($parsed, $nodeType, $assets, $declaredAssetIds, false, $report));
        // Content is rebuilt, so a crm:id here is free again by the time it is created: the node
        // that held it last time was removed with its container's children.
        $nodeAggregateId = self::nodeAggregateIdOf($parsed) ?? NodeAggregateId::create();

        try {
            $contentRepository->handle(CreateNodeAggregateWithNode::create(
                workspaceName: $workspace,
                nodeAggregateId: $nodeAggregateId,
                nodeTypeName: $nodeTypeName,
                originDimensionSpacePoint: $origin,
                parentNodeAggregateId: $parent->aggregateId,
                succeedingSiblingNodeAggregateId: $succeedingSibling,
                initialPropertyValues: $propertyValues,
            ));
        } catch (\Exception $exception) {
            // The Content Repository is the authority on whether a node may sit where the file puts
            // it, and its message says why. What it cannot know is where in the file that was.
            throw new \RuntimeException(
                sprintf('Line %d: <%s> could not be created under %s: %s', $parsed->line, $parsed->nodeTypeName, $parent->nodeTypeName->value, $exception->getMessage()),
                1787097674,
                $exception
            );
        }

        $report->nodesCreated++;
        $this->pendingReferences[] = ['nodeAggregateId' => $nodeAggregateId, 'parsed' => $parsed, 'matched' => false];

        // The subgraph is a read model over the graph as it was, so the node just written has to be
        // read back before anything can be hung off it.
        $node = $subgraph->findNodeById($nodeAggregateId);

        if ($node === null) {
            throw new \RuntimeException(
                sprintf('Line %d: <%s> was created as %s but cannot be read back.', $parsed->line, $parsed->nodeTypeName, $nodeAggregateId->value),
                1787097675
            );
        }

        $this->reconcileHidden($parsed, $node, $contentRepository, $workspace, $dimensionSpacePoint, $report);
        $this->importChildren($parsed, $node, $contentRepository, $subgraph, $workspace, $origin, $dimensionSpacePoint, $assets, $declaredAssetIds, $onMessage, $report);
    }

    /**
     * Checks one parsed node and everything beneath it without writing anything.
     *
     * This walks the whole tree, because everything it checks — that a node type exists, that a
     * property is declared and its value fits, that an asset reference is declared, that it is clear
     * which collection children belong in — follows from the node types rather than from any node
     * existing. Only the tethered *lookup* needs a real node, and a node type says what the tethered
     * node's type is, which is all the level below needs.
     *
     * What it cannot check is the Content Repository's own constraints: whether this node type may
     * sit under that one is answered by handling the command, and there is no command here. So a
     * clean dry run means the file reads, not that the import will succeed.
     *
     * @param array<string,int> $declaredAssetIds
     */
    private function validateChildren(
        ParsedNode $parsed,
        NodeType $nodeType,
        ContentRepository $contentRepository,
        array $declaredAssetIds,
        ImportReport $report,
    ): void {
        if ($parsed->children === []) {
            return;
        }

        [$tethered, $content] = self::partitionChildren($parsed->children);
        [$documents, $content] = self::partitionDocuments($content, $contentRepository);

        foreach ($tethered as $child) {
            $definition = self::tetheredDefinitionFor($child, $nodeType, $nodeType->name->value);
            $tetheredNodeType = self::requireNodeType($contentRepository, $definition->nodeTypeName, $child->line);

            self::validateReferenceNames($child, $tetheredNodeType);
            $this->validateChildren($child, $tetheredNodeType, $contentRepository, $declaredAssetIds, $report);
        }

        foreach ($documents as $child) {
            self::requireDocumentId($child);
            $childNodeType = self::requireNodeType($contentRepository, NodeTypeName::fromString($child->nodeTypeName), $child->line);

            $this->propertyValuesOf($child, $childNodeType, [], $declaredAssetIds, true, $report);
            self::validateReferenceNames($child, $childNodeType);
            $this->validateChildren($child, $childNodeType, $contentRepository, $declaredAssetIds, $report);
        }

        if ($content === []) {
            return;
        }

        // Resolved for its own sake: this is where the "which collection" question is answered, and
        // an ambiguous node type has to fail in a dry run rather than only in a real one.
        $this->contentCollectionOf($parsed, $nodeType, $contentRepository);

        foreach ($content as $child) {
            $childNodeType = self::requireNodeType($contentRepository, NodeTypeName::fromString($child->nodeTypeName), $child->line);

            $this->propertyValuesOf($child, $childNodeType, [], $declaredAssetIds, true, $report);
            self::validateReferenceNames($child, $childNodeType);
            $report->nodesCreated++;

            $this->validateChildren($child, $childNodeType, $contentRepository, $declaredAssetIds, $report);
        }
    }

    /**
     * The tethered content collection the content children of a node belong in, or null for the node
     * itself.
     *
     * `main` is not a Neos fact — core declares no tethered node by that name, and each site package
     * repeats the convention — so this asks the node type rather than assuming a name.
     */
    private function contentCollectionOf(ParsedNode $parsed, NodeType $nodeType, ContentRepository $contentRepository): ?TetheredNodeTypeDefinition
    {
        if ($nodeType->isOfType(self::CONTENT_COLLECTION_NODE_TYPE)) {
            return null;
        }

        $collections = [];

        foreach ($nodeType->tetheredNodeTypeDefinitions as $definition) {
            $tetheredNodeType = $contentRepository->getNodeTypeManager()->getNodeType($definition->nodeTypeName);

            if ($tetheredNodeType?->isOfType(self::CONTENT_COLLECTION_NODE_TYPE) === true) {
                $collections[] = $definition;
            }
        }

        if (count($collections) > 1) {
            $names = array_map(static fn (TetheredNodeTypeDefinition $definition): string => $definition->name->value, $collections);

            throw new \RuntimeException(
                sprintf('Line %d: %s has %d content collections (%s), so the file has to say which one the children go into, with crm:name.', $parsed->line, $parsed->nodeTypeName, count($collections), implode(', ', $names)),
                1787097676
            );
        }

        // Neither a collection nor holding one: the children are simply this node's children, and the
        // Content Repository's constraints decide whether that is allowed.
        return $collections[0] ?? null;
    }

    /**
     * The tethered node a crm:name child stands for.
     */
    private static function tetheredDefinitionFor(ParsedNode $parsed, NodeType $nodeType, string $parentNodeTypeName): TetheredNodeTypeDefinition
    {
        $name = (string)$parsed->tetheredName;
        $definition = $nodeType->tetheredNodeTypeDefinitions->get($name);

        if ($definition === null) {
            $available = array_map(
                static fn (TetheredNodeTypeDefinition $candidate): string => $candidate->name->value,
                iterator_to_array($nodeType->tetheredNodeTypeDefinitions)
            );

            throw new \RuntimeException(
                sprintf('Line %d: %s has no tethered node named "%s"%s.', $parsed->line, $parentNodeTypeName, $name, $available === [] ? ' and none at all' : ', only ' . implode(', ', $available)),
                1787097677
            );
        }

        if ($definition->nodeTypeName->value !== $parsed->nodeTypeName) {
            throw new \RuntimeException(
                sprintf('Line %d: the tethered node "%s" of %s is a %s, but the file writes it as a %s.', $parsed->line, $name, $parentNodeTypeName, $definition->nodeTypeName->value, $parsed->nodeTypeName),
                1787097678
            );
        }

        return $definition;
    }

    private function requireChildByName(Node $node, NodeName $name, ContentSubgraphInterface $subgraph, int $line): Node
    {
        $child = $subgraph->findNodeByPath($name, $node->aggregateId);

        if ($child === null) {
            throw new \RuntimeException(
                sprintf('Line %d: %s declares a tethered node "%s", but the node %s does not have it. Run structureadjustments:fix.', $line, $node->nodeTypeName->value, $name->value, $node->aggregateId->value),
                1787097679
            );
        }

        return $child;
    }

    /**
     * Clears a container, leaving its tethered nodes where they are.
     *
     * A tethered node cannot be removed — the Content Repository rejects it, rightly, since the node
     * type says it is always there. Its *content* is rebuilt when the file describes it.
     */
    private function removeChildrenOf(
        Node $container,
        ContentSubgraphInterface $subgraph,
        ContentRepository $contentRepository,
        WorkspaceName $workspace,
        DimensionSpacePoint $dimensionSpacePoint,
        ImportReport $report,
    ): void {
        foreach ($subgraph->findChildNodes($container->aggregateId, FindChildNodesFilter::create()) as $child) {
            if ($child->classification->isTethered()) {
                continue;
            }

            $this->removeNode($child, $contentRepository, $workspace, $dimensionSpacePoint, $report);
        }
    }

    private function removeNode(
        Node $node,
        ContentRepository $contentRepository,
        WorkspaceName $workspace,
        DimensionSpacePoint $dimensionSpacePoint,
        ImportReport $report,
    ): void {
        $contentRepository->handle(RemoveNodeAggregate::create(
            workspaceName: $workspace,
            nodeAggregateId: $node->aggregateId,
            coveredDimensionSpacePoint: $dimensionSpacePoint,
            // The file's dimension and what inherits from it. A peer variant, say a separate
            // translation, is not the file's to remove, and neither is the generalization a
            // specialization falls back to.
            nodeVariantSelectionStrategy: NodeVariantSelectionStrategy::STRATEGY_ALL_SPECIALIZATIONS,
        ));

        $report->nodesRemoved++;
    }

    /**
     * Removes the child documents of a crm:prune document that the file does not list.
     *
     * Documents are otherwise left alone, because pages are where editors work. crm:prune is the
     * file saying that here it knows them all: an export whose source dropped a page, or now files
     * it elsewhere, would leave the old document standing, and its path in the way of the new one.
     * The removal reaches the file's dimension and what inherits from it, like content.
     *
     * @param array<int,ParsedNode> $documents
     */
    private function pruneDocuments(
        ParsedNode $parsed,
        array $documents,
        Node $node,
        NodeType $nodeType,
        ContentSubgraphInterface $subgraph,
        ContentRepository $contentRepository,
        WorkspaceName $workspace,
        DimensionSpacePoint $dimensionSpacePoint,
        \Closure $onMessage,
        ImportReport $report,
    ): void {
        if (!$nodeType->isOfType(self::DOCUMENT_NODE_TYPE)) {
            throw new \RuntimeException(
                sprintf('Line %d: crm:prune is for documents, and %s is not one.', $parsed->line, $parsed->nodeTypeName),
                1796500033
            );
        }

        $listed = [];

        foreach ($documents as $document) {
            $listed[(string)$document->nodeAggregateId] = true;
        }

        $children = $subgraph->findChildNodes($node->aggregateId, FindChildNodesFilter::create(nodeTypes: self::DOCUMENT_NODE_TYPE));

        foreach ($children as $child) {
            if ($child->classification->isTethered() || isset($listed[$child->aggregateId->value])) {
                continue;
            }

            $contentRepository->handle(RemoveNodeAggregate::create(
                workspaceName: $workspace,
                nodeAggregateId: $child->aggregateId,
                coveredDimensionSpacePoint: $dimensionSpacePoint,
                nodeVariantSelectionStrategy: NodeVariantSelectionStrategy::STRATEGY_ALL_SPECIALIZATIONS,
            ));

            $report->documentsRemoved++;
            $onMessage(sprintf('Document %s: %s, removed (not in the file, below a crm:prune document)', $child->aggregateId->value, $child->nodeTypeName->value));
        }
    }

    /**
     * The property values of one parsed node, converted to what its node type declares.
     *
     * Two things can go wrong with a property, and they are not the same kind of problem:
     *
     * - **The node type does not declare it at all.** That is a typo, and the import stops. A seed
     *   file is a statement of the desired state, and quietly dropping part of it would mean the
     *   page that comes out is not the page that was asked for.
     * - **It is declared as a reference, not a property.** Neos 9 keeps references separate from
     *   properties — a node type spelling one `type: references` has it normalised out of
     *   `properties` — and this format cannot express them yet. That is a limit of the importer
     *   rather than a mistake in the file, so it warns and carries on with everything else.
     *
     * @param array<string,AssetInterface> $assets
     * @param array<string,int> $declaredAssetIds Manifest id => the line it is declared on
     * @return array<string,mixed>
     */
    private function propertyValuesOf(ParsedNode $parsed, NodeType $nodeType, array $assets, array $declaredAssetIds, bool $dryRun, ImportReport $report): array
    {
        $values = [];

        foreach ($parsed->properties as $propertyName => $raw) {
            if (!$nodeType->hasProperty($propertyName)) {
                if ($nodeType->hasReference($propertyName)) {
                    throw new \RuntimeException(
                        sprintf('Line %d: "%s" of %s is a reference, not a property. Set it with <crm:reference name="%2$s" nodes="…"/>.', $parsed->line, $propertyName, $parsed->nodeTypeName),
                        1796400010
                    );
                }

                throw new \RuntimeException(
                    sprintf('Line %d: %s has no property "%s".', $parsed->line, $parsed->nodeTypeName, $propertyName),
                    1787097680
                );
            }

            $declaredType = $nodeType->getPropertyType($propertyName);

            // A declared type holding a backslash is a class or interface, so the value names an
            // asset in the manifest rather than being one.
            if (str_contains($declaredType, '\\')) {
                if (!isset($declaredAssetIds[$raw])) {
                    throw new \RuntimeException(
                        sprintf('Line %d: the property "%s" of %s refers to the asset "%s", which is not declared in <manifest>.', $parsed->line, $propertyName, $parsed->nodeTypeName, $raw),
                        1787097682
                    );
                }

                // A dry run imported nothing, so there is no asset to put here — and nothing that
                // would read it either, since no command is built. The reference itself was just
                // checked, which is the part a dry run can answer.
                if (!$dryRun) {
                    $values[$propertyName] = $assets[$raw];
                }

                continue;
            }

            try {
                $values[$propertyName] = $this->propertyStringConverter->convert($propertyName, $raw, $declaredType);
            } catch (\RuntimeException $exception) {
                throw new \RuntimeException(
                    sprintf('Line %d: %s: %s', $parsed->line, $parsed->nodeTypeName, $exception->getMessage()),
                    1787097681,
                    $exception
                );
            }
        }

        return $values;
    }

    /**
     * Brings a matched node's properties to exactly what the file says they are.
     *
     * A node the import creates gets its properties from the file and nothing else, so it is
     * already authoritative. A node the import only *matches* -- a document, a tethered collection
     * -- carries whatever it happened to have, and writing just the properties the file mentions
     * would leave the rest behind: drop a property from the XML and it would still be set, so the
     * same file would mean different things on two instances.
     *
     * So the whole property set is brought to the file: what the file gives, and an unset for every
     * other property the node type declares. Two instances therefore end up the same whatever they
     * held before -- a value that was set becomes unset, one that was already unset stays unset.
     * What the node already holds is left out of the write, and a node that holds it all is not
     * written at all.
     *
     * Node type *defaults* are deliberately not written for the properties the file leaves out. It
     * would make a matched node identical to a freshly created one, which is tempting, but it makes
     * the seed hostage to every default being internally consistent -- and they are not. This very
     * project declares `seo.organization.sameAs` as `type: string` with `defaultValue: [ ]`, which
     * the Content Repository rightly refuses to write. A seed should not fail over a default it was
     * never asked to set. The consequence, stated plainly: a created node starts from its node
     * type's defaults, a matched one starts from nothing. Both are determined by the file, which is
     * what the guarantee actually requires.
     *
     * The origin is the node's own, not the seed's: the node already exists, and its properties
     * belong in the dimension it originates in.
     *
     * @param array<string,AssetInterface> $assets
     * @param array<string,int> $declaredAssetIds
     */
    private function reconcileProperties(
        ParsedNode $parsed,
        Node $node,
        ContentRepository $contentRepository,
        WorkspaceName $workspace,
        array $assets,
        array $declaredAssetIds,
        ImportReport $report,
    ): void {
        $nodeType = self::requireNodeType($contentRepository, $node->nodeTypeName, $parsed->line);
        $declared = $nodeType->getProperties();

        if ($declared === []) {
            return;
        }

        $values = array_merge(
            // Declared but unmentioned: cleared, so that removing a line from the file removes it
            // from the node. Not what other code computes: the file does not describe that.
            array_fill_keys(array_map('strval', array_keys(array_diff_key($declared, $this->derivedPropertiesOf($nodeType)))), null),
            $this->propertyValuesOf($parsed, $nodeType, $assets, $declaredAssetIds, false, $report),
        );

        // Only what differs is written: a value the node already holds would be an event saying
        // nothing, and every event marks its page as changed for whatever follows the graph.
        $values = array_filter(
            $values,
            fn (mixed $value, string $propertyName): bool => !$this->comparison()->equals($node->getProperty($propertyName), $value),
            ARRAY_FILTER_USE_BOTH
        );

        if ($values === []) {
            $report->nodesUnchanged++;

            return;
        }

        try {
            $contentRepository->handle(SetNodeProperties::create(
                workspaceName: $workspace,
                nodeAggregateId: $node->aggregateId,
                originDimensionSpacePoint: $node->originDimensionSpacePoint,
                propertyValues: PropertyValuesToWrite::fromArray($values),
            ));
        } catch (\Exception $exception) {
            throw new \RuntimeException(
                sprintf('Line %d: the properties of <%s> could not be set: %s', $parsed->line, $parsed->nodeTypeName, $exception->getMessage()),
                1787097684,
                $exception
            );
        }

        $report->nodesReconciled++;
    }

    /**
     * A document inside a document: found by its crm:id, created under its parent if it is not there.
     *
     * The id is required because it is the document's identity across imports and what links point
     * at; a node name would not do, since a document created in the Neos UI has none. A document is
     * never moved: one that sits under another parent than the file says is reported, because the file
     * is then most likely pointing at the wrong node.
     *
     * @param array<string,AssetInterface> $assets
     * @param array<string,int> $declaredAssetIds
     */
    private function importDocument(
        ParsedNode $parsed,
        Node $parent,
        ContentRepository $contentRepository,
        ContentSubgraphInterface $subgraph,
        WorkspaceName $workspace,
        OriginDimensionSpacePoint $origin,
        DimensionSpacePoint $dimensionSpacePoint,
        array $assets,
        array $declaredAssetIds,
        \Closure $onMessage,
        ImportReport $report,
    ): void {
        $nodeAggregateId = self::requireDocumentId($parsed);
        $nodeTypeName = NodeTypeName::fromString($parsed->nodeTypeName);
        $nodeType = self::requireNodeType($contentRepository, $nodeTypeName, $parsed->line);
        $aggregate = $contentRepository->getContentGraph($workspace)->findNodeAggregateById($nodeAggregateId);

        if ($aggregate === null) {
            try {
                $contentRepository->handle(CreateNodeAggregateWithNode::create(
                    workspaceName: $workspace,
                    nodeAggregateId: $nodeAggregateId,
                    nodeTypeName: $nodeTypeName,
                    originDimensionSpacePoint: $origin,
                    parentNodeAggregateId: $parent->aggregateId,
                    initialPropertyValues: PropertyValuesToWrite::fromArray($this->propertyValuesOf($parsed, $nodeType, $assets, $declaredAssetIds, false, $report)),
                ));
            } catch (\Exception $exception) {
                throw new \RuntimeException(
                    sprintf('Line %d: <%s> could not be created under %s: %s', $parsed->line, $parsed->nodeTypeName, $parent->nodeTypeName->value, $exception->getMessage()),
                    1796400020,
                    $exception
                );
            }

            $report->documentsCreated++;
            $onMessage(sprintf('Document %s: %s, created', $nodeAggregateId->value, $parsed->nodeTypeName));
            $this->pendingReferences[] = ['nodeAggregateId' => $nodeAggregateId, 'parsed' => $parsed, 'matched' => false];

            $created = $this->readBack($nodeAggregateId, $parsed, $subgraph);
            $this->reconcileHidden($parsed, $created, $contentRepository, $workspace, $dimensionSpacePoint, $report);
            $this->importChildren($parsed, $created, $contentRepository, $subgraph, $workspace, $origin, $dimensionSpacePoint, $assets, $declaredAssetIds, $onMessage, $report);

            return;
        }

        if ($aggregate->nodeTypeName->value !== $parsed->nodeTypeName) {
            throw new \RuntimeException(
                sprintf('Line %d: the document %s is a %s, but the file describes a %s.', $parsed->line, $nodeAggregateId->value, $aggregate->nodeTypeName->value, $parsed->nodeTypeName),
                1796400022
            );
        }

        $node = $subgraph->findNodeById($nodeAggregateId);

        if ($node === null) {
            // It exists, but this file's dimension cannot see it, as with a document written in a
            // peer dimension. It gets a variant here, from the first dimension it occupies.
            $source = null;

            foreach ($aggregate->occupiedDimensionSpacePoints as $occupied) {
                $source = $occupied;
                break;
            }

            if ($source === null) {
                throw new \RuntimeException(sprintf('Line %d: the document %s occupies no dimension space point.', $parsed->line, $nodeAggregateId->value), 1796400021);
            }

            $this->createVariant($nodeAggregateId, $source, $origin, $contentRepository, $workspace, $parsed->line, $report);
            $node = $this->readBack($nodeAggregateId, $parsed, $subgraph);
        }

        $actualParent = $subgraph->findParentNode($nodeAggregateId);

        if ($actualParent === null || !$actualParent->aggregateId->equals($parent->aggregateId)) {
            throw new \RuntimeException(
                sprintf('Line %d: the document %s sits under %s, not under %s where the file puts it. This format does not move documents.', $parsed->line, $nodeAggregateId->value, $actualParent?->aggregateId->value ?? 'nothing', $parent->aggregateId->value),
                1796400023
            );
        }

        $node = $this->occupy($node, $contentRepository, $subgraph, $workspace, $origin, $parsed->line, $report);
        $onMessage(sprintf('Document %s: %s', $nodeAggregateId->value, $parsed->nodeTypeName));

        $this->reconcileProperties($parsed, $node, $contentRepository, $workspace, $assets, $declaredAssetIds, $report);
        $this->reconcileHidden($parsed, $node, $contentRepository, $workspace, $dimensionSpacePoint, $report);
        $this->pendingReferences[] = ['nodeAggregateId' => $nodeAggregateId, 'parsed' => $parsed, 'matched' => true];
        $this->importChildren($parsed, $node, $contentRepository, $subgraph, $workspace, $origin, $dimensionSpacePoint, $assets, $declaredAssetIds, $onMessage, $report);
    }

    /**
     * Hides or shows a node as crm:hidden says, in the file's dimension space point and its
     * specializations, which is what the Neos UI's "hide" reaches too.
     *
     * Only a tag the node carries itself counts: one it inherits from a hidden ancestor belongs to
     * the ancestor, and untagging here could not remove it anyway.
     */
    private function reconcileHidden(
        ParsedNode $parsed,
        Node $node,
        ContentRepository $contentRepository,
        WorkspaceName $workspace,
        DimensionSpacePoint $dimensionSpacePoint,
        ImportReport $report,
    ): void {
        $disabled = SubtreeTag::disabled();

        if ($node->tags->withoutInherited()->contain($disabled) === $parsed->hidden) {
            return;
        }

        $strategy = NodeVariantSelectionStrategy::STRATEGY_ALL_SPECIALIZATIONS;

        try {
            $contentRepository->handle($parsed->hidden
                ? TagSubtree::create($workspace, $node->aggregateId, $dimensionSpacePoint, $strategy, $disabled)
                : UntagSubtree::create($workspace, $node->aggregateId, $dimensionSpacePoint, $strategy, $disabled));
        } catch (\Exception $exception) {
            throw new \RuntimeException(
                sprintf('Line %d: <%s> could not be %s: %s', $parsed->line, $parsed->nodeTypeName, $parsed->hidden ? 'hidden' : 'shown', $exception->getMessage()),
                1796500031,
                $exception
            );
        }

        if ($parsed->hidden) {
            $report->nodesHidden++;
        } else {
            $report->nodesShown++;
        }
    }

    /**
     * The node as this file's dimension holds it, given a variant there first if it only reaches it
     * through fallback.
     *
     * Without this, an English file matching a German document that English merely falls back to
     * would write its English properties into the German node, which is the one place they must not
     * go. The variant takes its tethered children along, so the content beneath it lands there too.
     */
    private function occupy(
        Node $node,
        ContentRepository $contentRepository,
        ContentSubgraphInterface $subgraph,
        WorkspaceName $workspace,
        OriginDimensionSpacePoint $origin,
        int $line,
        ImportReport $report,
    ): Node {
        if ($node->originDimensionSpacePoint->equals($origin)) {
            return $node;
        }

        $this->createVariant($node->aggregateId, $node->originDimensionSpacePoint, $origin, $contentRepository, $workspace, $line, $report);

        $variant = $subgraph->findNodeById($node->aggregateId);

        if ($variant === null || !$variant->originDimensionSpacePoint->equals($origin)) {
            throw new \RuntimeException(
                sprintf('Line %d: %s was given a variant in %s but cannot be read back there.', $line, $node->aggregateId->value, $origin->toJson()),
                1796400025
            );
        }

        return $variant;
    }

    private function createVariant(
        NodeAggregateId $nodeAggregateId,
        OriginDimensionSpacePoint $source,
        OriginDimensionSpacePoint $target,
        ContentRepository $contentRepository,
        WorkspaceName $workspace,
        int $line,
        ImportReport $report,
    ): void {
        try {
            $contentRepository->handle(CreateNodeVariant::create($workspace, $nodeAggregateId, $source, $target));
        } catch (\Exception $exception) {
            throw new \RuntimeException(
                sprintf('Line %d: %s could not be given a variant in %s: %s', $line, $nodeAggregateId->value, $target->toJson(), $exception->getMessage()),
                1796400024,
                $exception
            );
        }

        $report->variantsCreated++;
    }

    private function readBack(NodeAggregateId $nodeAggregateId, ParsedNode $parsed, ContentSubgraphInterface $subgraph): Node
    {
        return $subgraph->findNodeById($nodeAggregateId) ?? throw new \RuntimeException(
            sprintf('Line %d: <%s> was written as %s but cannot be read back.', $parsed->line, $parsed->nodeTypeName, $nodeAggregateId->value),
            1796400026
        );
    }

    /**
     * Sets the references of every node written, once all of them exist.
     *
     * A created node gets the references the file names. A matched node gets its whole reference set
     * brought to what the file says, the way its properties are: a reference the file does not name
     * is cleared, so that removing a line from the file removes it from the node. Only the names
     * whose targets differ from what the node holds are written.
     */
    private function applyReferences(ContentRepository $contentRepository, WorkspaceName $workspace, OriginDimensionSpacePoint $origin, ImportReport $report): void
    {
        $graph = $contentRepository->getContentGraph($workspace);
        // As the nodes were written: every one of them, hidden or not.
        $subgraph = $graph->getSubgraph($origin->toDimensionSpacePoint(), VisibilityConstraints::createEmpty());

        foreach ($this->pendingReferences as $pending) {
            $parsed = $pending['parsed'];
            $nodeType = self::requireNodeType($contentRepository, NodeTypeName::fromString($parsed->nodeTypeName), $parsed->line);
            self::validateReferenceNames($parsed, $nodeType);

            $names = $pending['matched'] ? array_map('strval', array_keys($nodeType->getReferences())) : array_keys($parsed->references);

            if ($names === []) {
                continue;
            }

            $references = [];
            $held = self::referencesHeldBy($pending['nodeAggregateId'], $subgraph);

            foreach ($names as $name) {
                $targets = [];

                foreach ($parsed->references[$name] ?? [] as $target) {
                    if (UrlResolver::isUrl($target)) {
                        try {
                            $targets[] = $this->urlResolver->resolve($target, $this->currentSite);
                        } catch (\RuntimeException $exception) {
                            throw new \RuntimeException(sprintf('Line %d: the reference "%s" of %s points at %s: %s', $parsed->line, $name, $parsed->nodeTypeName, $target, $exception->getMessage()), 1796500024, $exception);
                        }

                        continue;
                    }

                    try {
                        $targetId = NodeAggregateId::fromString($target);
                    } catch (\InvalidArgumentException $exception) {
                        throw new \RuntimeException(sprintf('Line %d: "%s" in the reference "%s" is neither a node aggregate id nor a URL.', $parsed->line, $target, $name), 1796400027, $exception);
                    }

                    if ($graph->findNodeAggregateById($targetId) === null) {
                        throw new \RuntimeException(
                            sprintf('Line %d: the reference "%s" of %s points at %s, and no node has that id.', $parsed->line, $name, $parsed->nodeTypeName, $target),
                            1796400028
                        );
                    }

                    $targets[] = $targetId;
                }

                if (array_map(static fn (NodeAggregateId $target): string => $target->value, $targets) === ($held[$name] ?? [])) {
                    $report->referencesUnchanged++;

                    continue;
                }

                $references[] = $targets === []
                    ? NodeReferencesForName::createEmpty(ReferenceName::fromString($name))
                    : NodeReferencesForName::fromTargets(ReferenceName::fromString($name), NodeAggregateIds::create(...$targets));
            }

            if ($references === []) {
                continue;
            }

            try {
                $contentRepository->handle(SetNodeReferences::create($workspace, $pending['nodeAggregateId'], $origin, NodeReferencesToWrite::create(...$references)));
            } catch (\Exception $exception) {
                throw new \RuntimeException(
                    sprintf('Line %d: the references of <%s> could not be set: %s', $parsed->line, $parsed->nodeTypeName, $exception->getMessage()),
                    1796400029,
                    $exception
                );
            }

            $report->referencesSet += count($references);
        }
    }

    /**
     * The targets a node references, by name, in order. A reference carrying properties counts as
     * none, so that it is written again: this format cannot express them, and leaving one would
     * leave the node different from what the file says.
     *
     * @return array<string,list<string>>
     */
    private static function referencesHeldBy(NodeAggregateId $nodeAggregateId, ContentSubgraphInterface $subgraph): array
    {
        $held = [];

        foreach ($subgraph->findReferences($nodeAggregateId, FindReferencesFilter::create()) as $reference) {
            if ($reference->properties !== null && count($reference->properties) > 0) {
                $held[$reference->name->value][] = "\0with properties";

                continue;
            }

            $held[$reference->name->value][] = $reference->node->aggregateId->value;
        }

        return $held;
    }

    private static function validateReferenceNames(ParsedNode $parsed, NodeType $nodeType): void
    {
        foreach (array_keys($parsed->references) as $name) {
            if ($nodeType->hasReference((string)$name)) {
                continue;
            }

            throw new \RuntimeException(
                $nodeType->hasProperty((string)$name)
                    ? sprintf('Line %d: "%s" of %s is a property, not a reference. Set it as an attribute or a property element.', $parsed->line, $name, $parsed->nodeTypeName)
                    : sprintf('Line %d: %s has no reference "%s".', $parsed->line, $parsed->nodeTypeName, $name),
                1796400030
            );
        }
    }

    private static function requireDocumentId(ParsedNode $parsed): NodeAggregateId
    {
        return self::nodeAggregateIdOf($parsed) ?? throw new \RuntimeException(
            sprintf('Line %d: <%s> is a document inside a document, so it needs a crm:id: the id it is found by on the next import, and the one links point at.', $parsed->line, $parsed->nodeTypeName),
            1796400031
        );
    }

    private static function nodeAggregateIdOf(ParsedNode $parsed): ?NodeAggregateId
    {
        if ($parsed->nodeAggregateId === null) {
            return null;
        }

        try {
            return NodeAggregateId::fromString($parsed->nodeAggregateId);
        } catch (\InvalidArgumentException $exception) {
            throw new \RuntimeException(sprintf('Line %d: crm:id "%s" is not a node aggregate id.', $parsed->line, $parsed->nodeAggregateId), 1796400032, $exception);
        }
    }

    /**
     * Splits documents off the content children: a document is placed under its parent document
     * itself, never into a content collection, whose constraints exclude it anyway.
     *
     * @param array<int,ParsedNode> $children
     * @return array{0:array<int,ParsedNode>,1:array<int,ParsedNode>}
     */
    private static function partitionDocuments(array $children, ContentRepository $contentRepository): array
    {
        $documents = [];
        $content = [];

        foreach ($children as $child) {
            $nodeType = $contentRepository->getNodeTypeManager()->getNodeType(NodeTypeName::fromString($child->nodeTypeName));

            if ($nodeType?->isOfType(self::DOCUMENT_NODE_TYPE) === true) {
                $documents[] = $child;
                continue;
            }

            $content[] = $child;
        }

        return [$documents, $content];
    }

    /**
     * @param array<int,ParsedNode> $children
     * @return array{0:array<int,ParsedNode>,1:array<int,ParsedNode>}
     */
    private static function partitionChildren(array $children): array
    {
        $tethered = [];
        $content = [];

        foreach ($children as $child) {
            if ($child->tetheredName !== null) {
                $tethered[] = $child;
                continue;
            }

            $content[] = $child;
        }

        return [$tethered, $content];
    }

    private static function requireNodeType(ContentRepository $contentRepository, NodeTypeName $nodeTypeName, int $line): NodeType
    {
        $nodeType = $contentRepository->getNodeTypeManager()->getNodeType($nodeTypeName);

        if ($nodeType === null) {
            throw new \RuntimeException(
                sprintf('Line %d: the node type %s does not exist.', $line, $nodeTypeName->value),
                1787097683
            );
        }

        return $nodeType;
    }

    /**
     * The absolute node path of a page, from the site node name and the path relative to it.
     */
    private static function absolutePathOf(string $siteNodeName, string $path): string
    {
        $relative = trim($path, '/');
        $base = sprintf('/<%s>/%s', self::SITES_NODE_TYPE, $siteNodeName);

        return $relative === '' ? $base : $base . '/' . $relative;
    }
}
