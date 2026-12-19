<?php

declare(strict_types=1);

namespace haddowg\JsonApi\OpenApi;

use haddowg\JsonApi\Exception\ErrorDescriptor;
use haddowg\JsonApi\OpenApi\Metadata\ActionScope;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresAlwaysCounted;
use haddowg\JsonApi\OpenApi\Metadata\OperationType;
use haddowg\JsonApi\OpenApi\Metadata\RelationMetadataInterface;
use haddowg\JsonApi\OpenApi\Metadata\ServerMetadataInterface;
use haddowg\JsonApi\OpenApi\Metadata\TypeMetadataInterface;
use haddowg\JsonApi\Pagination\CursorPaginationProfile;
use haddowg\JsonApi\Resource\DocumentMeta;
use haddowg\JsonApi\Resource\Field\AbstractFieldValue;
use haddowg\JsonApi\Resource\Field\ArrayHash;
use haddowg\JsonApi\Resource\Field\ArrayList;
use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\FieldInterface;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Map;
use haddowg\JsonApi\Resource\Field\Obj;
use haddowg\JsonApi\Resource\Field\OneOf;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Resource\Field\Union;
use haddowg\JsonApi\Resource\Link\DeclaredLink;
use haddowg\JsonApi\Resource\MetaContext;
use haddowg\JsonApi\Resource\MetaShape;
use haddowg\JsonApi\Schema\Profile\CountableProfile;

/**
 * Builds the example documents an operation's request and response media types carry,
 * from the examples the server's fields and error descriptors declare. Nothing is
 * invented: a value the document needs and no declaration supplies is recorded as a miss,
 * and {@see attempt()} then returns no document at all.
 *
 * The documents mirror what the server renders: member order, the links it builds (in
 * its link form, with their `describedby`), and the pagination links and `meta.page` its
 * paginators write. A collection shows page two of a larger set holding one resource.
 *
 * @internal
 */
final class ExampleDocumentBuilder
{
    /**
     * The `page[after]` of the cursor page a collection example shows: the page holding
     * the rows between the two cursors {@see LinkSchemaProjector::pageExampleQueries()}
     * links to.
     */
    private const CURSOR_REQUEST = 'eyJpZCI6MTB9';

    /**
     * The URL and expiry an action's location document example carries: the URL a real
     * action hands out is not knowable from metadata, so every example shows this one.
     */
    private const LOCATION_HREF = 'https://storage.example.com/downloads/example?signature=example';

    private const LOCATION_EXPIRES_AT = '2030-01-01T00:00:00+00:00';

    /** @var array<string, TypeMetadataInterface> */
    private array $types = [];

    /** @var array<string, array{string, string}> */
    private array $misses = [];

    private readonly SchemaProjector $schemas;

    public function __construct(
        private readonly ServerMetadataInterface $server,
        private readonly LinkSchemaProjector $links,
    ) {
        $this->schemas = new SchemaProjector();
        foreach ($server->types() as $type) {
            $this->types[$type->type()] = $type;
        }
    }

    /**
     * Runs `$build` and returns what it built with the misses it recorded, each a
     * `[type, field]` pair. The value is `null` whenever anything was missed.
     *
     * @template T
     *
     * @param \Closure(): T $build
     *
     * @return array{T|null, list<array{string, string}>}
     */
    public function attempt(\Closure $build): array
    {
        $previous = $this->misses;
        $this->misses = [];

        try {
            $value = $build();
            $misses = \array_values($this->misses);

            return [$misses === [] ? $value : null, $misses];
        } finally {
            $this->misses = $previous;
        }
    }

    public function type(string $type): ?TypeMetadataInterface
    {
        return $this->types[$type] ?? null;
    }

    // ---- Documents --------------------------------------------------------------

    /**
     * A document whose primary data is one `$type` resource, produced by a request to
     * `$path`.
     *
     * @return array<string, mixed>
     */
    public function resourceDocument(TypeMetadataInterface $type, string $path, ?OperationReference $operation, bool $selfLink = true): array
    {
        $document = ['data' => $this->resource($type)];
        $links = $selfLink ? ['self' => $this->links->renderedLink($path, $operation)] : [];

        return $this->finish($document, $this->withDescribedBy($links, $operation), []);
    }

    /**
     * The location document an action answering with a URL renders for a request to
     * `$path`: a fixed example URL, typed with the declared `$mediaType`.
     *
     * @return array<string, mixed>
     */
    public function locationDocument(string $path, OperationReference $operation, string $mediaType): array
    {
        $location = ['href' => self::LOCATION_HREF, 'type' => $mediaType, 'meta' => ['expiresAt' => self::LOCATION_EXPIRES_AT]];

        return $this->finish(
            [],
            $this->withDescribedBy(['self' => $this->links->renderedLink($path, $operation), 'location' => $location], $operation),
            ['expiresAt' => self::LOCATION_EXPIRES_AT],
        );
    }

    /**
     * A document whose primary data is a page of `$type` resources, produced by a
     * request to `$path`. `$collection` is the type or relation whose collection it is,
     * which says whether that collection carries its total (see {@see paginated()}).
     * `$id` replaces the type's `Id` example as the resource's id.
     *
     * @return array<string, mixed>
     */
    public function collectionDocument(TypeMetadataInterface $type, string $path, OperationReference $operation, ?Schema $pageSchema, TypeMetadataInterface|RelationMetadataInterface $collection, ?string $id = null): array
    {
        $document = ['data' => [$this->resource($type, $id)]];

        return $this->paginated($document, $path, $operation, $pageSchema, $collection, 1);
    }

    /**
     * The related endpoint's document: the related resource for a to-one, a page of one
     * for a to-many. The resource's id is the one the relation's linkage shows, so a
     * declared {@see RelationFacts::declaredExampleId()} replaces the related type's own
     * ({@see RelationFacts::exampleId()}).
     *
     * @return array<string, mixed>
     */
    public function relatedDocument(TypeMetadataInterface $owner, RelationMetadataInterface $relation): array
    {
        $segment = RelationFacts::uriFieldName($relation);
        $singleton = OperationEnumerator::isSingleton($owner);
        $path = $this->path(PathTemplate::related($owner->uriType(), $segment, $singleton), $this->id($owner));
        $operation = OperationReference::fetchRelated($owner->uriType(), $segment, $singleton);
        $related = $this->relatedType($owner, $relation);

        if ($relation->isToMany()) {
            if ($related === null) {
                return [];
            }

            return $this->collectionDocument($related, $path, $operation, $relation->pageSchema(), $relation, $this->relationExampleId($relation, $related));
        }

        return $this->finish(
            ['data' => $related === null ? null : $this->resource($related, $this->relationExampleId($relation, $related))],
            $this->withDescribedBy(['self' => $this->links->renderedLink($path, $operation)], $operation),
            [],
        );
    }

    /**
     * The relationship endpoint's document: the relation's linkage, with the links the
     * relationship object renders. A read of a paginated to-many is a page of linkage.
     *
     * @return array<string, mixed>
     */
    public function relationshipDocument(TypeMetadataInterface $owner, RelationMetadataInterface $relation, bool $reading, bool $clearing = false): array
    {
        $id = $this->id($owner);
        $segment = RelationFacts::uriFieldName($relation);
        $singleton = OperationEnumerator::isSingleton($owner);
        $operation = OperationReference::fetchRelationship($owner->uriType(), $segment, $singleton);
        $path = $this->path(PathTemplate::relationship($owner->uriType(), $segment, $singleton), $id);

        // A read of a relation declared to show empty shows it empty; a write's answer
        // shows the linkage its request sent, which is `null` where a replacement may
        // only clear the relation.
        $empty = ($reading && RelationFacts::exemplifiesEmpty($owner, $relation))
            || (!$reading && $clearing && RelationFacts::isClearOnlyOnUpdate($owner, $relation));
        $linkage = $empty ? RelationFacts::emptyLinkage($relation) : $this->linkage($owner, $relation, RepresentationContext::Read);
        if ($linkage === false) {
            // The related type is not registered here, so only the relation can name an id.
            $this->miss($owner->type(), $relation->name());
            $linkage = null;
        }

        $document = ['data' => $linkage];
        $links = $this->relationshipLinks($owner, $relation, $id);

        // An empty page has no next page to show, so it renders as the first.
        if ($reading && !$empty && $relation->isToMany() && $relation->pageSchema() !== null) {
            $document['links'] = $links;

            return $this->paginated($document, $path, $operation, $relation->pageSchema(), $relation, \is_array($linkage) ? \count($linkage) : 0);
        }

        $links['self'] ??= $this->links->renderedLink($path, $operation);

        return $this->finish($document, $this->withDescribedBy($links, $operation), []);
    }

    /**
     * The example of a relationship object whose identifiers carry `meta`: `{data: <member>}`
     * for a to-one and `{data: [<member>]}` for a to-many, its member carrying the
     * `meta.pivot` and declared identifier meta a read renders.
     * `null` when the member has no id or a value it renders has no example.
     *
     * @return array{data: array<string, mixed>|list<array<string, mixed>>}|null
     */
    public function relationshipObject(TypeMetadataInterface $owner, RelationMetadataInterface $relation): ?array
    {
        [$linkage] = $this->attempt(fn(): array|false => $this->linkage($owner, $relation, RepresentationContext::Read));

        return \is_array($linkage) ? ['data' => $linkage] : null;
    }

    /**
     * A relationship mutation's request document: the linkage to write. A full
     * replacement (`$replacing`) whose one-member linkage falls outside the relation's
     * item bounds has no example.
     *
     * @return array<string, mixed>
     */
    public function relationshipRequest(TypeMetadataInterface $owner, RelationMetadataInterface $relation, bool $replacing = false): array
    {
        if ($replacing && RelationFacts::isClearOnlyOnUpdate($owner, $relation)) {
            return ['data' => null];
        }

        $linkage = $this->linkage($owner, $relation, RepresentationContext::Update);
        if ($linkage === false || ($replacing && !self::withinItemBounds($owner, $relation, $linkage, creating: false))) {
            // The related type is not registered here, so only the relation can name an id,
            // or the example's one member is not a membership the write accepts.
            $this->miss($owner->type(), $relation->name());
            $linkage = null;
        }

        return ['data' => $linkage];
    }

    /**
     * A create or update request document for `$type`: the members a write may set.
     *
     * @return array<string, mixed>
     */
    public function writeDocument(TypeMetadataInterface $type, bool $creating): array
    {
        $context = $creating ? RepresentationContext::Create : RepresentationContext::Update;
        $resource = ['type' => $type->type()];
        if (!$creating || $type->allowsClientId() || $type->requiresClientId()) {
            $resource['id'] = $this->id($type);
        }

        $attributes = $this->attributes($type, $context);
        if ($attributes !== []) {
            $resource['attributes'] = $attributes;
        }

        $relationships = [];
        foreach ($type->relations() as $relation) {
            // A relation declared to show empty is left out, as a write may leave out any.
            if (($creating ? RelationFacts::isReadOnlyOnCreate($type, $relation) : !$relation->allowsReplace()) || RelationFacts::exemplifiesEmpty($type, $relation)) {
                continue;
            }
            $linkage = $this->linkage($type, $relation, $context);
            // A relation whose target the server does not register has no id to show, one
            // whose item bounds the example's one member falls outside has no membership to
            // show, and a write may leave any relationship out.
            if ($linkage !== false && self::withinItemBounds($type, $relation, $linkage, $creating)) {
                $relationships[$relation->name()] = ['data' => $linkage];
            }
        }
        if ($relationships !== []) {
            $resource['relationships'] = $relationships;
        }

        $meta = $this->metaMembers(TypedRequestMeta::forResource($type, MetaContext::write($creating ? OperationType::Create : OperationType::Update)), true, $creating, $type->type(), 'data.meta');
        if ($meta !== []) {
            $resource['meta'] = $meta;
        }

        return ['data' => $resource];
    }

    /**
     * A request document carrying the declared members of its top-level `meta`: `$document`
     * with them added, or a meta-only document when the write takes none.
     *
     * @param array<string, mixed>|null $document
     *
     * @return array<string, mixed>|null
     */
    public function withRequestMeta(?array $document, MetaShape $meta, string $type): ?array
    {
        if ($meta->isEmpty()) {
            return $document;
        }
        $members = $this->metaMembers($meta, true, true, $type, 'meta');
        if ($members === []) {
            return $document;
        }

        return [...($document ?? []), 'meta' => $members];
    }

    /**
     * The example members of a declared `meta` object: each member the direction shows that
     * declares an example, and each required one, which records a miss when it declares none.
     *
     * @return array<string, mixed>
     */
    private function metaMembers(MetaShape $meta, bool $writing, bool $creating, string $type, string $path): array
    {
        $members = [];
        $fields = $writing ? $meta->writableFields($creating) : $meta->fields;
        foreach ($fields as $field) {
            $context = $writing ? ($creating ? RepresentationContext::Create : RepresentationContext::Update) : RepresentationContext::Read;
            if (!$this->appears($field, $context)) {
                continue;
            }
            if ($field->hasExample() || $this->schemas->isRequired($field, $writing ? $creating : true)) {
                $members[$field->name()] = $this->value($field, $context, $type, $path . '.' . $field->name());
            }
        }

        return $members;
    }

    /**
     * Whether an example linkage holds as many members as the relation's item bounds
     * allow for the write.
     *
     * @param array<string, mixed>|list<array<string, mixed>>|null $linkage
     */
    private static function withinItemBounds(TypeMetadataInterface $type, RelationMetadataInterface $relation, ?array $linkage, bool $creating): bool
    {
        if (!$relation->isToMany() || $linkage === null) {
            return true;
        }
        ['min' => $min, 'max' => $max] = RelationFacts::itemBounds($type, $relation, $creating);
        $count = \count($linkage);

        return ($min === null || $count >= $min) && ($max === null || $count <= $max);
    }

    /**
     * `$document` with the declared members of its top-level `meta` in place, before the
     * members core writes there. A member with a declared example shows it; a required one
     * without is a miss, reported against `$type`; an optional one without is left out.
     *
     * @param array<string, mixed> $document
     *
     * @return array<string, mixed>
     */
    public function withDocumentMeta(array $document, DocumentMeta $meta, string $type): array
    {
        if ($document === [] || $meta->isEmpty()) {
            return $document;
        }

        $members = $this->documentMetaMembers($meta, $type);
        if ($members === []) {
            return $document;
        }

        $existing = $document['meta'] ?? [];
        $jsonApi = $document['jsonapi'] ?? null;
        unset($document['meta'], $document['jsonapi']);
        $document['meta'] = [...$members, ...(\is_array($existing) ? $existing : [])];
        if ($jsonApi !== null) {
            $document['jsonapi'] = $jsonApi;
        }

        return $document;
    }

    /**
     * A meta-only document carrying the declared members of its `meta`.
     *
     * @return array<string, mixed>
     */
    public function metaDocument(DocumentMeta $meta, string $type): array
    {
        $members = $this->documentMetaMembers($meta, $type);

        return ['meta' => $members === [] ? new \stdClass() : $members, 'jsonapi' => $this->jsonApi([])];
    }

    /**
     * @return array<string, mixed>
     */
    private function documentMetaMembers(DocumentMeta $meta, string $type): array
    {
        $members = [];
        foreach ($meta->fields as $field) {
            if ($this->appears($field, RepresentationContext::Read) && ($field->hasExample() || $this->schemas->isRequired($field, true))) {
                $members[$field->name()] = $this->value($field, RepresentationContext::Read, $type, 'meta.' . $field->name());
            }
        }

        return $members;
    }

    /**
     * An error document carrying the one error object `$descriptor` describes.
     *
     * @return array<string, mixed>
     */
    public function errorDocument(ErrorDescriptor $descriptor): array
    {
        $error = [
            'status' => (string) $descriptor->status,
            'code' => $descriptor->code,
            'title' => $descriptor->title,
        ];
        if ($descriptor->exampleDetail !== null) {
            $error['detail'] = $descriptor->exampleDetail;
        }
        if ($descriptor->source !== null) {
            if ($descriptor->exampleSource === null) {
                $this->miss($descriptor->code, 'source');
            }
            $error['source'] = [$descriptor->source->value => $descriptor->exampleSource ?? ''];
        }
        $meta = [];
        foreach ($descriptor->meta as $member) {
            if ($member->hasExample()) {
                $meta[$member->name()] = self::shaped($member, $member->getExample());
            } elseif ($this->schemas->isRequired($member, true)) {
                $this->miss($descriptor->code, 'meta.' . $member->name());
            }
        }
        if ($meta !== []) {
            $error['meta'] = $meta;
        }

        return ['errors' => [$error], 'jsonapi' => $this->jsonApi([])];
    }

    // ---- Resource objects -------------------------------------------------------

    /**
     * A response resource object of `$type`: what a read renders with no sparse
     * fieldset, so a write-only or sparse-by-default member is left out. `$id` replaces
     * the type's `Id` example, as a relation's declared example id does on its related
     * endpoint.
     *
     * @return array<string, mixed>
     */
    public function resource(TypeMetadataInterface $type, ?string $id = null): array
    {
        $id ??= $this->id($type);
        $resource = ['type' => $type->type(), 'id' => $id];
        // A type with no `self` and no declared links renders no `links` member at all.
        $links = $this->resourceLinks($type, $id);
        if ($links !== []) {
            $resource['links'] = $links;
        }

        $attributes = $this->attributes($type, RepresentationContext::Read);
        if ($attributes !== []) {
            $resource['attributes'] = $attributes;
        }

        $relationships = [];
        foreach ($type->relations() as $relation) {
            if (RelationFacts::isWriteOnly($relation)) {
                continue;
            }
            $object = $this->relationshipLinks($type, $relation, $id);
            $object = $object === [] ? [] : ['links' => $object];
            // A queried relation renders its linkage only on its own endpoints.
            $linkage = match (true) {
                RelationFacts::queriesMembers($relation) => false,
                RelationFacts::exemplifiesEmpty($type, $relation) => RelationFacts::emptyLinkage($relation),
                default => $this->linkage($type, $relation, RepresentationContext::Read),
            };
            if ($linkage !== false) {
                $object['data'] = $linkage;
            }
            // A relationship object renders at least one member; one with neither links
            // nor a showable linkage is left out.
            if ($object !== []) {
                $relationships[$relation->name()] = $object;
            }
        }
        if ($relationships !== []) {
            $resource['relationships'] = $relationships;
        }

        $meta = $this->metaMembers(TypedRequestMeta::forResource($type, MetaContext::read()), false, true, $type->type(), 'meta');
        if ($meta !== []) {
            $resource['meta'] = $meta;
        }

        return $resource;
    }

    /**
     * The id example of `$type`: its {@see Id} field's declared example.
     */
    public function id(TypeMetadataInterface $type): string
    {
        $id = self::idExample($type);
        if ($id === null) {
            $this->miss($type->type(), 'id');
        }

        return $id ?? '';
    }

    /**
     * The id example `$type`'s `Id` field declares, or `null` when it declares none.
     */
    public static function idExample(TypeMetadataInterface $type): ?string
    {
        foreach ($type->fields() as $field) {
            if ($field instanceof Id && $field->hasExample()) {
                $example = $field->getExample();
                if (\is_string($example) && $example !== '' || \is_int($example)) {
                    return (string) $example;
                }
            }
        }

        return null;
    }

    /**
     * A path template with `$id` in place of `{id}`.
     */
    public function path(string $template, string $id): string
    {
        return \str_replace(PathTemplate::ID, \rawurlencode($id), $template);
    }

    /**
     * @return array<string, mixed>
     */
    private function resourceLinks(TypeMetadataInterface $type, string $id): array
    {
        $uriType = $type->uriType();
        $singleton = OperationEnumerator::isSingleton($type);
        $links = !LinkSchemaProjector::rendersSelfLink($type)
            ? []
            : ['self' => $this->links->renderedLink($this->path(PathTemplate::resource($uriType, $singleton), $id), OperationReference::fetchOne($uriType, $singleton))];

        foreach (LinkSchemaProjector::declaredLinksOf($type) as $link) {
            $links[$link->name] = $this->declaredLink($type, $link);
        }

        foreach (LinkSchemaProjector::actionLinksOf($type) as $name => ['action' => $action]) {
            $links[$name] = $this->links->renderedLink(
                $this->path(PathTemplate::action($uriType, $action->path(), ActionScope::Resource, $singleton), $id),
                OperationReference::action($uriType, $action->path(), ActionScope::Resource, $action->methods()[0], $singleton),
            );
        }

        return $links;
    }

    /**
     * A declared link as a response renders it, from its `href` example and each meta
     * member's example. A declared link is part of the resource's default rendering, the
     * way an attribute is, so a missing example is a miss like any other.
     *
     * @return string|array<string, mixed>
     */
    private function declaredLink(TypeMetadataInterface $type, DeclaredLink $link): string|array
    {
        $path = 'links.' . $link->name;
        if ($link->example === null) {
            $this->miss($type->type(), $path);
        }
        if (!$link->rendersAsObject()) {
            return $link->example ?? '';
        }

        $value = ['href' => $link->example ?? '', ...$link->staticMembers()];
        $meta = [];
        foreach ($link->meta as $member) {
            if ($this->appears($member, RepresentationContext::Read)) {
                $meta[$member->name()] = $this->value($member, RepresentationContext::Read, $type->type(), $path . '.meta.' . $member->name());
            }
        }
        if ($meta !== []) {
            $value['meta'] = $meta;
        }
        if ($link->describedBy !== null) {
            $value['describedby'] = $link->describedBy;
        }

        return $value;
    }

    /**
     * The by-convention links a relationship object renders.
     *
     * @return array<string, mixed>
     */
    private function relationshipLinks(TypeMetadataInterface $owner, RelationMetadataInterface $relation, string $id): array
    {
        $uriType = $owner->uriType();
        $segment = RelationFacts::uriFieldName($relation);
        $singleton = OperationEnumerator::isSingleton($owner);
        $links = [];
        if ($relation->exposesRelationshipEndpoint()) {
            $links['self'] = $this->links->renderedLink(
                $this->path(PathTemplate::relationship($uriType, $segment, $singleton), $id),
                OperationReference::fetchRelationship($uriType, $segment, $singleton),
            );
        }
        if ($relation->exposesRelatedEndpoint() && !RelationFacts::isWriteOnly($relation)) {
            $links['related'] = $this->links->renderedLink(
                $this->path(PathTemplate::related($uriType, $segment, $singleton), $id),
                OperationReference::fetchRelated($uriType, $segment, $singleton),
            );
        }

        return $links;
    }

    /**
     * The related type a relation's example shows: its first, for a polymorphic one.
     */
    private function relatedType(TypeMetadataInterface $owner, RelationMetadataInterface $relation): ?TypeMetadataInterface
    {
        $related = $relation->relatedTypes()[0] ?? null;

        return $related === null ? null : $this->type($related);
    }

    /**
     * A relation's linkage `data`: one identifier of its (first) related type, in a list
     * for a to-many, carrying the pivot fields a pivot-backed relation renders or accepts
     * in `meta.pivot` and, on a read, the identifier meta members it declares. The id is
     * {@see RelationFacts::exampleId()}. `false` when the related type is not registered here and the
     * relation declares none, so there is no id to show.
     *
     * @return array<string, mixed>|list<array<string, mixed>>|false
     */
    private function linkage(TypeMetadataInterface $owner, RelationMetadataInterface $relation, RepresentationContext $context): array|false
    {
        $relatedType = $relation->relatedTypes()[0] ?? null;
        if ($relatedType === null) {
            return false;
        }
        $id = $this->relationExampleId($relation, $this->type($relatedType));
        if ($id === null) {
            return false;
        }

        $identifier = ['type' => $relatedType, 'id' => $id];
        $meta = [];
        if ($context === RepresentationContext::Read) {
            foreach (RelationFacts::identifierMetaFields($relation) as $field) {
                if ($this->appears($field, RepresentationContext::Read)) {
                    $meta[$field->name()] = $this->value($field, $context, $owner->type(), $relation->name() . '.meta.' . $field->name());
                }
            }
        }
        if (RelationFacts::hasPivot($relation)) {
            $pivot = [];
            foreach ($relation->pivotFields() as $field) {
                if (!$this->appears($field, $context === RepresentationContext::Read ? RepresentationContext::Read : null)) {
                    continue;
                }
                if ($context !== RepresentationContext::Read && BelongsToMany::isComputedPivotField($field)) {
                    continue;
                }
                $pivot[$field->name()] = $this->value($field, $context, $owner->type(), $relation->name() . '.pivot.' . $field->name());
            }
            $meta['pivot'] = $pivot === [] ? new \stdClass() : $pivot;
        }
        if ($meta !== []) {
            $identifier['meta'] = $meta;
        }

        return $relation->isToMany() ? [$identifier] : $identifier;
    }

    /**
     * The attributes of `$type` in one representation, keyed by member name.
     *
     * @return array<string, mixed>
     */
    private function attributes(TypeMetadataInterface $type, RepresentationContext $context): array
    {
        $attributes = [];
        foreach ($type->fields() as $field) {
            if ($field instanceof Id || $field instanceof RelationInterface || !$this->appears($field, $context)) {
                continue;
            }
            if ($context === RepresentationContext::Read && $field->isSparseByDefault()) {
                continue;
            }
            $attributes[$field->name()] = $this->value($field, $context, $type->type(), $field->name());
        }

        return $attributes;
    }

    /**
     * Whether a field appears in a representation. `null` stands for any write, the way a
     * pivot field one of the two writes may set is accepted on a relationship mutation.
     */
    private function appears(FieldInterface $field, ?RepresentationContext $context): bool
    {
        if ($field->isHidden()) {
            return false;
        }

        return match ($context) {
            RepresentationContext::Read => !$field->isWriteOnly(),
            RepresentationContext::Create => !$field->isReadOnly(true),
            RepresentationContext::Update => !$field->isReadOnly(false),
            null => !$field->isReadOnly(true) || !$field->isReadOnly(false),
        };
    }

    /**
     * A field's example value: its own declared example, else for a nested object one
     * built from the children the representation shows, else a miss.
     */
    private function value(FieldInterface $field, RepresentationContext $context, string $type, string $path): mixed
    {
        if ($field->hasExample()) {
            return self::shaped($field, $field->getExample());
        }

        // A serialize hook shapes the read value itself, so its children say nothing about
        // it. A computed or extracted value still renders through the children.
        $hooked = $context === RepresentationContext::Read && $field instanceof AbstractFieldValue && $field->rendersThroughSerializeHook();

        if (!$hooked && $field instanceof ArrayList && $field->element() !== null) {
            return [$this->value($field->element(), $context, $type, $path)];
        }

        $union = $field instanceof ArrayList ? $field->elementUnion() : null;
        if (!$hooked && $union !== null && $this->unionExample($union) !== null) {
            return [$this->value($union, $context, $type, $path)];
        }

        if (!$hooked && $field instanceof Union) {
            $member = $this->unionExample($field);
            if ($member !== null) {
                return $this->value($member, $context, $type, $path);
            }
        }

        if (!$hooked && $field instanceof OneOf) {
            foreach ($field->variants() as $variant => $shape) {
                $nested = $this->nested($shape->children(), $context, $type, $path);
                $discriminator = $field->discriminatorName();

                return match (true) {
                    $discriminator !== null => [$discriminator => $variant, ...$nested],
                    $nested === [] => new \stdClass(),
                    default => $nested,
                };
            }
        }

        if (!$hooked && ($field instanceof Obj || $field instanceof Map) && $field->children() !== []) {
            $nested = $this->nested($field->children(), $context, $type, $path);

            return $nested === [] ? new \stdClass() : $nested;
        }

        $this->miss($type, $path);

        return null;
    }

    /**
     * A declared example in the JSON shape its field's schema gives it. An empty array is an
     * empty list to the serializer, so an object-shaped field's becomes an empty object, and a
     * list's elements and an object's members are shaped by their own fields.
     */
    private static function shaped(FieldInterface $field, mixed $value): mixed
    {
        if (!\is_array($value)) {
            return $value;
        }
        if ($field instanceof ArrayList) {
            $element = $field->element();

            return $element === null || !\array_is_list($value)
                ? $value
                : \array_map(static fn(mixed $item): mixed => self::shaped($element, $item), $value);
        }
        if ($value === [] && ($field instanceof Obj || $field instanceof Map || $field instanceof ArrayHash || $field instanceof OneOf)) {
            return new \stdClass();
        }
        if ($field instanceof Obj && !\array_is_list($value)) {
            foreach ($field->children() as $child) {
                if (\array_key_exists($child->name(), $value)) {
                    $value[$child->name()] = self::shaped($child, $value[$child->name()]);
                }
            }
        }

        return $value;
    }

    /**
     * The first member of a union, in member order, an example can be built from: one
     * declaring its own, or a list of a union that has one.
     */
    private function unionExample(Union $union): ?FieldInterface
    {
        if ($union->hasExample()) {
            return $union;
        }

        foreach ($union->members() as $member) {
            $element = $member instanceof ArrayList ? $member->elementUnion() : null;
            if ($member->hasExample() || ($element !== null && $this->unionExample($element) !== null)) {
                return $member;
            }
        }

        return null;
    }

    /**
     * @param list<FieldInterface> $children
     *
     * @return array<string, mixed>
     */
    private function nested(array $children, RepresentationContext $context, string $type, string $path): array
    {
        $nested = [];
        foreach ($children as $child) {
            if ($this->appears($child, $context)) {
                $nested[$child->name()] = $this->value($child, $context, $type, $path . '.' . $child->name());
            }
        }

        return $nested;
    }

    // ---- Pagination and document members ----------------------------------------

    /**
     * Adds the links and `meta` a paginated read renders to `$document`, for the page two
     * of a collection a request to `$path` produced. An unpaginated collection is fetched
     * whole, so it always carries its total.
     *
     * A paginated collection carries its total when its paginator always counts
     * ({@see DeclaresAlwaysCounted}), as every request then gets it. Otherwise a countable
     * collection on a server that registers the Countable profile shows the total a
     * `withCount=_self_` request gets, and any other shows the count-free page.
     *
     * @param array<string, mixed> $document
     *
     * @return array<string, mixed>
     */
    private function paginated(array $document, string $path, OperationReference $operation, ?Schema $pageSchema, TypeMetadataInterface|RelationMetadataInterface $collection, int $count): array
    {
        $always = $collection instanceof DeclaresAlwaysCounted && $collection->alwaysCounts();
        $requested = !$always && $collection->isCountable() && \in_array(CountableProfile::URI, $this->server->profiles(), true);

        /** @var array<string, mixed> $links */
        $links = $document['links'] ?? [];
        unset($document['links']);

        if ($pageSchema === null) {
            $links['self'] = $this->links->renderedLink($path, $operation);

            return $this->finish($document, $this->withDescribedBy($links, $operation), ['total' => $count]);
        }

        $data = $document['data'] ?? null;
        $first = \is_array($data) && \is_array($data[0] ?? null) ? $data[0]['id'] ?? null : null;
        $page = $this->page($pageSchema, $always || $requested, \is_string($first) ? $first : null, $requested);
        if ($page === null) {
            $links['self'] = $this->links->renderedLink($path, $operation);

            return $this->finish($document, $this->withDescribedBy($links, $operation), []);
        }

        $query = $page['request'];
        if ($requested && $page['total'] !== null) {
            $query[CountableProfile::FAMILY] = CountableProfile::SELF_TOKEN;
        }
        foreach ($page['links'] as $name => $members) {
            $links[$name] = $this->links->renderedLink($path, $operation, [...$query, 'page' => $members]);
        }
        $links['self'] ??= $this->links->renderedLink($path, $operation, $query);

        $meta = $page['total'] === null ? [] : [CountableProfile::META_MEMBER => $page['total']];
        $meta['page'] = $page['meta'];

        $profiles = [];
        if ($requested && $page['total'] !== null) {
            $profiles[] = CountableProfile::URI;
        }
        if ($page['profile'] !== null && \in_array($page['profile'], $this->server->profiles(), true)) {
            $profiles[] = $page['profile'];
        }

        return $this->finish($document, $this->withDescribedBy($links, $operation), $meta, $profiles);
    }

    /**
     * What page two of a paginated collection renders under the page schema's strategy:
     * the request's `page` members, the page's links (in the order the page lists them)
     * and its `meta.page`. A counted page (`$counted`) also renders `last` and the total.
     * A cursor page names the first and last rows it holds by id, here `$firstId` for
     * both, since the example shows one. It is counted only when a client asks
     * (`$requested`), and its total stays out of `meta.page`. `null` for a strategy the
     * schema does not name, whose page the projector cannot show.
     *
     * @return array{request: array<string, mixed>, links: array<string, array<string, int|string>>, meta: array<string, mixed>, total: int|null, profile: string|null}|null
     */
    private function page(Schema $pageSchema, bool $counted, ?string $firstId, bool $requested): ?array
    {
        $paginator = $pageSchema->extension('paginator');
        if (\is_array($paginator) && ($paginator['strategy'] ?? null) === 'multi') {
            $pageSchema = LinkSchemaProjector::defaultMenuBranch($pageSchema, $paginator['default'] ?? null);
            $paginator = $pageSchema?->extension('paginator');
        }
        if ($pageSchema === null || !\is_array($paginator) || !\is_array($paginator['keys'] ?? null)) {
            return null;
        }

        $queries = LinkSchemaProjector::pageExampleQueries($pageSchema);
        /** @var array<string, mixed> $keys */
        $keys = $paginator['keys'];
        $key = static fn(string $role): ?string => isset($keys[$role]) && \is_string($keys[$role]) ? $keys[$role] : null;

        switch ($paginator['strategy'] ?? null) {
            case 'page':
                $number = $key('number');
                $sizeKey = $key('size');
                $size = $sizeKey === null ? null : LinkSchemaProjector::propertyDefault($pageSchema, $sizeKey);
                if ($number === null || $sizeKey === null || $size === null || $queries === []) {
                    return null;
                }
                $current = [$number => 2, $sizeKey => $size];
                $meta = ['currentPage' => 2, 'perPage' => $size, 'from' => $size + 1, 'to' => 2 * $size];
                if ($counted) {
                    $meta += ['total' => 5 * $size, 'lastPage' => 5];
                }

                return $this->pageResult($current, $queries, $meta, $counted ? 5 * $size : null);
            case 'fixed':
                // A fixed page's size is the server's and the schema does not carry it, so
                // the total it would render cannot be shown: the example is count-free.
                $number = $key('number');
                if ($number === null || $queries === []) {
                    return null;
                }

                return $this->pageResult([$number => 2], $queries, ['currentPage' => 2], null);
            case 'offset':
                $offset = $key('offset');
                $limitKey = $key('limit');
                if ($offset === null || $limitKey === null || $queries === []) {
                    return null;
                }
                $limit = (int) ($queries['first'][$limitKey] ?? 10);
                $meta = ['offset' => $limit, 'limit' => $limit, 'from' => $limit + 1, 'to' => 2 * $limit];
                if ($counted) {
                    $meta['total'] = 5 * $limit;
                }

                return $this->pageResult([$offset => $limit, $limitKey => $limit], $queries, $meta, $counted ? 5 * $limit : null);
            case 'cursor':
                $after = $key('after');
                if ($after === null || $queries === []) {
                    return null;
                }
                $sizeKey = $key('size');
                $size = $sizeKey === null ? null : LinkSchemaProjector::propertyDefault($pageSchema, $sizeKey);
                $request = [$after => self::CURSOR_REQUEST, ...($sizeKey !== null && $size !== null ? [$sizeKey => $size] : [])];
                $meta = $size === null ? [] : ['perPage' => $size];
                if ($firstId !== null) {
                    $meta['from'] = $firstId;
                    $meta['to'] = $firstId;
                }
                $meta['hasMore'] = true;

                return [
                    'request' => ['page' => $request],
                    'links' => $queries,
                    'meta' => $meta,
                    'total' => $requested ? 5 * (\is_int($size) ? $size : 15) : null,
                    'profile' => CursorPaginationProfile::URI,
                ];
            default:
                return null;
        }
    }

    /**
     * A count-based page: `self` leads its links, and `last` renders only when counted.
     *
     * @param array<string, int|string>                $current the page's own `page` members
     * @param array<string, array<string, int|string>> $queries
     * @param array<string, mixed>                     $meta
     *
     * @return array{request: array<string, mixed>, links: array<string, array<string, int|string>>, meta: array<string, mixed>, total: int|null, profile: string|null}
     */
    private function pageResult(array $current, array $queries, array $meta, ?int $total): array
    {
        $links = ['self' => $current];
        foreach (['first', 'prev', 'next', 'last'] as $name) {
            if (isset($queries[$name]) && ($name !== 'last' || $total !== null)) {
                $links[$name] = $queries[$name];
            }
        }

        return [
            'request' => ['page' => $current],
            'links' => $links,
            'meta' => $meta,
            'total' => $total,
            'profile' => null,
        ];
    }

    /**
     * @param array<string, mixed> $links
     *
     * @return array<string, mixed>
     */
    private function withDescribedBy(array $links, ?OperationReference $operation): array
    {
        $describedBy = $operation === null ? null : $this->links->documentDescribedBy($operation);
        if ($describedBy !== null) {
            $links['describedby'] = $describedBy;
        }

        return $links;
    }

    /**
     * Completes a document with its `links`, `meta` and `jsonapi` members, in the order the
     * server renders them.
     *
     * @param array<string, mixed> $document
     * @param array<string, mixed> $links
     * @param array<string, mixed> $meta
     * @param list<string>         $profiles the profiles the response applies
     *
     * @return array<string, mixed>
     */
    private function finish(array $document, array $links, array $meta, array $profiles = []): array
    {
        if ($links !== []) {
            $document['links'] = $links;
        }
        if ($meta !== []) {
            $document['meta'] = $meta;
        }
        $document['jsonapi'] = $this->jsonApi($profiles);

        return $document;
    }

    /**
     * @param list<string> $profiles
     *
     * @return array<string, mixed>
     */
    private function jsonApi(array $profiles): array
    {
        $jsonApi = ['version' => $this->server->jsonApiVersion()];
        if ($profiles !== []) {
            $jsonApi['profile'] = $profiles;
        }

        return $jsonApi;
    }

    /**
     * {@see RelationFacts::exampleId()}, recording the related type's missing `Id` example
     * when neither gives an id. `null` only when the related type is not registered here
     * and the relation declares no id, so there is no id to show.
     */
    private function relationExampleId(RelationMetadataInterface $relation, ?TypeMetadataInterface $related): ?string
    {
        $id = RelationFacts::exampleId($relation, $related);
        if ($id !== null || $related === null) {
            return $id;
        }
        $this->miss($related->type(), 'id');

        return '';
    }

    private function miss(string $type, string $field): void
    {
        $this->misses[$type . "\0" . $field] = [$type, $field];
    }
}
