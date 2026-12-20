<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Transformer;

use haddowg\JsonApi\Exception\InclusionNotAllowed;
use haddowg\JsonApi\Exception\InclusionUnrecognized;
use haddowg\JsonApi\Exception\RelationshipNotExists;
use haddowg\JsonApi\OpenApi\OperationReference;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Internal\KeyTrim;
use haddowg\JsonApi\Resource\Internal\NestedFieldsetAttribute;
use haddowg\JsonApi\Resource\Internal\NonSparseMember;
use haddowg\JsonApi\Resource\Internal\RegisteredResource;
use haddowg\JsonApi\Resource\NestedFieldsets;
use haddowg\JsonApi\Resource\SerializerResolverAwareInterface;
use haddowg\JsonApi\Schema\Data\DataInterface;
use haddowg\JsonApi\Schema\Relationship\AbstractRelationship;
use haddowg\JsonApi\Serializer\IncludeControlsInterface;
use haddowg\JsonApi\Serializer\RendersDeclaredLinksInterface;
use haddowg\JsonApi\Serializer\SelfLinkAwareInterface;
use haddowg\JsonApi\Serializer\SerializerInterface;
use haddowg\JsonApi\Serializer\SerializesNestedFieldsetsInterface;
use haddowg\JsonApi\Serializer\UriTypeAwareInterface;

/**
 * Transforms a single domain object into a JSON:API resource object, resource
 * identifier, or relationship object, recursing through relationships to
 * populate the compound-document `included` accumulator and enforcing sparse
 * fieldsets and inclusion rules.
 *
 * @internal
 *
 */
final class ResourceTransformer
{
    /**
     * Transforms the original resource to a JSON:API resource object.
     *
     * @return array<string, mixed>|null
     */
    public function transformToResourceObject(ResourceTransformation $transformation, DataInterface $data): ?array
    {
        if ($transformation->object === null || $transformation->resource === null) {
            return null;
        }

        $this->transformResourceIdentifier($transformation, object: true);
        $this->transformLinksObject($transformation);
        $this->transformAttributesObject($transformation);
        $this->transformRelationshipsObject($transformation, $data);

        return $transformation->result;
    }

    /**
     * Transforms the original resource to a JSON:API resource identifier.
     *
     * @return array<string, mixed>|null
     */
    public function transformToResourceIdentifier(ResourceTransformation $transformation): ?array
    {
        if ($transformation->object === null || $transformation->resource === null) {
            return null;
        }

        $this->transformResourceIdentifier($transformation);

        return $transformation->result;
    }

    /**
     * Transforms a relationship of the original resource to a JSON:API relationship.
     *
     * @return array<string, mixed>|null
     */
    public function transformToRelationshipObject(ResourceTransformation $transformation, DataInterface $data): ?array
    {
        if ($transformation->object === null || $transformation->resource === null) {
            return null;
        }

        $relationships = $transformation->resource->getRelationships($transformation->object, $transformation->request);
        if (isset($relationships[$transformation->requestedRelationshipName]) === false) {
            throw new RelationshipNotExists($transformation->requestedRelationshipName);
        }

        $defaultRelationships = $this->defaultIncludedRelationships($transformation->resource, $transformation->request, $transformation->object);

        $transformation->result = $this->transformRelationshipObject(
            $transformation,
            $data,
            $relationships[$transformation->currentRelationshipName],
            $defaultRelationships,
        );

        return $transformation->result;
    }

    /**
     * The `type`, `id` and `meta` of the resource. A resource object's `meta` adds the
     * members its type declares in `resourceMeta()`; a linkage identifier carries only what
     * `getMeta()` returns, as its own declared meta is the relation's `identifierMeta()`.
     */
    private function transformResourceIdentifier(ResourceTransformation $transformation, bool $object = false): void
    {
        if ($transformation->object === null || $transformation->resource === null) {
            return;
        }

        $type = $transformation->resource->getType($transformation->object);
        $transformation->resourceType = $type;
        $id = $transformation->resource->getId($transformation->object);

        $transformation->result = [
            'type' => $type,
            'id' => $id,
        ];

        $meta = match (true) {
            !$object => $transformation->resource->getMeta($transformation->object, $transformation->request),
            $transformation->resource instanceof \haddowg\JsonApi\Serializer\RendersResourceMetaInterface => $transformation->resource->renderResourceMeta($transformation->object, $transformation->request),
            default => \haddowg\JsonApi\Resource\ResourceMeta::render($transformation->resource, $transformation->object, $transformation->request),
        };
        if ($meta !== []) {
            $transformation->result['meta'] = $meta;
        }
    }

    private function transformLinksObject(ResourceTransformation $transformation): void
    {
        if ($transformation->object === null || $transformation->resource === null) {
            return;
        }

        $links = $transformation->resource->getLinks($transformation->object, $transformation->request);

        $transformed = $links !== null ? $links->transform() : [];

        // Declared links keep the shape their declaration gives them, and a name the
        // author's getLinks() already set wins over them.
        if ($transformation->resource instanceof RendersDeclaredLinksInterface) {
            foreach ($transformation->resource->renderDeclaredLinks($transformation->object, $transformation->request) as $name => $link) {
                if (isset($transformed[$name]) === false) {
                    $transformed[$name] = $link->transform($transformation->baseUri);
                }
            }
        }

        // Merge any out-of-band resource-link contribution (a framework binding's
        // router-generated links) ALONGSIDE the author's getLinks() — but never
        // overwriting an author-supplied key (author-wins precedence). Reached off
        // the rendered resource, which the transformer does not itself receive the
        // resolver for; a non-resolver-aware resource (a bare serializer that never
        // opted in) contributes nothing, exactly as for relationships.
        $contributed = $this->contributedLinks($transformation);
        foreach ($contributed as $name => $link) {
            if (isset($transformed[$name]) === false) {
                $transformed[$name] = $transformation->linkRendering !== null
                    ? $transformation->linkRendering->renderLink($link, $transformation->baseUri)
                    : $link->transform($transformation->baseUri);
            }
        }

        // The spec RECOMMENDS a resource carry a by-convention `self` link
        // (`{baseUri}/{uriType}/{id}`). It is emitted for every serializer unless
        // it opts out via SelfLinkAwareInterface, its type is related-only, the id is empty (a not-yet-
        // persisted resource has no self), or getLinks() already supplied a self
        // (a hand-written self wins). Built here, the only layer that knows the
        // resolved type + id and the configured base URI.
        if (isset($transformed['self']) === false) {
            $self = $this->conventionSelfLink($transformation);
            if ($self !== null) {
                $transformed['self'] = $transformation->linkRendering !== null
                    ? $transformation->linkRendering->render($self, OperationReference::fetchOne($this->conventionUriType($transformation), $this->isSingleton($transformation)))
                    : $self;
            }
        }

        // Omit `links` when nothing rendered into it: an empty container would
        // encode as a JSON array, and the member must be an object.
        if ($transformed !== []) {
            $transformation->result['links'] = $transformed;
        }
    }

    /**
     * The out-of-band resource-link contribution for the rendered resource, or `[]`
     * when none applies. The contributor is reached off the rendered resource's
     * injected {@see \haddowg\JsonApi\Resource\SerializerResolverInterface} (the
     * transformer is not handed the resolver directly): a resource that is not
     * {@see SerializerResolverAwareInterface}, has no resolver injected, or whose
     * resolver carries no {@see \haddowg\JsonApi\Serializer\ResourceLinkContributorInterface}
     * contributes nothing — exactly as for relationships and the standalone library.
     *
     * @return array<string, \haddowg\JsonApi\Schema\Link\Link>
     */
    private function contributedLinks(ResourceTransformation $transformation): array
    {
        $resource = $transformation->resource;
        if (!$resource instanceof SerializerResolverAwareInterface) {
            return [];
        }

        $contributor = $resource->serializerResolver()?->resourceLinkContributor();
        if ($contributor === null) {
            return [];
        }

        return $contributor->linksFor(
            $transformation->object,
            $transformation->resourceType,
            $transformation->request,
        );
    }

    /**
     * Builds the by-convention resource `self` URL (`{baseUri}/{uriType}/{id}`, or
     * `{baseUri}/{uriType}` for a singleton type, whose one endpoint takes no id),
     * or `null` when the resource opted out, its type is related-only or serves no fetch-one route, or it has no id. The path segment is the
     * serializer's URI type (so a resource whose JSON:API type differs from its
     * URL segment links correctly); a serializer that is not URI-type-aware falls
     * back to its JSON:API type, mirroring {@see AbstractRelationship::conventionLinks()}.
     */
    private function conventionSelfLink(ResourceTransformation $transformation): ?string
    {
        $resource = $transformation->resource;
        if ($resource === null) {
            return null;
        }

        if ($resource instanceof SelfLinkAwareInterface && $resource->emitsSelfLink() === false) {
            return null;
        }

        if (RelatedOnlyType::of($resource, $transformation->resourceType, $transformation->resolver)) {
            return null;
        }

        if (!FetchOneType::serves($resource, $transformation->resourceType, $transformation->resolver)) {
            return null;
        }

        $id = $resource->getId($transformation->object);
        if ($id === '') {
            return null;
        }

        $uriType = $this->conventionUriType($transformation);
        if ($uriType === '') {
            return null;
        }

        if (SingletonType::of($resource, $transformation->resourceType, $transformation->resolver)) {
            return $transformation->baseUri . '/' . $uriType;
        }

        return $transformation->baseUri . '/' . $uriType . '/' . $id;
    }

    private function isSingleton(ResourceTransformation $transformation): bool
    {
        return $transformation->resource !== null && SingletonType::of($transformation->resource, $transformation->resourceType, $transformation->resolver);
    }

    /**
     * The URI segment the convention links use: the serializer's URI type, else its
     * JSON:API type, else the transformation's resolved type.
     */
    private function conventionUriType(ResourceTransformation $transformation): string
    {
        $resource = $transformation->resource;
        if ($resource === null) {
            return '';
        }

        $uriType = $resource instanceof UriTypeAwareInterface
            ? $resource->uriType()
            : $resource->getType($transformation->object);

        return $uriType !== '' ? $uriType : $transformation->resourceType;
    }

    private function transformAttributesObject(ResourceTransformation $transformation): void
    {
        if ($transformation->object === null || $transformation->resource === null) {
            return;
        }

        $resource = $transformation->resource;
        $attributes = $resource->getAttributes($transformation->object, $transformation->request);
        $narrowed = NestedFieldsets::requestedKeys($transformation->request, $transformation->resourceType);

        $transformedAttributes = [];
        foreach ($attributes as $name => $attribute) {
            // A nested fieldset member's attribute arrives as a plain callable when the serializer is
            // not the type's Resource, or when the member selects it whole, as `<list>.*`
            // does, so core reads it against the Resource's fields.
            if (isset($narrowed[$name]) && !$attribute instanceof NestedFieldsetAttribute) {
                $fieldset = NestedFieldsets::attributeFieldset($resource, $transformation->resourceType, (string) $name, $transformation->request, $transformation->resolver);
                if ($fieldset !== null) {
                    $transformedAttributes[$name] = KeyTrim::trim(
                        $resource instanceof SerializesNestedFieldsetsInterface
                            ? $resource->getNestedFieldsetAttribute($transformation->object, $transformation->request, (string) $name, $fieldset)
                            : $attribute($transformation->object, $transformation->request, (string) $name),
                        $fieldset,
                    );
                } elseif (NestedFieldsets::attributeSelectedWhole($resource, $transformation->resourceType, (string) $name, $transformation->request, $transformation->resolver)) {
                    $transformedAttributes[$name] = $attribute($transformation->object, $transformation->request, (string) $name);
                }

                continue;
            }
            if ($attribute instanceof NestedFieldsetAttribute
                || ($attribute instanceof NonSparseMember && !$this->selectsNoFields($transformation))
                || $transformation->request->isIncludedField($transformation->resourceType, $name)) {
                $transformedAttributes[$name] = $attribute($transformation->object, $transformation->request, $name);
            }
        }

        if ($transformedAttributes !== []) {
            $transformation->result['attributes'] = $transformedAttributes;
        }
    }

    /**
     * Whether `fields[type]=` asks for no fields of the type at all, which a
     * `notSparseField()` member honours too.
     */
    private function selectsNoFields(ResourceTransformation $transformation): bool
    {
        return \in_array('', $transformation->request->getIncludedFields($transformation->resourceType), true);
    }

    private function transformRelationshipsObject(ResourceTransformation $transformation, DataInterface $data): void
    {
        if ($transformation->object === null || $transformation->resource === null) {
            return;
        }

        $relationships = $transformation->resource->getRelationships($transformation->object, $transformation->request);
        $defaultRelationships = $this->defaultIncludedRelationships($transformation->resource, $transformation->request, $transformation->object);

        $this->validateRelationships($transformation, $relationships);

        $transformedRelationships = [];
        foreach ($relationships as $relationshipName => $relationshipCallback) {
            $transformation->currentRelationshipName = $relationshipName;
            $transformation->currentRelationshipNotSparse = $relationshipCallback instanceof NonSparseMember && !$this->selectsNoFields($transformation);
            $relationshipObject = $this->transformRelationshipObject(
                $transformation,
                $data,
                $relationshipCallback,
                $defaultRelationships,
            );

            if ($relationshipObject !== null && $relationshipObject !== []) {
                $transformedRelationships[$relationshipName] = $relationshipObject;
            }
        }

        if ($transformedRelationships !== []) {
            $transformation->result['relationships'] = $transformedRelationships;
        }

        $transformation->currentRelationshipName = '';
        $transformation->currentRelationshipNotSparse = false;
    }

    /**
     * @param callable(mixed, \haddowg\JsonApi\Request\JsonApiRequestInterface, string): AbstractRelationship $relationshipCallback
     * @param array<string, int>                                                                              $defaultRelationships
     *
     * @return array<string, mixed>|null
     */
    private function transformRelationshipObject(
        ResourceTransformation $transformation,
        DataInterface $data,
        callable $relationshipCallback,
        array $defaultRelationships,
    ): ?array {
        $relationshipName = $transformation->currentRelationshipName;

        if (
            $transformation->currentRelationshipNotSparse === false &&
            $transformation->request->isIncludedField($transformation->resourceType, $relationshipName) === false &&
            $transformation->request->isIncludedRelationship($transformation->basePath, $relationshipName, $defaultRelationships) === false
        ) {
            return null;
        }

        $relationship = $relationshipCallback($transformation->object, $transformation->request, $relationshipName);

        return $relationship->transform($transformation, $this, $data, $defaultRelationships);
    }

    /**
     * @param array<string, mixed> $relationships
     */
    private function validateRelationships(ResourceTransformation $transformation, array $relationships): void
    {
        $requestedRelationships = $transformation->request->getIncludedRelationships($transformation->basePath);

        $nonExistentRelationships = \array_values(\array_diff($requestedRelationships, \array_keys($relationships)));
        if ($nonExistentRelationships !== [] && $transformation->unionMembers !== null) {
            $members = ($transformation->unionMembers)();
            $nonExistentRelationships = IncludePathGuard::unrecognizedInUnion(
                $nonExistentRelationships,
                $transformation->request,
                $this->ownResource($transformation, $members),
                $transformation->resourceType,
                $members,
            );
        }
        if ($nonExistentRelationships !== []) {
            throw new InclusionUnrecognized(\array_map(
                fn(string $name): string => $this->prefixBasePath($transformation->basePath, $name),
                $nonExistentRelationships,
            ));
        }

        // A requested relationship that exists but has opted out of inclusion
        // (Capability A) — evaluated per-resource-level so it covers a relation
        // reached at any path. Capability C (the root allow-list) is checked once,
        // up front, against the primary resource.
        $resource = $transformation->resource;
        if ($resource instanceof IncludeControlsInterface) {
            $nonIncludable = $resource->getNonIncludableRelationships($transformation->request, $transformation->object);
            $offending = \array_values(\array_intersect($requestedRelationships, $nonIncludable));
            if ($offending !== []) {
                throw new InclusionNotAllowed(
                    \array_map(fn(string $name): string => $this->prefixBasePath($transformation->basePath, $name), $offending),
                );
            }
        }
    }

    /**
     * The resource's default-included relationship names, flipped to a set, with
     * any non-includable relation (Capability A) removed so the default cascade
     * never auto-includes a relation that has opted out of inclusion. The
     * non-includable set is resolved against the request, so a relation that is
     * non-includable only for this caller is dropped from the default cascade too.
     *
     * @return array<string, int>
     */
    private function defaultIncludedRelationships(
        SerializerInterface $resource,
        \haddowg\JsonApi\Request\JsonApiRequestInterface $request,
        mixed $object,
    ): array {
        $defaults = $resource->getDefaultIncludedRelationships($object);

        if ($resource instanceof IncludeControlsInterface) {
            $nonIncludable = $resource->getNonIncludableRelationships($request, $object);
            if ($nonIncludable !== []) {
                $defaults = \array_values(\array_diff($defaults, $nonIncludable));
            }
        }

        return \array_flip($defaults);
    }

    /**
     * The Resource of the object being rendered: the union member of its type, else the
     * Resource its serializer was registered with.
     *
     * @param list<SerializerInterface> $members
     */
    private function ownResource(ResourceTransformation $transformation, array $members): ?AbstractResource
    {
        foreach ($members as $member) {
            if ($member instanceof AbstractResource && $member::$type === $transformation->resourceType) {
                return $member;
            }
        }

        return $transformation->resource === null
            ? null
            : RegisteredResource::of($transformation->resource, $transformation->resourceType, $transformation->resolver);
    }

    private function prefixBasePath(string $basePath, string $name): string
    {
        return ($basePath !== '' ? $basePath . '.' : '') . $name;
    }
}
