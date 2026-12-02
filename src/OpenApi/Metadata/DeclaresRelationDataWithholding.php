<?php

declare(strict_types=1);

namespace haddowg\JsonApi\OpenApi\Metadata;

/**
 * Server metadata that says which relations the adapter's
 * {@see \haddowg\JsonApi\Resource\RelationAuthorizerInterface} can refuse some caller,
 * so a relationship object in a parent's document keeps its `links` and renders no
 * `data`.
 *
 * The projector reads it for a to-many whose definition renders its linkage eagerly
 * (`withData()`, or a `MorphToMany` identified by stored pairs): when no caller can be
 * refused the relation's data, its relationship object requires `data`. Opt-in, alongside
 * {@see DeclaresOperationSecurity}: metadata that doesn't implement it requires `data` on
 * no relationship object that renders links.
 */
interface DeclaresRelationDataWithholding extends ServerMetadataInterface
{
    /**
     * Whether some caller can be refused `$relation`'s data on a `$type` resource.
     */
    public function canWithholdRelationData(TypeMetadataInterface $type, RelationMetadataInterface $relation): bool;
}
