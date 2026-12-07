<?php

declare(strict_types=1);

namespace haddowg\JsonApi\OpenApi;

use haddowg\JsonApi\OpenApi\Metadata\RelationMetadataInterface;
use haddowg\JsonApi\Remote\RemoteRelation;

/**
 * A remote type's relation as the include walk sees it: read-only, with no endpoints on
 * the server rendering it.
 *
 * @internal
 */
final readonly class RemoteRelationMetadata implements RelationMetadataInterface
{
    public function __construct(public RemoteRelation $relation) {}

    public function name(): string
    {
        return $this->relation->name;
    }

    public function relatedTypes(): array
    {
        return $this->relation->relatedTypes;
    }

    public function isToMany(): bool
    {
        return $this->relation->toMany;
    }

    public function description(): ?string
    {
        return null;
    }

    public function isIncludable(): bool
    {
        return $this->relation->includable;
    }

    public function exposesRelatedEndpoint(): bool
    {
        return false;
    }

    public function exposesRelationshipEndpoint(): bool
    {
        return false;
    }

    public function allowsReplace(): bool
    {
        return false;
    }

    public function allowsAdd(): bool
    {
        return false;
    }

    public function allowsRemove(): bool
    {
        return false;
    }

    public function isCountable(): bool
    {
        return false;
    }

    public function securityRead(): string|bool|null
    {
        return null;
    }

    public function securityMutate(): string|bool|null
    {
        return null;
    }

    public function pageSchema(): ?Schema
    {
        return null;
    }

    public function filters(): array
    {
        return [];
    }

    public function sorts(): array
    {
        return [];
    }

    public function relatedIncludablePaths(): array
    {
        return [];
    }

    public function pivotFields(): array
    {
        return [];
    }
}
