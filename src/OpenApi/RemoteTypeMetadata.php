<?php

declare(strict_types=1);

namespace haddowg\JsonApi\OpenApi;

use haddowg\JsonApi\OpenApi\Metadata\DeclaresRelatedOnly;
use haddowg\JsonApi\OpenApi\Metadata\OperationResponses;
use haddowg\JsonApi\OpenApi\Metadata\OperationType;
use haddowg\JsonApi\OpenApi\Metadata\RelationMetadataInterface;
use haddowg\JsonApi\Remote\RemoteRelation;
use haddowg\JsonApi\Remote\RemoteTypeDescriptor;

/**
 * A remote type as the include walk sees it: related-only, with its descriptor's relations
 * and no field inventory of its own, since its components are copied from the owner.
 *
 * @internal
 */
final readonly class RemoteTypeMetadata implements DeclaresRelatedOnly
{
    public function __construct(public RemoteTypeDescriptor $descriptor) {}

    public function isRelatedOnly(): bool
    {
        return true;
    }

    public function type(): string
    {
        return $this->descriptor->type;
    }

    public function uriType(): string
    {
        return $this->descriptor->type;
    }

    public function hasFields(): bool
    {
        return true;
    }

    public function fields(): array
    {
        return [];
    }

    public function relations(): array
    {
        return \array_map(static fn(RemoteRelation $relation): RelationMetadataInterface => new RemoteRelationMetadata($relation), $this->descriptor->relations);
    }

    public function operations(): array
    {
        return [];
    }

    public function securedOperations(): array
    {
        return [];
    }

    public function publicOperations(): array
    {
        return [];
    }

    public function allowsClientId(): bool
    {
        return false;
    }

    public function requiresClientId(): bool
    {
        return false;
    }

    public function idPattern(): ?string
    {
        return null;
    }

    public function pageSchema(): ?Schema
    {
        return null;
    }

    public function isCountable(): bool
    {
        return false;
    }

    public function filters(): array
    {
        return [];
    }

    public function sorts(): array
    {
        return [];
    }

    public function actions(): array
    {
        return [];
    }

    public function tags(): array
    {
        return [];
    }

    public function description(): ?string
    {
        return null;
    }

    public function operationDescription(OperationType $operation): ?string
    {
        return null;
    }

    public function responsesFor(OperationType $operation): array
    {
        return OperationResponses::defaultFor($operation);
    }

    public function includablePaths(): array
    {
        return [];
    }
}
