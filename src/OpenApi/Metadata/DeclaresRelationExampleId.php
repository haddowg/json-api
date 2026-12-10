<?php

declare(strict_types=1);

namespace haddowg\JsonApi\OpenApi\Metadata;

/**
 * Optional relation metadata carrying the id example a relation declares for its linkage
 * (the core relation's {@see \haddowg\JsonApi\Resource\Field\ExemplifiedRelationInterface::exampleId()}).
 *
 * The operation examples use it in place of the related type's `Id` example, which they
 * fall back to for a relation declaring none, in the linkage and as the related
 * resource's id on the related endpoint.
 */
interface DeclaresRelationExampleId extends RelationMetadataInterface
{
    public function exampleId(): ?string;
}
