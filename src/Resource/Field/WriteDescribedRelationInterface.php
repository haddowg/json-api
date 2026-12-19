<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Resource\Field;

/**
 * A relation that can describe itself for a client writing it, set by
 * {@see AbstractRelationBuilder::describedAsOnWrite()}. Every core relation implements it;
 * it is separate from {@see RelationInterface} so a hand-written relation keeps compiling.
 */
interface WriteDescribedRelationInterface
{
    /**
     * The description the OpenAPI generator shows where the relation is written, or `null`
     * when it declares none and its {@see FieldInterface::getDescription()} serves there.
     */
    public function getWriteDescription(): ?string;
}
