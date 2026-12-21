<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\StaticAnalysis;

use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Schema\Relationship\IdentifiedMember;
use haddowg\JsonApi\Schema\Relationship\RelationshipLinkage;
use haddowg\JsonApi\Schema\Relationship\ToOneRelationshipLinkage;
use haddowg\JsonApi\Serializer\ToOneRelationshipLinkageInterface;

/**
 * Never executed. phpstan-hooks.neon analyses it with PHPStan's default settings, as a
 * consuming project would, so a host's linkage seam keeps accepting identifier-only
 * members for both cardinalities, with and without their targets.
 */
final class IdentifiedLinkageTypes implements ToOneRelationshipLinkageInterface
{
    /**
     * @param array<string, string> $keys related type => alternate key
     */
    public function __construct(private readonly array $keys) {}

    public function linkageForRelationship(mixed $model, RelationInterface $relation, JsonApiRequestInterface $request): ?RelationshipLinkage
    {
        $members = [];
        foreach ($this->keys as $type => $key) {
            $members[] = new IdentifiedMember($type, $key);
        }

        return $relation->isToMany() ? new RelationshipLinkage($members) : null;
    }

    public function toOneLinkageForRelationship(mixed $model, RelationInterface $relation, JsonApiRequestInterface $request): ?ToOneRelationshipLinkage
    {
        $type = $relation->relatedTypes()[0] ?? null;
        if ($type === null || !isset($this->keys[$type])) {
            return null;
        }

        $target = \is_object($model) ? $model : null;

        return ToOneRelationshipLinkage::identified(new IdentifiedMember($type, $this->keys[$type], $target));
    }
}
