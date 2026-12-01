<?php

declare(strict_types=1);

namespace haddowg\JsonApi\OpenApi\Metadata;

/**
 * Relation metadata that says whether a to-many identified by stored pairs reads its
 * pages through a closure, a `MorphToMany` declared with `queriedBy()`. Such a relation
 * renders its linkage only on its own endpoints, so the projector neither describes nor
 * shows `data` on its relationship object in a parent's document. Report it beside
 * {@see DeclaresIdentifiedMembers}, whose relationship endpoint parameters it keeps, and
 * every filter and sort the relation declares from
 * {@see RelationMetadataInterface::filters()} and {@see RelationMetadataInterface::sorts()}.
 *
 * A separate, opt-in contract, so an existing implementation keeps working untouched.
 */
interface DeclaresQueriedMembers extends RelationMetadataInterface
{
    /**
     * Whether the relation reads its pages through a closure. Report
     * {@see \haddowg\JsonApi\Resource\Field\MorphToMany::isQueried()} for a core
     * `MorphToMany`.
     */
    public function isQueried(): bool;
}
