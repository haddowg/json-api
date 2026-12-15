<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Exception;

/**
 * Where an error about a relationship's linkage points: at the relationship in a
 * resource's `data.relationships`, or at `/data` when the linkage is the body of the
 * relationship's own endpoint, where no `relationships` member exists to point at.
 *
 * @internal
 */
trait LocatesRelationshipLinkage
{
    private bool $atRelationship = false;

    private function linkagePointer(string $relationshipName): string
    {
        return $this->atRelationship ? '/data' : "/data/relationships/$relationshipName";
    }
}
