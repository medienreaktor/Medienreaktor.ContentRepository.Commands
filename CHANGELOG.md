# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [0.11.0] - 2026-12-15

### Changed

- `cr:importxml` writes only what differs from the file. Content that already is what the file
  describes stays: it is compared by position, a differing node is replaced where it stands, and
  an insertion or removal rewrites only what lies between the unchanged children before and after
  it. Properties, references and hiding of matched nodes are written only where they differ.
  Importing an unchanged file writes no events, so it no longer marks every page it describes as
  changed for search indexing, content audits and caches. The summary reports kept nodes and
  unchanged properties and references.

### Added

- Setting `Medienreaktor.ContentRepository.Commands.import.derivedProperties`: properties other code
  computes, per node type, which an import neither compares nor clears.

## [0.10.0] - 2026-12-15

### Added

- `crm:hidden="true"` on a node hides it (the Neos UI's "hide") in the file's dimension space point
  and its specializations. Like properties, it is part of what the file says: a matched node without
  it is shown again. The `cr:importxml` summary reports hidden and shown nodes.
- `crm:prune="true"` on a document removes its child documents that the file does not list, in the
  file's dimension space point and its specializations. Documents are otherwise left alone.
- `<crm:redirects>` in a site: old URL paths and what they lead to now, a document by id (with an
  optional format), an asset of the file, or a URL. Written into `neos/redirecthandler` (suggested,
  not required) for the site's primary domain once the pages are imported; a path the site answers
  itself is left out.
- `collection` on `<crm:assets>` puts the imported assets into the media library collection of that
  title, created if there is none.

## [0.9.0] - 2026-12-02

### Added

- `domain` on `<crm:site>`: the site is found by its domain, then by its name (and given the domain),
  and created otherwise, from the new attributes `nodeType`, `package` and `title`. The domain is the
  one value that differs between servers, so a manifest moves to another server by replacing it.
- A reference target may be a URL: `/en/about` in the file's own site, `https://example.com/about`
  in the site with that domain. It is resolved the way Neos resolves a requested URL, so a manifest
  can point at documents it did not create without naming their database ids.
- The `cr:importxml` summary reports created sites and added domains.

### Changed

- **Requires `neos/neos`**, for sites, domains and URL resolution. Every Neos installation has it.

## [0.8.0] - 2026-12-02

### Added

- A document inside a document is created under it if it is not there, and matched otherwise. It is
  found by `crm:id`, which it therefore requires: the node aggregate id it is created with, and the
  one links point at. A document the file does not mention is left alone, and none is ever moved.
- `crm:id` on any node sets the node aggregate id it is created with.
- `<crm:reference name="…" nodes="id id …"/>` inside a node sets a reference. References are applied
  once the whole tree exists, so a target may be written further down; an empty `nodes` clears one.
  A matched node's references are brought to exactly what the file says, like its properties.
- A matched document the file's dimension reaches only through fallback gets a variant there first,
  so its properties are written in that dimension and not in the one it falls back to.
- `caption` on `<crm:asset href="…">`, written on import like the title.
- The `cr:importxml` summary counts created documents, created variants and set references.
- `cr:exportxsd` emits `crm:id` on every node element, `crm:reference` on node types with references,
  and `crm:document` as a child of every document type.

### Changed

- **Content is removed for the file's dimension space point and its specializations**
  (`allSpecializations`), no longer in every variant (`allVariants`). A peer variant, say a separate
  translation, survives an import, and so does the generalization a specialization falls back to. A
  site with one dimension value per manifest sees no difference. Import a general manifest before a
  special one: the general import puts its content into the specialization too, until the special
  import replaces it.
- **A reference written as an attribute or property element is an error**, pointing at
  `<crm:reference>`. It used to be a warning and skipped.

### Fixed

- `cr:exportxsd` no longer offers a multiple select box's options as an enumeration. Its value is a
  JSON array, which no single option matched, so every valid manifest setting one failed validation.

## [0.7.1] - 2026-12-02

### Changed

- The Composer package no longer ships the tests, the CI workflow and the tool configuration.
- Development accepts PHPUnit 13 beside 11.5; the code is analysed at PHPStan level 8.

## [0.7.0] - 2026-09-29

### Added

- `<crm:page node="…">` addresses a document by its node aggregate id, as an alternative to `path`.
  A document created in the Neos UI has no node name, so no path reaches it.
- `<crm:asset identifier="…">` uses an asset already in the media library, as an alternative to
  `href`. This is how an image variant with an editor's crop is reused.
- The `cr:importxml` summary counts referenced assets separately from imported and reused ones.

## [0.6.1] - 2026-08-21

### Fixed

- `cr:exportxsd` no longer writes `elementFormDefault="unqualified"` on a generated schema. It is the
  XSD default, so stating it changed nothing and an IDE reported it as a redundant attribute value.

## [0.6.0] - 2026-08-21

### Added

- `cr:exportxsd`, which writes XML schemas for the installed node types so that an IDE validates a
  manifest and completes node types, properties and select box values as it is written. One schema
  per package that declares a non-abstract node type, plus `all.xsd` as an entry point for
  command line validation.
- A static manifest schema, shipped at `Schema/manifest.xsd`. It declares two substitution group
  heads — `crm:document` for document node types and `crm:content` for everything a content
  collection accepts — which the generated schemas enrol into, so it never needs regenerating.
- Manifests may carry assets and no site, seeding the media library and no content.

### Changed

- **The root element is `crm:manifest`**, holding one optional `crm:assets` and one optional
  `crm:site`. The asset list was previously `<seed:manifest>` nested inside a `<seed:site>` root,
  which implied assets were owned by a site; the Neos media library is global.
- **A property is an attribute or an unqualified child element.** The `prop:` namespace is gone.
  Unqualified means a property, a namespace means a node type.
- **A node type namespace is the bare package key**, `Acme.Site` rather than
  `https://acme.example/ns/nodetypes/Acme.Site`. The prefix remains arbitrary.
- **The manifest namespace is
  `https://medienreaktor.de/ns/contentrepository-commands/manifest`**, unversioned, conventionally
  prefixed `crm:`. It was `https://medienreaktor.de/ns/neos-seed/1.0`.
- **An import is now the whole truth about what its file describes.** A content collection the file
  does not mention is emptied, including a page element with no children at all, and a matched node
  has its whole property set written, so a property dropped from the file is unset rather than left
  behind. Previously the same file could produce different trees on two instances depending on what
  each held first. Node type defaults are deliberately not written for a matched node's unnamed
  properties, so a created node starts from its defaults and a matched one from nothing.
- Several `crm:assets` or `crm:site` blocks in one file are an error. Several `<seed:manifest>`
  blocks were previously merged silently, in any order.
- Error `1787097627` reports "neither assets nor a site" rather than "no page", a manifest with
  assets alone now being valid.
- `Xml\SeedXmlParser` is `Xml\ManifestXmlParser` and `Import\XmlSeedImporter` is
  `Import\XmlManifestImporter`. `ParsedManifest` is the new root value object, holding the assets and
  a nullable `ParsedSite`. `cr:importxml` keeps its name.

### Removed

- The `prop:` property namespace, and with it the `PROPERTY_NAMESPACE` constant.

## [0.5.1] - 2026-08-19

### Fixed

- The properties a seed file puts on a document are written. A document addressed by a page path is
  matched rather than created, and its own properties were being skipped along with it — which is
  how a site node's title, logo and favicons get seeded.

## [0.5.0] - 2026-08-19

### Added

- `cr:importxml`, which imports a whole content tree from a seed XML file rather than composing the
  primitives in a shell script, with `--dry-run` to check that the file reads before anything is
  written.

## [0.4.0] - 2026-08-19

### Added

- `cr:importasset`, which imports a file into the media library from a path or an `http(s)` URL and
  prints its identifier, so that a script can fill an asset property. `--reference` prints the whole
  property value instead of the bare identifier. Importing the same content twice returns the first
  asset rather than a copy.

## [0.3.0] - 2026-08-19

### Added

- `cr:removenodeaggregate`, with a selectable `nodeVariantSelectionStrategy`. This is a hard removal,
  which is not what the Neos UI does when an editor deletes a node.
- `cr:findnodeaggregate` and `cr:findchildnodeaggregates`, so that a script can locate the nodes it
  needs to act on. Both query the graph unfiltered, including nodes the UI has tagged as removed.
- Declared dependencies, PHP CodeSniffer and PHPStan, and CI across PHP 8.3, 8.4 and 8.5.

### Changed

- **stdout carries data, stderr carries everything else.** A command with a result writes it to
  stdout, one value per line and nothing else, so a caller can capture it without parsing. Progress
  and errors go to stderr.
- Every failure is reported as a single error line rather than a stack trace.

## [0.2.0] - 2026-04-16

### Fixed

- A property the node type declares as `DateTime` is read from its string form and passed on as a
  `DateTimeImmutable`, which the Content Repository accepts where it rejects a plain string.

## [0.1.0] - 2026-04-16

### Added

- `cr:createnodeaggregate` and `cr:setnodeproperties`, dispatching Content Repository commands from
  the CLI.

[Unreleased]: https://github.com/medienreaktor/Medienreaktor.ContentRepository.Commands/compare/0.11.0...HEAD
[0.11.0]: https://github.com/medienreaktor/Medienreaktor.ContentRepository.Commands/compare/0.10.0...0.11.0
[0.10.0]: https://github.com/medienreaktor/Medienreaktor.ContentRepository.Commands/compare/0.9.0...0.10.0
[0.9.0]: https://github.com/medienreaktor/Medienreaktor.ContentRepository.Commands/compare/0.8.0...0.9.0
[0.8.0]: https://github.com/medienreaktor/Medienreaktor.ContentRepository.Commands/compare/0.7.1...0.8.0
[0.7.1]: https://github.com/medienreaktor/Medienreaktor.ContentRepository.Commands/compare/0.7.0...0.7.1
[0.7.0]: https://github.com/medienreaktor/Medienreaktor.ContentRepository.Commands/compare/0.6.1...0.7.0
[0.6.1]: https://github.com/medienreaktor/Medienreaktor.ContentRepository.Commands/compare/0.6.0...0.6.1
[0.6.0]: https://github.com/medienreaktor/Medienreaktor.ContentRepository.Commands/compare/0.5.1...0.6.0
[0.5.1]: https://github.com/medienreaktor/Medienreaktor.ContentRepository.Commands/compare/0.5.0...0.5.1
[0.5.0]: https://github.com/medienreaktor/Medienreaktor.ContentRepository.Commands/compare/0.4.0...0.5.0
[0.4.0]: https://github.com/medienreaktor/Medienreaktor.ContentRepository.Commands/compare/0.3.0...0.4.0
[0.3.0]: https://github.com/medienreaktor/Medienreaktor.ContentRepository.Commands/compare/0.2.0...0.3.0
[0.2.0]: https://github.com/medienreaktor/Medienreaktor.ContentRepository.Commands/compare/0.1.0...0.2.0
[0.1.0]: https://github.com/medienreaktor/Medienreaktor.ContentRepository.Commands/releases/tag/0.1.0
