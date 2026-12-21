<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Schema\Relationship;

use haddowg\JsonApi\OpenApi\OperationReference;
use haddowg\JsonApi\Schema\Data\DataInterface;
use haddowg\JsonApi\Schema\Link\Link;
use haddowg\JsonApi\Schema\Link\RelationshipLinks;
use haddowg\JsonApi\Serializer\PolymorphicSerializer;
use haddowg\JsonApi\Serializer\SerializerInterface;
use haddowg\JsonApi\Serializer\UriTypeAwareInterface;
use haddowg\JsonApi\Transformer\RelatedOnlyType;
use haddowg\JsonApi\Transformer\ResourceTransformation;
use haddowg\JsonApi\Transformer\ResourceTransformer;
use haddowg\JsonApi\Transformer\SingletonType;

/**
 * Base for the serialization-side relationships ({@see ToOneRelationship},
 * {@see ToManyRelationship}) returned from a {@see SerializerInterface}'s
 * relationship callables. Holds the related data, its serializer, optional
 * links and meta, and transforms itself into a JSON:API relationship object,
 * contributing any included resources to the compound-document accumulator.
 *
 * This is a consumer-facing type: resource serializers construct these to
 * describe a resource's relationships. Mutable fluent setters mirror the
 * relationship's role as a builder, not a leaf value object.
 *
 * @see https://jsonapi.org/format/1.1/#document-resource-object-relationships
 */
abstract class AbstractRelationship
{
    /**
     * @var array<string, mixed>
     */
    protected array $meta;

    protected ?RelationshipLinks $links;

    protected mixed $data;

    protected bool $isCallableData;

    protected bool $omitDataWhenNotIncluded;

    protected ?SerializerInterface $resource;

    /**
     * The relation's URI segment when this relationship should emit the spec's
     * conventional `self` / `related` links by convention; `null` when the
     * owning relation opted out (or for a relationship built outside a relation
     * field). The actual URLs are computed in {@see transform()}, the only layer
     * that knows the parent resource's type + id and the configured base URI.
     */
    protected ?string $conventionLinksUriFieldName = null;

    /**
     * Whether the conventional `self` link (the relationship-linkage endpoint) is
     * emitted when {@see withConventionLinks()} is in effect. Suppressed when the
     * owning relation's relationship endpoint is not exposed, so a rendered link
     * never points at a host 404.
     */
    protected bool $conventionLinksSelf = true;

    /**
     * Whether the conventional `related` link (the related endpoint) is emitted
     * when {@see withConventionLinks()} is in effect. Suppressed when the owning
     * relation's related endpoint is not exposed, so a rendered link never points
     * at a host 404.
     */
    protected bool $conventionLinksRelated = true;

    /**
     * Whether the page links address the relationship endpoint, which must be exposed
     * and page its linkage; otherwise they address the related endpoint.
     */
    protected bool $conventionPagesSelf = true;

    /**
     * The pagination state for a rendered to-many relationship, or `null` for an
     * unpaginated relationship. When set (and the relationship carries convention
     * links so a parent identity is resolvable), {@see transform()} emits the
     * page's `first` / `prev` / `next` (+ `last` when countable) links into the
     * relationship's own `links` object, in the spec's plain-form against the
     * relationship-linkage endpoint.
     */
    protected ?RelationshipPagination $pagination = null;

    /**
     * A per-relation resolver contributing `meta` to each resource identifier this
     * relationship renders in its linkage, bound by the owning relation to the
     * parent model + request so it need only receive the related object, or the
     * {@see IdentifiedMember} of a stored pair. `null` when the owning relation declared
     * no identifier meta. {@see transformResourceIdentifier()}
     * merges its result onto the built identifier, the resolver winning on a
     * top-level key collision with the related resource's own meta.
     *
     * @var (\Closure(mixed $related): array<string, mixed>)|null
     */
    protected ?\Closure $identifierMeta = null;

    /**
     * Whether this relationship's related data is withheld from the caller: it then
     * renders only its links and never its `data` or any included resource.
     */
    protected bool $dataWithheld = false;

    /**
     * The `type` and wire `id` a to-one renders as its linkage without reading its
     * target, or `null` when the linkage is read off the related object.
     *
     * @var array{type: string, id: string}|null
     */
    protected ?array $storedIdentifier = null;

    /**
     * The stored pair {@see $storedIdentifier} renders, as the identifier meta resolver
     * receives it: the type and id the pair stores, with the host-supplied target or none.
     */
    protected ?IdentifiedMember $storedMember = null;

    /**
     * The members a to-many renders as its linkage without reading their targets, in
     * order, or `null` when the linkage is read off the related objects. Each carries
     * its type's serializer, a reader for the target `included` renders, and the `meta`
     * its identifier carries, empty for none. A closure supplies them only when the
     * linkage renders.
     *
     * @var list<array{type: string, id: string, resource: SerializerInterface, target: \Closure(): mixed, meta?: array<string, mixed>}>|(\Closure(): list<array{type: string, id: string, resource: SerializerInterface, target: \Closure(): mixed, meta?: array<string, mixed>}>)|null
     */
    protected array|\Closure|null $storedMembers = null;

    /**
     * The serializers of every type a polymorphic relation's related object may have,
     * or `null` when the bound serializer says (a {@see PolymorphicSerializer}) or the
     * relation has one type.
     *
     * @var (\Closure(): list<SerializerInterface>)|null
     */
    protected ?\Closure $unionMembers = null;

    /**
     * @internal
     *
     * @param array<string, mixed> $defaultRelationships
     *
     * @return array<int|string, mixed>|false|null
     */
    abstract protected function transformData(
        ResourceTransformation $transformation,
        ResourceTransformer $resourceTransformer,
        DataInterface $data,
        array $defaultRelationships,
    ): array|false|null;

    /**
     * @param array<string, mixed> $meta
     */
    final public function __construct(
        array $meta = [],
        ?RelationshipLinks $links = null,
        mixed $data = null,
        ?SerializerInterface $resource = null,
    ) {
        $this->meta = $meta;
        $this->links = $links;
        $this->data = $data;
        $this->isCallableData = false;
        $this->omitDataWhenNotIncluded = false;
        $this->resource = $resource;
    }

    /**
     * @return static
     */
    public static function create(): static
    {
        return new static();
    }

    /**
     * @param array<string, mixed> $meta
     *
     * @return static
     */
    public static function createWithMeta(array $meta): static
    {
        return new static($meta);
    }

    /**
     * @return static
     */
    public static function createWithLinks(?RelationshipLinks $links): static
    {
        return new static([], $links);
    }

    /**
     * @param array<int|string, mixed> $data
     *
     * @return static
     */
    public static function createWithData(array $data, SerializerInterface $resource): static
    {
        return new static([], null, $data, $resource);
    }

    /**
     * @return array<string, mixed>
     */
    public function getMeta(): array
    {
        return $this->meta;
    }

    /**
     * @param array<string, mixed> $meta
     *
     * @return $this
     */
    public function setMeta(array $meta): static
    {
        $this->meta = $meta;

        return $this;
    }

    public function getLinks(): ?RelationshipLinks
    {
        return $this->links;
    }

    /**
     * @return $this
     */
    public function setLinks(RelationshipLinks $links): static
    {
        $this->links = $links;

        return $this;
    }

    /**
     * Marks this relationship to emit the spec's conventional `self` / `related`
     * links, using `$uriFieldName` as the relationship's URI segment. The URLs
     * are built in {@see transform()} from the owning resource's type + id and
     * the server base URI; an explicit {@see setLinks()} takes precedence.
     *
     * `$exposeSelf` / `$exposeRelated` gate the individual links: pass `false`
     * for either to omit the link to a suppressed endpoint, so a rendered link
     * never points at a host 404. `$pagedSelf` is `false` when the relationship
     * endpoint does not page its linkage, a polymorphic to-many's, so the page links
     * address the related endpoint instead.
     *
     * @internal
     *
     * @return $this
     */
    public function withConventionLinks(string $uriFieldName, bool $exposeSelf = true, bool $exposeRelated = true, bool $pagedSelf = true): static
    {
        $this->conventionLinksUriFieldName = $uriFieldName;
        $this->conventionLinksSelf = $exposeSelf;
        $this->conventionLinksRelated = $exposeRelated;
        $this->conventionPagesSelf = $exposeSelf && $pagedSelf;

        return $this;
    }

    /**
     * Attaches pagination state to a rendered to-many relationship so its
     * relationship object emits `first` / `prev` / `next` (+ `last` when
     * countable) links in the spec's plain-form against the relationship-linkage
     * endpoint. The link URLs are completed in {@see transform()} from the parent
     * resource's identity and the base URI. Has effect only alongside convention
     * links (an explicit {@see setLinks()} or no parent identity suppresses them,
     * since the endpoint cannot otherwise be located).
     *
     * @return $this
     */
    public function withPagination(RelationshipPagination $pagination): static
    {
        $this->pagination = $pagination;

        return $this;
    }

    /**
     * Registers a resolver that contributes `meta` to each resource identifier this
     * relationship renders in its linkage — the parent-aware per-relation hook set
     * by {@see \haddowg\JsonApi\Resource\Field\AbstractRelationBuilder::identifierMeta()}.
     * The resolver receives the related object (the parent and request are already
     * bound) and returns the meta to merge onto that identifier; see
     * {@see transformResourceIdentifier()} for the merge.
     *
     * @internal The author-facing builder is `AbstractRelationBuilder::identifierMeta()`;
     *           the owning relation wires the pre-bound resolver here at build time.
     *
     * @param \Closure(mixed $related): array<string, mixed> $resolver
     *
     * @return $this
     */
    public function withIdentifierMeta(\Closure $resolver): static
    {
        $this->identifierMeta = $resolver;

        return $this;
    }

    /**
     * @return $this
     */
    public function setData(mixed $data, SerializerInterface $resource): static
    {
        $this->data = $data;
        $this->isCallableData = false;
        $this->resource = $resource;
        $this->storedIdentifier = null;
        $this->storedMember = null;
        $this->storedMembers = null;

        return $this;
    }

    /**
     * @return $this
     */
    public function setDataAsCallable(callable $callableData, SerializerInterface $resource): static
    {
        $this->data = $callableData;
        $this->isCallableData = true;
        $this->resource = $resource;
        $this->storedIdentifier = null;
        $this->storedMember = null;
        $this->storedMembers = null;

        return $this;
    }

    /**
     * Renders the linkage as `$type` and the wire `$id` without reading the target.
     * `$target` runs only when the relationship is included, to supply the object
     * `included` renders; `$resource` is the serializer for `$type`. `$member` is the
     * stored pair the identifier meta resolver receives, defaulting to `$type` and `$id`.
     *
     * @internal Set by {@see \haddowg\JsonApi\Resource\Field\MorphTo} for a relation
     *           declared with `identifiedBy()`, and by any to-one whose host supplies an
     *           identified member.
     *
     * @return $this
     */
    public function setStoredIdentifier(string $type, string $id, callable $target, SerializerInterface $resource, ?IdentifiedMember $member = null): static
    {
        $this->setDataAsCallable($target, $resource);
        $this->storedIdentifier = ['type' => $type, 'id' => $id];
        $this->storedMember = $member ?? new IdentifiedMember($type, $id);

        return $this;
    }

    /**
     * Names the serializers of every type the related object may have, so an included
     * object leaves out a requested nested relationship its own type lacks when
     * another of them declares it.
     *
     * @internal Set by {@see \haddowg\JsonApi\Resource\Field\MorphTo}.
     *
     * @param \Closure(): list<SerializerInterface> $members
     *
     * @return $this
     */
    public function setUnionMembers(\Closure $members): static
    {
        $this->unionMembers = $members;

        return $this;
    }

    /**
     * @return $this
     */
    public function omitDataWhenNotIncluded(): static
    {
        $this->omitDataWhenNotIncluded = true;

        return $this;
    }

    /**
     * Withholds the related data from the caller: the relationship renders its links
     * and nothing else, contributes nothing to `included`, and is left out when it has
     * no links to render.
     *
     * @internal Set by the owning relation when the server's relation authorizer
     *           denies the read.
     *
     * @return $this
     */
    public function withholdData(): static
    {
        $this->dataWithheld = true;

        return $this;
    }

    /**
     * @internal
     *
     * @param array<string, mixed> $defaultRelationships
     *
     * @return array<string, mixed>|null
     */
    final public function transform(
        ResourceTransformation $transformation,
        ResourceTransformer $resourceTransformer,
        DataInterface $data,
        array $defaultRelationships,
    ): ?array {
        $requestedRelationshipName = $transformation->requestedRelationshipName;
        $currentRelationshipName = $transformation->currentRelationshipName;
        $basePath = $transformation->basePath;

        $isCurrentRelationship = $requestedRelationshipName !== '' && $currentRelationshipName === $requestedRelationshipName;
        $isIncludedField = $transformation->currentRelationshipNotSparse
            || $transformation->request->isIncludedField($transformation->resourceType, $currentRelationshipName);
        $isIncludedRelationship = $transformation->request->isIncludedRelationship($basePath, $currentRelationshipName, $defaultRelationships);

        // The relationship is not needed at all
        if ($isCurrentRelationship === false && $isIncludedField === false && $isIncludedRelationship === false) {
            return null;
        }

        // Resolve the rendered links and meta up front: a relationship object MUST
        // contain at least one of `links` / `meta` / `data` (JSON:API), so whether it
        // would otherwise render any links or meta decides whether the (lazy) linkage
        // data must be forced to avoid an empty `{}` object.
        $renderedLinks = $this->links !== null
            ? $this->links->transform()
            : $this->renderConventionLinks($transformation);
        $hasRenderedLinks = $renderedLinks !== [];
        $hasMeta = $this->meta !== [];

        if ($this->dataWithheld) {
            return $isIncludedField === true && $hasRenderedLinks === true ? ['links' => $renderedLinks] : null;
        }

        // Force the linkage data when the relationship would render neither links nor
        // meta — overriding omitDataWhenNotIncluded so the object is never empty. This
        // is the validity guard behind the lazy default: a relation with suppressed
        // links (`withoutLinks()`, or both endpoints unexposed) and no meta always
        // emits its data, accepting the load because there is no other valid member.
        $mustEmitData = $hasRenderedLinks === false && $hasMeta === false;

        // Transform the relationship data
        $dataMember = false;
        if (
            ($isCurrentRelationship === true || $isIncludedRelationship === true || $this->omitDataWhenNotIncluded === false || $mustEmitData === true) &&
            ($isCurrentRelationship === true || $requestedRelationshipName === '')
        ) {
            $dataMember = $this->transformData($transformation, $resourceTransformer, $data, $defaultRelationships);
        }

        // The relationship field is not included
        if ($isIncludedField === false) {
            return null;
        }

        // Transform the relationship link because the relationship field is included
        $relationshipObject = [];

        if ($hasRenderedLinks === true) {
            $relationshipObject['links'] = $renderedLinks;
        }

        if ($hasMeta === true) {
            $relationshipObject['meta'] = $this->meta;
        }

        if ($dataMember !== false) {
            $relationshipObject['data'] = $dataMember;
        }

        return $relationshipObject;
    }

    /**
     * Builds the spec's conventional relationship `links` from the owning
     * resource's context, or returns `null` when convention links are not
     * requested or the parent identity cannot be resolved.
     *
     * `self`    = {baseUri}/{parentType}/{parentId}/relationships/{uriFieldName}
     * `related` = {baseUri}/{parentType}/{parentId}/{uriFieldName}
     *
     * A singleton parent's endpoints take no id, so its links drop `/{parentId}`.
     *
     * The owning resource's type comes from the parent serializer (falling back
     * to the transformation's resolved type) and its id from that serializer's
     * `getId()`. A missing parent serializer or an empty id (e.g. a not-yet-
     * persisted resource) omits the links rather than emitting a malformed URL, and a
     * related-only parent type omits them because it serves neither endpoint.
     *
     * @internal
     */
    protected function conventionLinks(ResourceTransformation $transformation): ?RelationshipLinks
    {
        $uriFieldName = $this->conventionLinksUriFieldName;
        if ($uriFieldName === null) {
            return null;
        }

        $parent = $transformation->resource;
        if ($parent === null || RelatedOnlyType::of($parent, $this->parentJsonApiType($transformation), $transformation->resolver)) {
            return null;
        }

        $parentType = $this->conventionParentType($transformation);

        $parentId = $parent->getId($transformation->object);
        if ($parentType === '' || $parentId === '') {
            return null;
        }

        $base = SingletonType::of($parent, $this->parentJsonApiType($transformation), $transformation->resolver) ? '/' . $parentType : '/' . $parentType . '/' . $parentId;
        $selfHref = $base . '/relationships/' . $uriFieldName;
        $relatedHref = $base . '/' . $uriFieldName;

        // The pages are the relationship endpoint's, else the related endpoint's when only
        // that one is exposed or pages: both serve the same members in the same order.
        $pagesHref = $this->conventionPagesSelf ? $selfHref : ($this->conventionLinksRelated ? $relatedHref : null);

        return new RelationshipLinks(
            $transformation->baseUri,
            $this->conventionLinksSelf ? new Link($selfHref) : null,
            $this->conventionLinksRelated ? new Link($relatedHref) : null,
            $pagesHref === null ? [] : $this->paginationLinks($pagesHref),
        );
    }

    /**
     * The parent's URI segment: its URI type (so a resource whose JSON:API type differs
     * from its URL segment links correctly), else its JSON:API type, else the
     * transformation's resolved type.
     */
    private function conventionParentType(ResourceTransformation $transformation): string
    {
        $parent = $transformation->resource;
        if ($parent === null) {
            return '';
        }

        $parentType = $parent instanceof UriTypeAwareInterface
            ? $parent->uriType()
            : $parent->getType($transformation->object);

        return $parentType !== '' ? $parentType : $transformation->resourceType;
    }

    /**
     * The parent's JSON:API type, which decides whether it is a singleton or related-only.
     * A relationship endpoint renders its parent without resolving a resource object, so
     * the transformation can carry no type and the parent serializer names it.
     */
    private function parentJsonApiType(ResourceTransformation $transformation): string
    {
        if ($transformation->resourceType !== '' || $transformation->resource === null) {
            return $transformation->resourceType;
        }

        return $transformation->resource->getType($transformation->object);
    }

    /**
     * The rendered convention links, in the server's link form: `self` is described by
     * the relationship endpoint's `GET`, `related` by the related endpoint's, and the
     * pagination links by whichever of the two they address.
     *
     * @return array<string, mixed>
     */
    private function renderConventionLinks(ResourceTransformation $transformation): array
    {
        $links = $this->conventionLinks($transformation);
        if ($links === null) {
            return [];
        }

        $rendered = $links->transform();
        $rendering = $transformation->linkRendering;
        $uriFieldName = $this->conventionLinksUriFieldName;
        if ($rendering === null || $uriFieldName === null) {
            return $rendered;
        }

        $parentType = $this->conventionParentType($transformation);
        $singleton = $transformation->resource !== null && SingletonType::of($transformation->resource, $this->parentJsonApiType($transformation), $transformation->resolver);
        $relationship = OperationReference::fetchRelationship($parentType, $uriFieldName, $singleton);
        $related = OperationReference::fetchRelated($parentType, $uriFieldName, $singleton);

        $pages = $this->conventionPagesSelf ? $relationship : $related;
        foreach ($rendered as $name => $link) {
            $rendered[$name] = $rendering->upgrade($link, match ($name) {
                'self' => $relationship,
                'related' => $related,
                default => $pages,
            });
        }

        return $rendered;
    }

    /**
     * The relationship-object pagination links (`first` / `prev` / `next` / `last`)
     * for a paginated to-many relationship, built from the carried page against
     * `$endpointHref` in the spec's plain form; `[]` when the relationship is not
     * paginated. The `self` relation the page may emit is dropped, since the
     * convention `self` link already addresses the relationship, and any `null`
     * relation is filtered by {@see RelationshipLinks}.
     *
     * @return array<string, Link|null>
     */
    private function paginationLinks(string $endpointHref): array
    {
        if ($this->pagination === null) {
            return [];
        }

        $links = $this->pagination->linksFor($endpointHref);
        unset($links['self']);

        return $links;
    }

    /**
     * @internal
     *
     * @return mixed
     */
    protected function getData()
    {
        if ($this->isCallableData && \is_callable($this->data)) {
            return ($this->data)($this);
        }

        return $this->data;
    }

    /**
     * @internal
     *
     * @param array<string, mixed> $defaultRelationships
     *
     * @return array<string, mixed>|null
     */
    protected function transformResourceIdentifier(
        ResourceTransformation $transformation,
        ResourceTransformer $resourceTransformer,
        DataInterface $data,
        mixed $object,
        array $defaultRelationships,
    ): ?array {
        $relationshipTransformation = $this->relatedTransformation($transformation, $object);

        if (
            $this->includesRelated($transformation, $defaultRelationships)
            && $this->readableByCaller($transformation, $object)
        ) {
            $resource = $resourceTransformer->transformToResourceObject($relationshipTransformation, $data);
            if ($resource !== null) {
                $data->addIncludedResource($resource);
            }
        }

        $identifier = $resourceTransformer->transformToResourceIdentifier($relationshipTransformation);

        // Merge the owning relation's parent-aware identifier meta (see
        // AbstractRelationBuilder::identifierMeta()) onto the built identifier. It is bound
        // to the parent + request, so it need only receive the related object. The
        // resolver wins on a top-level key collision with the related resource's own
        // meta (which may include a belongsToMany pivot's `meta.pivot`); an empty
        // contribution leaves the identifier — and its `meta` member — untouched.
        if ($identifier !== null && $this->identifierMeta !== null) {
            $contributed = ($this->identifierMeta)($object);
            if ($contributed !== []) {
                /** @var array<string, mixed> $existing */
                $existing = $identifier['meta'] ?? [];
                $identifier['meta'] = [...$existing, ...$contributed];
            }
        }

        return $identifier;
    }

    /**
     * The linkage for a {@see setStoredIdentifier()} relationship: the stored `type`
     * and `id`, read without the target. The identifier meta resolver receives the
     * stored pair as an {@see IdentifiedMember}, carrying a target only when the host
     * supplied one and never the one read for `included`, so its meta is the same
     * whether or not the request includes the relationship; it merges as
     * {@see transformResourceIdentifier()} merges it.
     *
     * @internal
     *
     * @param array{type: string, id: string} $stored
     * @param array<string, mixed>            $defaultRelationships
     *
     * @return array{type: string, id: string, meta?: array<string, mixed>}
     */
    protected function transformStoredIdentifier(
        ResourceTransformation $transformation,
        ResourceTransformer $resourceTransformer,
        DataInterface $data,
        array $stored,
        array $defaultRelationships,
    ): array {
        if ($this->resource !== null) {
            $this->includeStoredTarget($transformation, $resourceTransformer, $data, $stored['type'], $this->resource, fn(): mixed => $this->getData(), $defaultRelationships);
        }

        if ($this->identifierMeta !== null) {
            $contributed = ($this->identifierMeta)($this->storedMember ?? new IdentifiedMember($stored['type'], $stored['id']));
            if ($contributed !== []) {
                $stored['meta'] = $contributed;
            }
        }

        return $stored;
    }

    /**
     * Renders the target of a stored pair into `included` when the request includes
     * this relationship. The target is read only then, always rendered with the pair
     * type's serializer `$resource`, and left out when it is missing or that serializer
     * reports another type for it.
     *
     * @internal
     *
     * @param callable(): mixed    $target
     * @param array<string, mixed> $defaultRelationships
     */
    protected function includeStoredTarget(
        ResourceTransformation $transformation,
        ResourceTransformer $resourceTransformer,
        DataInterface $data,
        string $type,
        SerializerInterface $resource,
        callable $target,
        array $defaultRelationships,
    ): void {
        if (!$this->includesRelated($transformation, $defaultRelationships) || !$this->typeReadableByCaller($transformation, $type)) {
            return;
        }

        $object = $target();
        if ($object === null || $resource->getType($object) !== $type) {
            return;
        }

        $included = $resourceTransformer->transformToResourceObject($this->relatedTransformation($transformation, $object, $resource), $data);
        if ($included !== null) {
            $data->addIncludedResource($included);
        }
    }

    /**
     * The transformation that renders `$object` as this relationship's related
     * resource, one segment deeper than `$transformation`, rendered by `$resource`
     * when given and by this relationship's serializer otherwise.
     */
    private function relatedTransformation(ResourceTransformation $transformation, mixed $object, ?SerializerInterface $resource = null): ResourceTransformation
    {
        $relationshipTransformation = clone $transformation;
        $relationshipTransformation->resourceType = '';
        $relationshipTransformation->resource = $resource ?? $this->resource;
        $relationshipTransformation->object = $object;
        $polymorphic = $this->resource;
        $relationshipTransformation->unionMembers = $this->unionMembers ?? (
            $polymorphic instanceof PolymorphicSerializer ? static fn(): array => $polymorphic->members() : null
        );

        $basePath = $transformation->basePath;
        $basePath .= ($basePath !== '' ? '.' : '') . $relationshipTransformation->currentRelationshipName;
        $relationshipTransformation->basePath = $basePath;

        return $relationshipTransformation;
    }

    /**
     * Whether the request includes this relationship's related resource here.
     *
     * The included resource's depth is the segment count of its new basePath. When a
     * max include depth is in effect, descending past it is silently skipped: the
     * linkage identifier is still returned, only the compound `included` expansion is
     * capped. This halts the default cascade at the cap and guarantees termination of
     * mutual default-include cycles.
     *
     * @param array<string, mixed> $defaultRelationships
     */
    private function includesRelated(ResourceTransformation $transformation, array $defaultRelationships): bool
    {
        $basePath = $transformation->basePath;
        $basePath .= ($basePath !== '' ? '.' : '') . $transformation->currentRelationshipName;

        $maxIncludeDepth = $transformation->maxIncludeDepth;
        $withinDepth = $maxIncludeDepth === null || \substr_count($basePath, '.') + 1 <= $maxIncludeDepth;

        return $withinDepth && $transformation->request->isIncludedRelationship(
            $transformation->basePath,
            $transformation->currentRelationshipName,
            $defaultRelationships,
        );
    }

    /**
     * Whether the caller's token may read the related object's type, when the server
     * enforces scopes. An included resource it may not read is left out of `included`;
     * its identifier stays in the linkage.
     */
    private function readableByCaller(ResourceTransformation $transformation, mixed $object): bool
    {
        if ($transformation->scopes === null || $this->resource === null) {
            return true;
        }

        return $this->typeReadableByCaller($transformation, $this->resource->getType($object));
    }

    private function typeReadableByCaller(ResourceTransformation $transformation, string $type): bool
    {
        $scopes = $transformation->scopes;

        return $scopes === null || $scopes->canInclude($transformation->request, $type, $this instanceof ToManyRelationship);
    }
}
