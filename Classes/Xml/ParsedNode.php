<?php

declare(strict_types=1);

namespace Medienreaktor\ContentRepository\Commands\Xml;

/**
 * One node in a manifest, as written — not yet checked against a node type.
 *
 * Properties arrive as strings whatever their eventual type, because that is all XML carries; the
 * importer converts them once it knows the node type. $tetheredName is set only where the file
 * names a tethered node explicitly (crm:name), which is needed where a node type has more than one
 * tethered child and the target would otherwise be a guess.
 *
 * $nodeAggregateId is crm:id: the id a node is created with, and for a document inside a document
 * the id it is found by. $references are the crm:reference children, reference name => the node
 * aggregate ids it points at, in order; an empty list clears the reference.
 *
 * $hidden is crm:hidden: whether the node is disabled ("hidden" in the Neos UI) in the file's
 * dimension space point and its specializations. $prune is crm:prune on a document: its child
 * documents are exactly the ones the file lists, any other is removed.
 *
 * $line is the line the element starts on, so that a failure names a place in the file rather than
 * a position in a tree the author cannot see.
 */
final readonly class ParsedNode
{
    /**
     * @param array<string,string> $properties
     * @param array<int,self> $children
     * @param array<string,list<string>> $references
     */
    public function __construct(
        public string $nodeTypeName,
        public ?string $tetheredName,
        public array $properties,
        public array $children,
        public int $line,
        public ?string $nodeAggregateId = null,
        public array $references = [],
        public bool $hidden = false,
        public bool $prune = false,
    ) {
    }
}
