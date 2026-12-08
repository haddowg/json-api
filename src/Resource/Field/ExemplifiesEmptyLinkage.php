<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Resource\Field;

/**
 * Lets a to-many relation builder show its linkage as an empty list in generated examples.
 */
trait ExemplifiesEmptyLinkage
{
    /**
     * Shows this relation empty in every generated example: `data: []` in the relationship
     * object's schema example, in the resource and collection documents and in a read of
     * its relationship endpoint. Create and update request examples leave the relation
     * out. It wins over the related type's `Id` example and over
     * {@see AbstractRelationBuilder::exampleId()}. Render-neutral.
     *
     * @return static
     */
    public function exampleEmpty(): static
    {
        $this->exampleEmpty = true;

        return $this;
    }
}
