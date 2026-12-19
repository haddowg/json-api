<?php

declare(strict_types=1);

namespace haddowg\JsonApi\OpenApi\Metadata;

/**
 * Optional relation metadata carrying the description a relation declares for a client
 * writing it (the core relation's
 * {@see \haddowg\JsonApi\Resource\Field\WriteDescribedRelationInterface::getWriteDescription()}).
 *
 * The projector shows it wherever the relation is written: beside the relation in create
 * and update request bodies, on the components only writes use, and after the generated
 * sentence of its relationship write operations. A relation declaring none shows its
 * {@see RelationMetadataInterface::description()} there. Reads always show
 * {@see RelationMetadataInterface::description()}.
 *
 * A separate, opt-in contract rather than a method on {@see RelationMetadataInterface},
 * so an existing implementation keeps working untouched.
 */
interface DeclaresRelationWriteDescription extends RelationMetadataInterface
{
    public function writeDescription(): ?string;
}
