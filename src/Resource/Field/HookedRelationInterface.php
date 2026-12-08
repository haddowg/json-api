<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Resource\Field;

/**
 * A relation that says which of its read hooks it declares, so a data layer can tell
 * how its value and its identifier meta are produced without running them. Every core
 * relation implements it.
 *
 * A separate interface rather than methods on {@see RelationInterface}, so a host's own
 * relation implementation keeps compiling.
 */
interface HookedRelationInterface extends RelationInterface
{
    /**
     * Whether an {@see AbstractRelationBuilder::extractUsing()} closure supplies the
     * relation's value, which {@see RelationInterface::readValue()} then returns, instead
     * of the backing property.
     */
    public function extractsValue(): bool;

    /**
     * Whether an {@see AbstractRelationBuilder::identifierMeta()} resolver adds `meta` to
     * each identifier the relation renders, whether or not it declares the members
     * through `fields:`. The resolver receives each related object, so it reads the
     * targets past their id.
     */
    public function resolvesIdentifierMeta(): bool;
}
