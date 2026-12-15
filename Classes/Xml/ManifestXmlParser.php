<?php

declare(strict_types=1);

namespace Medienreaktor\ContentRepository\Commands\Xml;

use Neos\Flow\Annotations as Flow;

/**
 * Reads a manifest XML file into {@see ParsedManifest}, without touching the Content Repository.
 *
 * The format describes the content tree it wants to exist, with node types as element names:
 *
 *     <crm:manifest xmlns:crm="https://medienreaktor.de/ns/contentrepository-commands/manifest"
 *                   xmlns:Medienreaktor.Site="Medienreaktor.Site">
 *       <crm:assets>
 *         <crm:asset id="hero" href="images/hero.png" title="Hero"/>
 *       </crm:assets>
 *       <crm:site name="site" contentRepository="default" dimension="language=de">
 *         <crm:page path="/">
 *           <Medienreaktor.Site:Document.Page.Homepage>
 *             <Medienreaktor.Site:Content.Hero image="hero" alternativeText="Rectangle 85">
 *               <title>Example <span class="highlight">headline.</span></title>
 *             </Medienreaktor.Site:Content.Hero>
 *           </Medienreaktor.Site:Document.Page.Homepage>
 *         </crm:page>
 *       </crm:site>
 *     </crm:manifest>
 *
 * **A node type name is a QName.** A QName holds at most one colon, and a node type name holds
 * exactly one — so the package key becomes the namespace prefix and the rest the local name, which
 * makes the element name read as the node type name does everywhere else. Dots are legal in an
 * NCName, so both halves survive intact.
 *
 * **The namespace URI *is* the package key.** XML treats a prefix as arbitrary and reassignable: a
 * tool may rewrite `Medienreaktor.Site:` to `ns0:` and mean the same document. So the identity lives
 * in the URI, and the shortest URI that carries a package key is the package key itself. Writing the
 * prefix to match is the convention, not a requirement.
 *
 * **A property is an attribute or an unqualified child element, interchangeably.** Both end up in
 * the same place. An attribute suits a short scalar; an element holds markup literally, which an
 * attribute can only do escaped beyond legibility. Giving the same property both ways is an error
 * rather than a precedence rule, because a silent winner is how an edit gets ignored.
 *
 * **Assets are global.** The media library is not partitioned by site, so <crm:assets> sits beside
 * <crm:site> rather than inside it, and a manifest may carry assets and no site at all.
 *
 * What this parser does *not* do is check any of it against a node type: whether the node type
 * exists, whether a property is declared, whether a child is allowed. That needs the Content
 * Repository and belongs to the importer. This stage is about the file being well-formed and
 * unambiguous, which is worth failing on without a database.
 */
#[Flow\Scope('singleton')]
final class ManifestXmlParser
{
    public const string MANIFEST_NAMESPACE = 'https://medienreaktor.de/ns/contentrepository-commands/manifest';

    /**
     * What a node type namespace has to look like: a package key, and nothing else.
     *
     * Dots separate the segments and are legal in an NCName, so `Medienreaktor.Site` survives as
     * written and needs no unwrapping.
     */
    private const string PACKAGE_KEY_PATTERN = '#^[A-Za-z0-9_]+(?:\.[A-Za-z0-9_]+)*$#';

    /**
     * @throws \RuntimeException if the file cannot be read, is not well-formed, or is ambiguous
     */
    public function parseFile(string $file): ParsedManifest
    {
        if (!is_file($file) || !is_readable($file)) {
            throw new \RuntimeException(sprintf('The manifest file "%s" does not exist or cannot be read.', $file), 1787097620);
        }

        $xml = file_get_contents($file);

        if ($xml === false) {
            throw new \RuntimeException(sprintf('The manifest file "%s" could not be read.', $file), 1787097621);
        }

        return $this->parse($xml);
    }

    /**
     * @throws \RuntimeException
     */
    public function parse(string $xml): ParsedManifest
    {
        return $this->parseDocument($this->load($xml));
    }

    /**
     * libxml collects errors on a global stack, so the previous state is saved and restored rather
     * than cleared — this runs inside a Flow process that has its own uses for it.
     */
    private function load(string $xml): \DOMDocument
    {
        $previousUseInternalErrors = libxml_use_internal_errors(true);
        libxml_clear_errors();

        try {
            $document = new \DOMDocument();

            // LIBXML_NOCDATA folds CDATA into text, so that a property written either way arrives
            // the same. LIBXML_NONET refuses to fetch anything the document points at.
            $loaded = $document->loadXML($xml, LIBXML_NOCDATA | LIBXML_NONET);
            $errors = libxml_get_errors();

            if ($loaded === false) {
                throw new \RuntimeException(
                    sprintf('The manifest XML is not well-formed: %s', self::describe($errors)),
                    1787097622
                );
            }

            return $document;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previousUseInternalErrors);
        }
    }

    private function parseDocument(\DOMDocument $document): ParsedManifest
    {
        $root = $document->documentElement;

        if ($root === null || $root->namespaceURI !== self::MANIFEST_NAMESPACE || $root->localName !== 'manifest') {
            throw new \RuntimeException(
                sprintf('A manifest file has to have a <manifest> root element in the namespace %s.', self::MANIFEST_NAMESPACE),
                1787097623
            );
        }

        $assets = [];
        $assetsLine = null;
        $assetCollection = null;
        $site = null;

        foreach (self::elementChildrenOf($root) as $child) {
            if ($child->namespaceURI !== self::MANIFEST_NAMESPACE) {
                throw new \RuntimeException(
                    sprintf('Line %d: <manifest> takes <assets> and <site> children, got <%s>.', $child->getLineNo(), $child->nodeName),
                    1787097625
                );
            }

            switch ($child->localName) {
                case 'assets':
                    // One block rather than several merged: two lists of the same thing is a merge
                    // waiting to surprise someone, and there is no reason to write it twice.
                    if ($assetsLine !== null) {
                        throw new \RuntimeException(
                            sprintf('Line %d: <manifest> takes one <assets> block, and there is already one on line %d.', $child->getLineNo(), $assetsLine),
                            1787097641
                        );
                    }

                    $assetsLine = $child->getLineNo();
                    $assets = $this->parseAssets($child);
                    $assetCollection = $child->getAttribute('collection') === '' ? null : $child->getAttribute('collection');
                    break;
                case 'site':
                    if ($site !== null) {
                        throw new \RuntimeException(
                            sprintf('Line %d: a manifest describes one <site>, and there is already one on line %d.', $child->getLineNo(), $site->line),
                            1787097642
                        );
                    }

                    $site = $this->parseSite($child);
                    break;
                default:
                    throw new \RuntimeException(
                        sprintf('Line %d: <manifest> takes <assets> and <site> children, got <%s>.', $child->getLineNo(), $child->nodeName),
                        1787097626
                    );
            }
        }

        // Assets without a site is a real thing to write; neither is not.
        if ($assets === [] && $site === null) {
            throw new \RuntimeException('The manifest describes neither assets nor a site, so there is nothing to import.', 1787097627);
        }

        return new ParsedManifest($assets, $site, $assetCollection);
    }

    /**
     * @return array<int,ParsedAsset|ParsedExistingAsset>
     */
    private function parseAssets(\DOMElement $assets): array
    {
        $parsed = [];
        $seenIds = [];

        foreach (self::elementChildrenOf($assets) as $child) {
            if ($child->namespaceURI !== self::MANIFEST_NAMESPACE || $child->localName !== 'asset') {
                throw new \RuntimeException(
                    sprintf('Line %d: <assets> takes <asset> children, got <%s>.', $child->getLineNo(), $child->nodeName),
                    1787097628
                );
            }

            $id = $child->getAttribute('id');
            $href = $child->getAttribute('href');
            $identifier = $child->getAttribute('identifier');

            if ($id === '') {
                throw new \RuntimeException(
                    sprintf('Line %d: an <asset> needs an "id" attribute.', $child->getLineNo()),
                    1787097629
                );
            }

            // Both at once would leave it to a precedence rule which one the content gets, and a
            // silent winner is how an edit gets ignored.
            if (($href === '') === ($identifier === '')) {
                throw new \RuntimeException(
                    sprintf('Line %d: an <asset> needs either an "href" to import or an "identifier" of an asset already in the media library, not both.', $child->getLineNo()),
                    1787097690
                );
            }

            // Two assets under one id would make a reference to it mean whichever came last, and
            // the content that reads wrong is somewhere else entirely.
            if (isset($seenIds[$id])) {
                throw new \RuntimeException(
                    sprintf('Line %d: the asset id "%s" is already used on line %d.', $child->getLineNo(), $id, $seenIds[$id]),
                    1787097630
                );
            }

            $seenIds[$id] = $child->getLineNo();
            $title = $child->getAttribute('title');
            $caption = $child->getAttribute('caption');

            if ($identifier !== '') {
                // Title and caption belong to the asset in the media library, and this format does
                // not write to one it did not import.
                if ($title !== '' || $caption !== '') {
                    throw new \RuntimeException(
                        sprintf('Line %d: an <asset> with an "identifier" takes no "title" or "caption"; the asset keeps the ones it has.', $child->getLineNo()),
                        1787097691
                    );
                }

                $parsed[] = new ParsedExistingAsset($id, $identifier, $child->getLineNo());
                continue;
            }

            $parsed[] = new ParsedAsset($id, $href, $title === '' ? null : $title, $child->getLineNo(), $caption === '' ? null : $caption);
        }

        return $parsed;
    }

    private function parseSite(\DOMElement $site): ParsedSite
    {
        $siteNodeName = $site->getAttribute('name');

        if ($siteNodeName === '') {
            throw new \RuntimeException(
                sprintf('Line %d: the <site> element needs a "name" attribute naming the site node.', $site->getLineNo()),
                1787097624
            );
        }

        $pages = [];
        $redirects = [];
        $redirectsLine = null;

        foreach (self::elementChildrenOf($site) as $child) {
            if ($child->namespaceURI === self::MANIFEST_NAMESPACE && $child->localName === 'redirects') {
                if ($redirectsLine !== null) {
                    throw new \RuntimeException(
                        sprintf('Line %d: <site> takes one <redirects> block, and there is already one on line %d.', $child->getLineNo(), $redirectsLine),
                        1796500040
                    );
                }

                $redirectsLine = $child->getLineNo();
                $redirects = $this->parseRedirects($child);
                continue;
            }

            if ($child->namespaceURI !== self::MANIFEST_NAMESPACE || $child->localName !== 'page') {
                throw new \RuntimeException(
                    sprintf('Line %d: <site> takes <page> children and one <redirects>, got <%s>.', $child->getLineNo(), $child->nodeName),
                    1787097643
                );
            }

            $pages[] = $this->parsePage($child);
        }

        if ($pages === []) {
            throw new \RuntimeException(
                sprintf('Line %d: the <site> describes no page, so there is nothing to import into it.', $site->getLineNo()),
                1787097644
            );
        }

        $contentRepositoryId = $site->getAttribute('contentRepository');
        $domain = null;

        if ($site->getAttribute('domain') !== '') {
            try {
                $domain = SiteDomain::fromString($site->getAttribute('domain'));
            } catch (\InvalidArgumentException $exception) {
                throw new \RuntimeException(sprintf('Line %d: %s', $site->getLineNo(), $exception->getMessage()), 1796500003, $exception);
            }
        }

        $optional = static fn (string $name): ?string => $site->getAttribute($name) === '' ? null : $site->getAttribute($name);

        if ($domain === null && ($optional('nodeType') ?? $optional('package') ?? $optional('title')) !== null) {
            throw new \RuntimeException(
                sprintf('Line %d: "nodeType", "package" and "title" say how to create the site, which only a <site> with a "domain" does.', $site->getLineNo()),
                1796500004
            );
        }

        return new ParsedSite(
            $siteNodeName,
            $contentRepositoryId === '' ? 'default' : $contentRepositoryId,
            self::parseDimension($site->getAttribute('dimension')),
            $pages,
            $site->getLineNo(),
            $domain,
            $optional('nodeType'),
            $optional('package'),
            $optional('title'),
            $redirects,
        );
    }

    /**
     * @return array<int,ParsedRedirect>
     */
    private function parseRedirects(\DOMElement $redirects): array
    {
        $parsed = [];
        $seen = [];

        foreach (self::elementChildrenOf($redirects) as $child) {
            if ($child->namespaceURI !== self::MANIFEST_NAMESPACE || $child->localName !== 'redirect') {
                throw new \RuntimeException(
                    sprintf('Line %d: <redirects> takes <redirect> children, got <%s>.', $child->getLineNo(), $child->nodeName),
                    1796500041
                );
            }

            self::requireNoElementChildren($child);
            $line = $child->getLineNo();
            $from = $child->getAttribute('from');

            if (!str_starts_with($from, '/')) {
                throw new \RuntimeException(
                    sprintf('Line %d: a <redirect> needs a "from" path starting with "/", got "%s".', $line, $from),
                    1796500042
                );
            }

            // The redirect handler matches paths without their slashes at either end, so "/a/" and
            // "/a" are one source, and the second would silently replace the first.
            $key = trim($from, '/');

            if (isset($seen[$key])) {
                throw new \RuntimeException(
                    sprintf('Line %d: "%s" is already redirected on line %d.', $line, $from, $seen[$key]),
                    1796500043
                );
            }

            $seen[$key] = $line;
            $targets = array_filter([
                ParsedRedirect::NODE => $child->getAttribute('node'),
                ParsedRedirect::ASSET => $child->getAttribute('asset'),
                ParsedRedirect::URL => $child->getAttribute('url'),
            ], static fn (string $value): bool => $value !== '');

            if (count($targets) !== 1) {
                throw new \RuntimeException(
                    sprintf('Line %d: a <redirect> needs exactly one target: "node", "asset" or "url".', $line),
                    1796500044
                );
            }

            $kind = (string)array_key_first($targets);
            $target = (string)reset($targets);
            $format = $child->getAttribute('format') === '' ? null : $child->getAttribute('format');

            if ($format !== null && $kind !== ParsedRedirect::NODE) {
                throw new \RuntimeException(
                    sprintf('Line %d: "format" is for a "node" target.', $line),
                    1796500045
                );
            }

            $status = $child->getAttribute('status') === '' ? 301 : (int)$child->getAttribute('status');

            if (!in_array($status, [301, 302, 303, 307, 308], true)) {
                throw new \RuntimeException(
                    sprintf('Line %d: "status" is a redirect status (301, 302, 303, 307 or 308), got "%s".', $line, $child->getAttribute('status')),
                    1796500046
                );
            }

            $parsed[] = new ParsedRedirect($from, $kind, $target, $format, $status, $line);
        }

        return $parsed;
    }

    private function parsePage(\DOMElement $page): ParsedPage
    {
        $path = $page->getAttribute('path');
        $node = $page->getAttribute('node');

        if (($path === '') === ($node === '')) {
            throw new \RuntimeException(
                sprintf('Line %d: a <page> needs either a "path" attribute, "/" for the site node itself, or a "node" attribute with a node aggregate id, not both.', $page->getLineNo()),
                1787097631
            );
        }

        $children = self::elementChildrenOf($page);

        if (count($children) !== 1) {
            throw new \RuntimeException(
                sprintf('Line %d: a <page> holds exactly one document element, got %d.', $page->getLineNo(), count($children)),
                1787097632
            );
        }

        return new ParsedPage(
            $path === '' ? new PageNode($node) : new PagePath($path),
            $this->parseNode($children[0]),
            $page->getLineNo()
        );
    }

    private function parseNode(\DOMElement $element): ParsedNode
    {
        $nodeTypeName = self::nodeTypeNameOf($element);
        $tetheredName = null;
        $nodeAggregateId = null;
        $hidden = false;
        $prune = false;
        $references = [];
        $referenceLines = [];
        $properties = [];
        $propertySources = [];

        foreach ($element->attributes ?? [] as $attribute) {
            /** @var \DOMAttr $attribute */
            if ($attribute->namespaceURI === self::MANIFEST_NAMESPACE) {
                match ($attribute->localName) {
                    'name' => $tetheredName = $attribute->value,
                    'id' => $nodeAggregateId = $attribute->value,
                    'hidden' => $hidden = self::parseBoolean($attribute, $element, 1796500030),
                    'prune' => $prune = self::parseBoolean($attribute, $element, 1796500032),
                    default => throw new \RuntimeException(
                        sprintf('Line %d: <%s> does not take the manifest attribute "%s".', $element->getLineNo(), $element->nodeName, $attribute->localName),
                        1787097633
                    ),
                };
                continue;
            }

            // A namespaced attribute that is neither crm: nor plain is a mistake worth naming: it
            // would otherwise be read as a property under its local name and land somewhere odd.
            if ($attribute->namespaceURI !== null && !self::isXmlnsDeclaration($attribute)) {
                throw new \RuntimeException(
                    sprintf('Line %d: the attribute "%s" on <%s> is in a namespace this format does not use.', $element->getLineNo(), $attribute->nodeName, $element->nodeName),
                    1787097634
                );
            }

            if (self::isXmlnsDeclaration($attribute)) {
                continue;
            }

            $properties[$attribute->localName] = $attribute->value;
            $propertySources[$attribute->localName] = sprintf('the attribute on line %d', $element->getLineNo());
        }

        $children = [];

        foreach (self::elementChildrenOf($element) as $child) {
            // Unqualified is a property; a namespace means a node type.
            if ($child->namespaceURI === null) {
                $propertyName = (string)$child->localName;

                if (isset($propertySources[$propertyName])) {
                    throw new \RuntimeException(
                        sprintf('Line %d: the property "%s" is already set by %s. Set it once, either way.', $child->getLineNo(), $propertyName, $propertySources[$propertyName]),
                        1787097635
                    );
                }

                $properties[$propertyName] = self::innerXmlOf($child);
                $propertySources[$propertyName] = sprintf('the element on line %d', $child->getLineNo());
                continue;
            }

            if ($child->namespaceURI === self::MANIFEST_NAMESPACE && $child->localName === 'reference') {
                $referenceName = $child->getAttribute('name');

                if ($referenceName === '') {
                    throw new \RuntimeException(
                        sprintf('Line %d: a <reference> needs a "name" attribute naming the reference.', $child->getLineNo()),
                        1796400001
                    );
                }

                // Two blocks for one reference would leave a precedence rule to decide which
                // targets it gets, and a silent winner is how an edit gets ignored.
                if (isset($referenceLines[$referenceName])) {
                    throw new \RuntimeException(
                        sprintf('Line %d: the reference "%s" is already set on line %d. List all its targets in one <reference>.', $child->getLineNo(), $referenceName, $referenceLines[$referenceName]),
                        1796400002
                    );
                }

                self::requireNoElementChildren($child);
                $referenceLines[$referenceName] = $child->getLineNo();
                $references[$referenceName] = array_values(array_filter(preg_split('/\s+/', trim($child->getAttribute('nodes'))) ?: [], static fn (string $id): bool => $id !== ''));
                continue;
            }

            if ($child->namespaceURI === self::MANIFEST_NAMESPACE) {
                throw new \RuntimeException(
                    sprintf('Line %d: <%s> is not allowed inside a node.', $child->getLineNo(), $child->nodeName),
                    1787097636
                );
            }

            $children[] = $this->parseNode($child);
        }

        self::requireNoLooseText($element);

        return new ParsedNode($nodeTypeName, $tetheredName, $properties, $children, $element->getLineNo(), $nodeAggregateId, $references, $hidden, $prune);
    }

    private static function parseBoolean(\DOMAttr $attribute, \DOMElement $element, int $code): bool
    {
        return match ($attribute->value) {
            'true' => true,
            'false' => false,
            default => throw new \RuntimeException(
                sprintf('Line %d: crm:%s on <%s> is "%s"; it takes "true" or "false".', $element->getLineNo(), $attribute->localName, $element->nodeName, $attribute->value),
                $code
            ),
        };
    }

    private static function requireNoElementChildren(\DOMElement $element): void
    {
        if (self::elementChildrenOf($element) !== [] || trim($element->textContent) !== '') {
            throw new \RuntimeException(
                sprintf('Line %d: a <%s> says everything in its attributes and holds nothing.', $element->getLineNo(), $element->localName),
                1796400003
            );
        }
    }

    /**
     * The node type name an element stands for: its namespace is the package key, its local name the
     * rest.
     */
    private static function nodeTypeNameOf(\DOMElement $element): string
    {
        // Reachable at the one position where a node is expected but an unqualified element is not a
        // property: the document inside a <page>.
        if ($element->namespaceURI === null) {
            throw new \RuntimeException(
                sprintf('Line %d: <%s> is in no namespace, so it reads as a property rather than a node. A node needs its package key as the element namespace.', $element->getLineNo(), $element->nodeName),
                1787097637
            );
        }

        if (preg_match(self::PACKAGE_KEY_PATTERN, $element->namespaceURI) !== 1) {
            throw new \RuntimeException(
                sprintf('Line %d: the namespace "%s" of <%s> is not a package key, so no node type can be resolved for it.', $element->getLineNo(), $element->namespaceURI, $element->nodeName),
                1787097638
            );
        }

        return $element->namespaceURI . ':' . $element->localName;
    }

    /**
     * Text between elements is whitespace in a hand-indented file, and a mistake otherwise —
     * most likely a property value written as element content instead of into a property element,
     * where it would be silently dropped.
     *
     * A CDATA section arrives as a DOMText, both because DOMCdataSection extends it and because
     * LIBXML_NOCDATA folds the two together on load.
     */
    private static function requireNoLooseText(\DOMElement $element): void
    {
        foreach ($element->childNodes as $child) {
            if (!$child instanceof \DOMText) {
                continue;
            }

            if (trim($child->textContent) !== '') {
                throw new \RuntimeException(
                    sprintf('Line %d: <%s> has text content ("%s"). A property value belongs in an attribute or a property element.', $element->getLineNo(), $element->nodeName, self::shorten(trim($child->textContent))),
                    1787097639
                );
            }
        }
    }

    /**
     * The markup inside a property element, serialized as written.
     *
     * Child elements are in no namespace — the manifest declares no default namespace — so they
     * serialize as the plain HTML they are, without a namespace declaration being added.
     */
    private static function innerXmlOf(\DOMElement $element): string
    {
        $document = $element->ownerDocument;
        $inner = '';

        foreach ($element->childNodes as $child) {
            $inner .= $document?->saveXML($child) ?? '';
        }

        // A property element written across lines for legibility should not carry the indentation
        // into the property, but inner whitespace is content and stays.
        return trim($inner);
    }

    /**
     * @return array<string,string>
     */
    private static function parseDimension(string $dimension): array
    {
        if (trim($dimension) === '') {
            return [];
        }

        $dimensionSpacePoint = [];

        foreach (explode(',', $dimension) as $pair) {
            if (!str_contains($pair, '=')) {
                throw new \RuntimeException(
                    sprintf('The dimension "%s" has to be written as name=value, separated by commas for more than one.', $dimension),
                    1787097640
                );
            }

            [$name, $value] = explode('=', $pair, 2);
            $dimensionSpacePoint[trim($name)] = trim($value);
        }

        return $dimensionSpacePoint;
    }

    /**
     * @return array<int,\DOMElement>
     */
    private static function elementChildrenOf(\DOMElement $element): array
    {
        $children = [];

        foreach ($element->childNodes as $child) {
            if ($child instanceof \DOMElement) {
                $children[] = $child;
            }
        }

        return $children;
    }

    /**
     * A namespace declaration reaches the attribute list like any other attribute, but declares
     * rather than sets something.
     */
    private static function isXmlnsDeclaration(\DOMAttr $attribute): bool
    {
        return $attribute->namespaceURI === 'http://www.w3.org/2000/xmlns/' || $attribute->nodeName === 'xmlns';
    }

    /**
     * @param array<int,\LibXMLError> $errors
     */
    private static function describe(array $errors): string
    {
        $messages = [];

        foreach ($errors as $error) {
            $messages[] = sprintf('line %d: %s', $error->line, trim($error->message));
        }

        return $messages === [] ? 'no further detail available' : implode('; ', $messages);
    }

    private static function shorten(string $text): string
    {
        return mb_strlen($text) > 40 ? mb_substr($text, 0, 39) . '…' : $text;
    }
}
