<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Resource\Field;

/**
 * Lets a to-one relation builder show its linkage as `null` in generated examples.
 */
trait ExemplifiesNullLinkage
{
    /**
     * Shows this relation empty in every generated example: `data: null` in the
     * relationship object's schema example, in the resource and collection documents and
     * in a read of its relationship endpoint. Create and update request examples leave the
     * relation out. It wins over the related type's `Id` example and over
     * {@see AbstractRelationBuilder::exampleId()}. Render-neutral.
     *
     * A {@see AbstractFieldBuilder::guaranteed()} relation is never `null` on a read, so
     * the two together fail at build.
     *
     * @return static
     */
    public function exampleNull(): static
    {
        $this->exampleEmpty = true;

        return $this;
    }
}
