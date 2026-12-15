<?php

declare(strict_types=1);

namespace Medienreaktor\ContentRepository\Commands\Tests\Unit\Xml;

use Medienreaktor\ContentRepository\Commands\Xml\ManifestXmlParser;
use Medienreaktor\ContentRepository\Commands\Xml\PageNode;
use Medienreaktor\ContentRepository\Commands\Xml\PagePath;
use Medienreaktor\ContentRepository\Commands\Xml\ParsedAsset;
use Medienreaktor\ContentRepository\Commands\Xml\ParsedExistingAsset;
use Medienreaktor\ContentRepository\Commands\Xml\SiteDomain;
use PHPUnit\Framework\TestCase;

final class ManifestXmlParserTest extends TestCase
{
    private ManifestXmlParser $parser;

    protected function setUp(): void
    {
        $this->parser = new ManifestXmlParser();
    }

    public function testAManifestIsReadWithItsAssetsAndSite(): void
    {
        $manifest = $this->parser->parse($this->manifest(
            assets: '<crm:asset id="hero" href="images/hero.png" title="Hero"/>',
            content: '<Acme.Site:Content.Hero image="hero"/>'
        ));

        self::assertCount(1, $manifest->assets);

        $asset = $manifest->assets[0];

        self::assertInstanceOf(ParsedAsset::class, $asset);
        self::assertSame('hero', $asset->id);
        self::assertSame('images/hero.png', $asset->href);
        self::assertSame('Hero', $asset->title);

        $site = $manifest->site;

        self::assertNotNull($site);
        self::assertSame('site', $site->siteNodeName);
        self::assertSame('default', $site->contentRepositoryId);
        self::assertSame(['language' => 'de'], $site->dimensionSpacePoint);

        self::assertCount(1, $site->pages);
        self::assertEquals(new PagePath('/'), $site->pages[0]->address);
        self::assertSame('Acme.Site:Document.Page', $site->pages[0]->document->nodeTypeName);
        self::assertSame('Acme.Site:Content.Hero', $site->pages[0]->document->children[0]->nodeTypeName);
        self::assertSame(['image' => 'hero'], $site->pages[0]->document->children[0]->properties);
    }

    /**
     * The media library is global, so a manifest that only fills it is a legitimate thing to write.
     */
    public function testAManifestMayCarryAssetsAndNoSite(): void
    {
        $xml = <<<'XML'
        <?xml version="1.0" encoding="UTF-8"?>
        <crm:manifest xmlns:crm="https://medienreaktor.de/ns/contentrepository-commands/manifest">
          <crm:assets>
            <crm:asset id="hero" href="images/hero.png"/>
          </crm:assets>
        </crm:manifest>
        XML;

        $manifest = $this->parser->parse($xml);

        self::assertNull($manifest->site);
        self::assertCount(1, $manifest->assets);
    }

    public function testAManifestWithNeitherAssetsNorASiteIsRejected(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('describes neither assets nor a site');

        $this->parser->parse(
            '<?xml version="1.0"?><crm:manifest xmlns:crm="https://medienreaktor.de/ns/contentrepository-commands/manifest"/>'
        );
    }

    public function testASecondAssetsBlockIsRejected(): void
    {
        $xml = <<<'XML'
        <?xml version="1.0" encoding="UTF-8"?>
        <crm:manifest xmlns:crm="https://medienreaktor.de/ns/contentrepository-commands/manifest">
          <crm:assets><crm:asset id="a" href="a.png"/></crm:assets>
          <crm:assets><crm:asset id="b" href="b.png"/></crm:assets>
        </crm:manifest>
        XML;

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('takes one <assets> block');

        $this->parser->parse($xml);
    }

    public function testASecondSiteIsRejected(): void
    {
        $xml = <<<'XML'
        <?xml version="1.0" encoding="UTF-8"?>
        <crm:manifest xmlns:crm="https://medienreaktor.de/ns/contentrepository-commands/manifest"
                      xmlns:Acme.Site="Acme.Site">
          <crm:site name="one"><crm:page path="/"><Acme.Site:Document.Page/></crm:page></crm:site>
          <crm:site name="two"><crm:page path="/"><Acme.Site:Document.Page/></crm:page></crm:site>
        </crm:manifest>
        XML;

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('describes one <site>');

        $this->parser->parse($xml);
    }

    /**
     * The package key comes out of the namespace URI, so a file that spells the prefix differently
     * is the same document — which is what XML says it is, and what lets a formatter rewrite one.
     */
    public function testThePrefixIsCosmeticAndTheUriIsThePackageKey(): void
    {
        $xml = <<<'XML'
        <?xml version="1.0" encoding="UTF-8"?>
        <crm:manifest xmlns:crm="https://medienreaktor.de/ns/contentrepository-commands/manifest"
                      xmlns:ns0="Acme.Site">
          <crm:site name="site">
            <crm:page path="/"><ns0:Document.Page/></crm:page>
          </crm:site>
        </crm:manifest>
        XML;

        self::assertSame(
            'Acme.Site:Document.Page',
            $this->parser->parse($xml)->site?->pages[0]->document->nodeTypeName
        );
    }

    public function testANamespaceThatIsNotAPackageKeyIsRejected(): void
    {
        $xml = <<<'XML'
        <?xml version="1.0" encoding="UTF-8"?>
        <crm:manifest xmlns:crm="https://medienreaktor.de/ns/contentrepository-commands/manifest"
                      xmlns:x="https://acme.example/something-else">
          <crm:site name="site">
            <crm:page path="/"><x:Document.Page/></crm:page>
          </crm:site>
        </crm:manifest>
        XML;

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('is not a package key');

        $this->parser->parse($xml);
    }

    /**
     * A document has to be a node, and an unqualified element is a property — so the one place a
     * property cannot stand is where a document belongs.
     */
    public function testAnUnqualifiedDocumentElementIsRejected(): void
    {
        $xml = <<<'XML'
        <?xml version="1.0" encoding="UTF-8"?>
        <crm:manifest xmlns:crm="https://medienreaktor.de/ns/contentrepository-commands/manifest">
          <crm:site name="site">
            <crm:page path="/"><Document.Page/></crm:page>
          </crm:site>
        </crm:manifest>
        XML;

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('is in no namespace, so it reads as a property rather than a node');

        $this->parser->parse($xml);
    }

    /**
     * A property is an attribute or an unqualified element, and both arrive in the same place.
     */
    public function testAPropertyElementAndAnAttributeAreEquivalent(): void
    {
        $asAttribute = $this->parser->parse($this->manifest(content: '<Acme.Site:Content.Text text="plain"/>'));
        $asElement = $this->parser->parse($this->manifest(content: '<Acme.Site:Content.Text><text>plain</text></Acme.Site:Content.Text>'));

        self::assertSame(
            $asAttribute->site?->pages[0]->document->children[0]->properties,
            $asElement->site?->pages[0]->document->children[0]->properties
        );
    }

    /**
     * The point of the element form: markup survives as written, without the escaping an attribute
     * would need.
     */
    public function testMarkupInsideAPropertyElementIsKept(): void
    {
        $manifest = $this->parser->parse($this->manifest(
            content: '<Acme.Site:Content.Hero><title>Example <span class="hl">headline.</span></title></Acme.Site:Content.Hero>'
        ));

        self::assertSame(
            'Example <span class="hl">headline.</span>',
            $manifest->site?->pages[0]->document->children[0]->properties['title']
        );
    }

    public function testIndentationAroundAPropertyElementIsNotPartOfTheValue(): void
    {
        $manifest = $this->parser->parse($this->manifest(
            content: "<Acme.Site:Content.Text>\n      <text>\n        <p>Copy.</p>\n      </text>\n    </Acme.Site:Content.Text>"
        ));

        self::assertSame('<p>Copy.</p>', $manifest->site?->pages[0]->document->children[0]->properties['text']);
    }

    /**
     * A silent winner is how an edit gets ignored, so setting a property twice stops the import.
     */
    public function testAPropertySetTwiceIsRejectedRatherThanResolved(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('the property "title" is already set by the attribute on line');

        $this->parser->parse($this->manifest(
            content: '<Acme.Site:Content.Hero title="one"><title>two</title></Acme.Site:Content.Hero>'
        ));
    }

    public function testTextContentIsRejectedBecauseItWouldBeDropped(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('has text content ("stray copy")');

        $this->parser->parse($this->manifest(content: '<Acme.Site:Content.Text>stray copy</Acme.Site:Content.Text>'));
    }

    public function testATetheredNameIsReadFromTheManifestNamespace(): void
    {
        $manifest = $this->parser->parse($this->manifest(
            content: '<Acme.Site:Content.Columns><Neos.Neos:ContentCollection crm:name="column1"/></Acme.Site:Content.Columns>'
        ));

        $columns = $manifest->site?->pages[0]->document->children[0];

        self::assertNotNull($columns);
        self::assertSame('column1', $columns->children[0]->tetheredName);
        self::assertSame('Neos.Neos:ContentCollection', $columns->children[0]->nodeTypeName);
    }

    public function testAnUnknownManifestAttributeIsRejected(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('does not take the manifest attribute "mode"');

        $this->parser->parse($this->manifest(content: '<Acme.Site:Content.Hero crm:mode="replace"/>'));
    }

    public function testAnAssetIdUsedTwiceIsRejected(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('the asset id "hero" is already used on line');

        $this->parser->parse($this->manifest(
            assets: '<crm:asset id="hero" href="a.png"/><crm:asset id="hero" href="b.png"/>',
            content: '<Acme.Site:Content.Hero/>'
        ));
    }

    public function testAnAssetWithoutAnIdIsRejected(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('an <asset> needs an "id" attribute');

        $this->parser->parse($this->manifest(assets: '<crm:asset href="hero.png"/>', content: '<Acme.Site:Content.Hero/>'));
    }

    public function testAnAssetWithoutAnHrefOrIdentifierIsRejected(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('an <asset> needs either an "href" to import or an "identifier"');

        $this->parser->parse($this->manifest(assets: '<crm:asset id="hero"/>', content: '<Acme.Site:Content.Hero/>'));
    }

    public function testAnAssetWithBothAnHrefAndAnIdentifierIsRejected(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('not both');

        $this->parser->parse($this->manifest(
            assets: '<crm:asset id="hero" href="hero.png" identifier="8149ca7a-71da-4ff3-886e-dc0bd14fc3c2"/>',
            content: '<Acme.Site:Content.Hero/>'
        ));
    }

    /**
     * An image variant holds an editor's crop, which no file on disk reproduces, so reusing it means
     * naming it.
     */
    public function testAnAssetMayNameOneAlreadyInTheMediaLibrary(): void
    {
        $manifest = $this->parser->parse($this->manifest(
            assets: '<crm:asset id="hero" identifier="8149ca7a-71da-4ff3-886e-dc0bd14fc3c2"/>',
            content: '<Acme.Site:Content.Hero image="hero"/>'
        ));

        $asset = $manifest->assets[0];

        self::assertInstanceOf(ParsedExistingAsset::class, $asset);
        self::assertSame('hero', $asset->id);
        self::assertSame('8149ca7a-71da-4ff3-886e-dc0bd14fc3c2', $asset->identifier);
    }

    public function testAnExistingAssetTakesNoTitle(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('takes no "title"');

        $this->parser->parse($this->manifest(
            assets: '<crm:asset id="hero" identifier="8149ca7a-71da-4ff3-886e-dc0bd14fc3c2" title="Hero"/>',
            content: '<Acme.Site:Content.Hero/>'
        ));
    }

    public function testAnExistingAssetIdSharesTheIdsOfImportedOnes(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('the asset id "hero" is already used on line');

        $this->parser->parse($this->manifest(
            assets: '<crm:asset id="hero" href="a.png"/><crm:asset id="hero" identifier="8149ca7a-71da-4ff3-886e-dc0bd14fc3c2"/>',
            content: '<Acme.Site:Content.Hero/>'
        ));
    }

    public function testAPageHoldsExactlyOneDocument(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('a <page> holds exactly one document element, got 2');

        $this->parser->parse($this->manifestWithPage('<crm:page path="/"><Acme.Site:Document.Page/><Acme.Site:Document.Page/></crm:page>'));
    }

    public function testAPageNeedsAPathOrANode(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('a <page> needs either a "path" attribute');

        $this->parser->parse($this->manifestWithPage('<crm:page><Acme.Site:Document.Page/></crm:page>'));
    }

    /**
     * A document created in the Neos UI has no node name, so no path reaches it.
     */
    public function testAPageMayBeAddressedByNodeAggregateId(): void
    {
        $manifest = $this->parser->parse($this->manifestWithPage(
            '<crm:page node="5b83ed3f-202c-464a-8c8b-5b28e70c2889"><Acme.Site:Document.Page/></crm:page>'
        ));

        self::assertEquals(new PageNode('5b83ed3f-202c-464a-8c8b-5b28e70c2889'), $manifest->site?->pages[0]->address);
    }

    public function testAPageWithBothAPathAndANodeIsRejected(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('not both');

        $this->parser->parse($this->manifestWithPage(
            '<crm:page path="/" node="5b83ed3f-202c-464a-8c8b-5b28e70c2889"><Acme.Site:Document.Page/></crm:page>'
        ));
    }

    public function testASiteNeedsAName(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('needs a "name" attribute');

        $xml = <<<'XML'
        <?xml version="1.0" encoding="UTF-8"?>
        <crm:manifest xmlns:crm="https://medienreaktor.de/ns/contentrepository-commands/manifest"
                      xmlns:Acme.Site="Acme.Site">
          <crm:site><crm:page path="/"><Acme.Site:Document.Page/></crm:page></crm:site>
        </crm:manifest>
        XML;

        $this->parser->parse($xml);
    }

    public function testASiteWithoutPagesIsRejected(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('describes no page');

        $xml = <<<'XML'
        <?xml version="1.0" encoding="UTF-8"?>
        <crm:manifest xmlns:crm="https://medienreaktor.de/ns/contentrepository-commands/manifest">
          <crm:site name="site"/>
        </crm:manifest>
        XML;

        $this->parser->parse($xml);
    }

    public function testTheRootHasToBeAManifest(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('has to have a <manifest> root element');

        $this->parser->parse('<?xml version="1.0"?><manifest name="site"/>');
    }

    public function testMalformedXmlIsReportedWithItsLine(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('not well-formed');

        $this->parser->parse(
            "<?xml version=\"1.0\"?>\n<crm:manifest xmlns:crm=\"https://medienreaktor.de/ns/contentrepository-commands/manifest\">\n<unclosed>\n</crm:manifest>"
        );
    }

    public function testADimensionIsReadAsNameValuePairs(): void
    {
        $xml = <<<'XML'
        <?xml version="1.0" encoding="UTF-8"?>
        <crm:manifest xmlns:crm="https://medienreaktor.de/ns/contentrepository-commands/manifest"
                      xmlns:Acme.Site="Acme.Site">
          <crm:site name="site" dimension="language=de, market=eu">
            <crm:page path="/"><Acme.Site:Document.Page/></crm:page>
          </crm:site>
        </crm:manifest>
        XML;

        self::assertSame(
            ['language' => 'de', 'market' => 'eu'],
            $this->parser->parse($xml)->site?->dimensionSpacePoint
        );
    }

    public function testAnUnreadableDimensionIsRejected(): void
    {
        $xml = <<<'XML'
        <?xml version="1.0" encoding="UTF-8"?>
        <crm:manifest xmlns:crm="https://medienreaktor.de/ns/contentrepository-commands/manifest"
                      xmlns:Acme.Site="Acme.Site">
          <crm:site name="site" dimension="de">
            <crm:page path="/"><Acme.Site:Document.Page/></crm:page>
          </crm:site>
        </crm:manifest>
        XML;

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('has to be written as name=value');

        $this->parser->parse($xml);
    }

    public function testACommentIsNotContent(): void
    {
        $manifest = $this->parser->parse($this->manifest(content: '<!-- why this block is here --><Acme.Site:Content.Hero/>'));

        self::assertCount(1, $manifest->site?->pages[0]->document->children ?? []);
    }

    /**
     * Nesting is how the tree is written, so it has to survive to arbitrary depth.
     */
    public function testNestingIsPreserved(): void
    {
        $manifest = $this->parser->parse($this->manifest(
            content: '<Acme.Site:Content.Grid><Acme.Site:Content.Grid.Cell><Acme.Site:Content.Teaser number="01"/></Acme.Site:Content.Grid.Cell></Acme.Site:Content.Grid>'
        ));

        $grid = $manifest->site?->pages[0]->document->children[0];

        self::assertNotNull($grid);

        $cell = $grid->children[0];

        self::assertSame('Acme.Site:Content.Grid', $grid->nodeTypeName);
        self::assertSame('Acme.Site:Content.Grid.Cell', $cell->nodeTypeName);
        self::assertSame('Acme.Site:Content.Teaser', $cell->children[0]->nodeTypeName);
        self::assertSame(['number' => '01'], $cell->children[0]->properties);
    }

    public function testCrmIdAndReferencesAreReadOffANode(): void
    {
        $manifest = $this->parser->parse($this->manifest(
            '<Acme.Site:Document.Page crm:id="post-1" title="Post">
               <crm:reference name="categories" nodes=" cat-1
                 cat-2 "/>
               <crm:reference name="related" nodes=""/>
               <Acme.Site:Content.Text crm:id="text-1" text="Hi"/>
             </Acme.Site:Document.Page>'
        ));

        $child = $manifest->site?->pages[0]->document->children[0];

        self::assertNotNull($child);
        self::assertSame('post-1', $child->nodeAggregateId);
        self::assertSame(['categories' => ['cat-1', 'cat-2'], 'related' => []], $child->references);
        self::assertSame(['title' => 'Post'], $child->properties);
        self::assertCount(1, $child->children);
        self::assertSame('text-1', $child->children[0]->nodeAggregateId);
    }

    public function testCrmHiddenIsReadOffANodeAndDefaultsToShown(): void
    {
        $manifest = $this->parser->parse($this->manifest(
            '<Acme.Site:Document.Page crm:id="draft-1" crm:hidden="true" title="Draft">
               <Acme.Site:Content.Text crm:hidden="false" text="Hi"/>
               <Acme.Site:Content.Text text="Ho"/>
             </Acme.Site:Document.Page>'
        ));

        $child = $manifest->site?->pages[0]->document->children[0];

        self::assertNotNull($child);
        self::assertTrue($child->hidden);
        self::assertSame(['title' => 'Draft'], $child->properties);
        self::assertFalse($child->children[0]->hidden);
        self::assertFalse($child->children[1]->hidden);
    }

    public function testAssetsMayNameACollection(): void
    {
        $manifest = $this->parser->parse('<crm:manifest xmlns:crm="https://medienreaktor.de/ns/contentrepository-commands/manifest">
            <crm:assets collection="Blog"><crm:asset id="a" href="a.png"/></crm:assets>
        </crm:manifest>');

        self::assertSame('Blog', $manifest->assetCollection);
        self::assertNull($this->parser->parse($this->manifest('<Acme.Site:Content.Text text="x"/>'))->assetCollection);
    }

    public function testCrmPruneIsReadOffANode(): void
    {
        $manifest = $this->parser->parse($this->manifest('<Acme.Site:Document.Page crm:id="blog" crm:prune="true" title="Blog"/>'));

        $page = $manifest->site?->pages[0];

        self::assertNotNull($page);
        self::assertTrue($page->document->children[0]->prune);
        self::assertFalse($page->document->prune);
    }

    public function testCrmPruneTakesOnlyTrueOrFalse(): void
    {
        $this->expectExceptionCode(1796500032);

        $this->parser->parse($this->manifest('<Acme.Site:Document.Page crm:id="blog" crm:prune="1" title="Blog"/>'));
    }

    public function testCrmHiddenTakesOnlyTrueOrFalse(): void
    {
        $this->expectExceptionCode(1796500030);

        $this->parser->parse($this->manifest('<Acme.Site:Content.Text crm:hidden="yes" text="Hi"/>'));
    }

    public function testAReferenceSetTwiceIsAnError(): void
    {
        $this->expectExceptionCode(1796400002);

        $this->parser->parse($this->manifest(
            '<Acme.Site:Content.Teaser><crm:reference name="a" nodes="x"/><crm:reference name="a" nodes="y"/></Acme.Site:Content.Teaser>'
        ));
    }

    public function testAReferenceWithoutANameIsAnError(): void
    {
        $this->expectExceptionCode(1796400001);

        $this->parser->parse($this->manifest('<Acme.Site:Content.Teaser><crm:reference nodes="x"/></Acme.Site:Content.Teaser>'));
    }

    public function testAReferenceHoldsNothing(): void
    {
        $this->expectExceptionCode(1796400003);

        $this->parser->parse($this->manifest('<Acme.Site:Content.Teaser><crm:reference name="a">x</crm:reference></Acme.Site:Content.Teaser>'));
    }

    public function testAnAssetCarriesACaption(): void
    {
        $manifest = $this->parser->parse($this->manifest(
            content: '',
            assets: '<crm:asset id="hero" href="hero.png" caption="Foto: SWK"/>'
        ));

        $asset = $manifest->assets[0];

        self::assertInstanceOf(ParsedAsset::class, $asset);
        self::assertSame('Foto: SWK', $asset->caption);
    }

    public function testAnExistingAssetTakesNoCaption(): void
    {
        $this->expectExceptionCode(1787097691);

        $this->parser->parse($this->manifest(content: '', assets: '<crm:asset id="hero" identifier="abc" caption="x"/>'));
    }

    public function testASiteWithADomainSaysHowToCreateIt(): void
    {
        $manifest = $this->parser->parse($this->wrap(
            '<crm:site name="blog" domain="https://blog.example.com" nodeType="Acme.Site:Document.Homepage" package="Acme.Site" title="Blog">
               <crm:page path="/"><Acme.Site:Document.Homepage/></crm:page>
             </crm:site>'
        ));

        $site = $manifest->site;

        self::assertNotNull($site);
        self::assertEquals(new SiteDomain('blog.example.com', 'https'), $site->domain);
        self::assertSame('Acme.Site:Document.Homepage', $site->nodeTypeName);
        self::assertSame('Acme.Site', $site->packageKey);
        self::assertSame('Blog', $site->title);
    }

    public function testASiteWithoutADomainCannotBeCreated(): void
    {
        $this->expectExceptionCode(1796500004);

        $this->parser->parse($this->wrap(
            '<crm:site name="blog" nodeType="Acme.Site:Document.Homepage"><crm:page path="/"><Acme.Site:Document.Homepage/></crm:page></crm:site>'
        ));
    }

    public function testADomainWithAPathIsAnError(): void
    {
        $this->expectExceptionCode(1796500003);

        $this->parser->parse($this->wrap(
            '<crm:site name="blog" domain="https://example.com/blog"><crm:page path="/"><Acme.Site:Document.Homepage/></crm:page></crm:site>'
        ));
    }

    public function testReferencesMayNameTheirTargetsByUrl(): void
    {
        $manifest = $this->parser->parse($this->manifest(
            '<Acme.Site:Content.Teaser><crm:reference name="parent" nodes="/ /en/about https://example.com/imprint post-1"/></Acme.Site:Content.Teaser>'
        ));

        $teaser = $manifest->site?->pages[0]->document->children[0];

        self::assertNotNull($teaser);
        self::assertSame(['parent' => ['/', '/en/about', 'https://example.com/imprint', 'post-1']], $teaser->references);
    }

    public function testRedirectsAreReadOffTheSite(): void
    {
        $manifest = $this->parser->parse($this->wrap(
            '<crm:site name="blog"><crm:page path="/"><Acme.Site:Document.Page.Homepage/></crm:page>
               <crm:redirects>
                 <crm:redirect from="/old/" node="post-1"/>
                 <crm:redirect from="/old/feed/" node="feed" format="xml" status="302"/>
                 <crm:redirect from="/a.pdf" asset="file-a"/>
                 <crm:redirect from="/imprint" url="https://example.com/imprint"/>
               </crm:redirects>
             </crm:site>'
        ));

        $redirects = $manifest->site->redirects ?? [];

        self::assertCount(4, $redirects);
        self::assertSame(['/old/', 'node', 'post-1', null, 301], [$redirects[0]->from, $redirects[0]->kind, $redirects[0]->target, $redirects[0]->format, $redirects[0]->status]);
        self::assertSame(['node', 'xml', 302], [$redirects[1]->kind, $redirects[1]->format, $redirects[1]->status]);
        self::assertSame(['asset', 'file-a'], [$redirects[2]->kind, $redirects[2]->target]);
        self::assertSame(['url', 'https://example.com/imprint'], [$redirects[3]->kind, $redirects[3]->target]);
    }

    /**
     * @return array<string,array{string,int}>
     */
    public static function invalidRedirects(): array
    {
        return [
            'no target' => ['<crm:redirect from="/a"/>', 1796500044],
            'two targets' => ['<crm:redirect from="/a" node="x" url="/b"/>', 1796500044],
            'relative source' => ['<crm:redirect from="a" node="x"/>', 1796500042],
            'source twice' => ['<crm:redirect from="/a/" node="x"/><crm:redirect from="/a" node="y"/>', 1796500043],
            'format on a url' => ['<crm:redirect from="/a" url="/b" format="xml"/>', 1796500045],
            'not a redirect status' => ['<crm:redirect from="/a" node="x" status="200"/>', 1796500046],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidRedirects')]
    public function testAnInvalidRedirectIsAnError(string $redirects, int $code): void
    {
        $this->expectExceptionCode($code);

        $this->parser->parse($this->wrap(
            '<crm:site name="blog"><crm:page path="/"><Acme.Site:Document.Page.Homepage/></crm:page><crm:redirects>' . $redirects . '</crm:redirects></crm:site>'
        ));
    }

    private function manifest(string $content, string $assets = ''): string
    {
        return $this->wrap(
            ($assets === '' ? '' : sprintf('<crm:assets>%s</crm:assets>', $assets))
            . sprintf(
                '<crm:site name="site" contentRepository="default" dimension="language=de">
                   <crm:page path="/">
                     <Acme.Site:Document.Page>%s</Acme.Site:Document.Page>
                   </crm:page>
                 </crm:site>',
                $content
            )
        );
    }

    private function manifestWithPage(string $page): string
    {
        return $this->wrap(sprintf('<crm:site name="site">%s</crm:site>', $page));
    }

    private function wrap(string $body): string
    {
        return sprintf(
            '<?xml version="1.0" encoding="UTF-8"?>
            <crm:manifest xmlns:crm="https://medienreaktor.de/ns/contentrepository-commands/manifest"
                          xmlns:Acme.Site="Acme.Site"
                          xmlns:Neos.Neos="Neos.Neos">
              %s
            </crm:manifest>',
            $body
        );
    }
}
