<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Transformer;

use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Serializer\SerializerInterface;

/**
 * Mutable per-resource state threaded through the {@see ResourceTransformer}
 * during a single serialization pass. Not readonly: fields such as
 * `$object`, `$resourceType`, `$currentRelationshipName` and `$result` are
 * reassigned as the transformer walks resources and relationships.
 *
 * @internal
 *
 */
final class ResourceTransformation
{
    /**
     * The accumulated JSON:API resource (or resource identifier) representation.
     *
     * @var array<string, mixed>|null
     */
    public ?array $result = null;

    /**
     * Whether the relationship being rendered is declared `notSparseField()`, so a
     * `fields[type]` leaving it out does not drop it.
     */
    public bool $currentRelationshipNotSparse = false;

    /**
     * The serializers of every type the object may have, when it sits below a
     * polymorphic relation or in a mixed primary, read only when a requested
     * relationship is missing from it. `null` for a single type.
     *
     * @var (\Closure(): list<SerializerInterface>)|null
     */
    public ?\Closure $unionMembers = null;

    public function __construct(
        public ?SerializerInterface $resource,
        public mixed $object,
        public string $resourceType,
        public JsonApiRequestInterface $request,
        public string $basePath,
        public string $requestedRelationshipName,
        public string $currentRelationshipName,
        public string $baseUri = '',
        public ?int $maxIncludeDepth = null,
        // How the built links render; null keeps bare strings, the shape a
        // transformation built outside a response has always produced.
        public ?\haddowg\JsonApi\Schema\Link\Internal\LinkRendering $linkRendering = null,
        // Drops an included resource the caller may not read; null includes everything.
        public ?\haddowg\JsonApi\Scope\ScopeEnforcer $scopes = null,
        // The server's resolver, which says which types are singletons or related-only
        // when the rendering serializer carries no resolver of its own.
        public ?\haddowg\JsonApi\Resource\SerializerResolverInterface $resolver = null,
    ) {}
}
