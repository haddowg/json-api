<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Resource;

use haddowg\JsonApi\Exception\AdditionProhibited;
use haddowg\JsonApi\Exception\AttributeMemberUnrecognized;
use haddowg\JsonApi\Exception\AttributeWriteProhibited;
use haddowg\JsonApi\Exception\ClientGeneratedIdNotSupported;
use haddowg\JsonApi\Exception\ClientGeneratedIdRequired;
use haddowg\JsonApi\Exception\DataMemberMissing;
use haddowg\JsonApi\Exception\FullReplacementProhibited;
use haddowg\JsonApi\Exception\RelatedAttributeOwnerMissing;
use haddowg\JsonApi\Exception\RelationshipNotExists;
use haddowg\JsonApi\Exception\RelationshipTypeInappropriate;
use haddowg\JsonApi\Exception\RelationshipWriteProhibited;
use haddowg\JsonApi\Exception\RemovalProhibited;
use haddowg\JsonApi\Exception\ResourceIdInvalid;
use haddowg\JsonApi\Exception\ResourceIdMissing;
use haddowg\JsonApi\Exception\ResourceIdUndecodable;
use haddowg\JsonApi\Exception\ResourceTypeMissing;
use haddowg\JsonApi\Exception\ResourceTypeUnacceptable;
use haddowg\JsonApi\Hydrator\HydratorInterface;
use haddowg\JsonApi\Hydrator\UpdateRelationshipHydratorInterface;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\Field\AbstractFieldValue;
use haddowg\JsonApi\Resource\Field\Accessor;
use haddowg\JsonApi\Resource\Field\FieldInterface;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Internal\FieldDefaults;
use haddowg\JsonApi\Resource\Field\Mode;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Schema\Link\ResourceLinks;
use haddowg\JsonApi\Serializer\IncludeControlsInterface;
use haddowg\JsonApi\Serializer\SelfLinkAwareInterface;
use haddowg\JsonApi\Serializer\SerializerInterface;
use haddowg\JsonApi\Serializer\UriTypeAwareInterface;

/**
 * The recommended public surface: a single declaration of a JSON:API resource
 * type's fields that satisfies **both** the serializer
 * ({@see SerializerInterface}) and hydrator ({@see HydratorInterface})
 * contracts. Consumers extend this and implement {@see fields()}; serialization
 * and request→model hydration are derived from the field inventory.
 *
 * For cases the field DSL cannot express, register a custom
 * {@see SerializerInterface} and/or {@see HydratorInterface} alongside the
 * resource — the {@see \haddowg\JsonApi\Server\Server} resolves overrides ahead
 * of the resource fallback.
 *
 * `getAttributes()`/`getRelationships()` return callables (the contract the
 * transformer consumes); sparse-fieldset filtering and inclusion are handled by
 * the transformer reading the request, so the resource emits every non-hidden field and
 * lets the engine narrow. A field declared `notSparseField()` is emitted marked, and the
 * engine renders it whatever the fieldset lists.
 */
abstract class AbstractResource implements SerializerInterface, HydratorInterface, UpdateRelationshipHydratorInterface, UriTypeAwareInterface, SerializerResolverAwareInterface, IncludeControlsInterface, \haddowg\JsonApi\Serializer\CountableControlsInterface, \haddowg\JsonApi\Serializer\CountableSelfInterface, SelfLinkAwareInterface, \haddowg\JsonApi\Serializer\DeclaresFieldNamesInterface, \haddowg\JsonApi\Serializer\DeclaresEagerLoadsInterface, \haddowg\JsonApi\Serializer\DeclaresRelationsInterface, \haddowg\JsonApi\Serializer\RendersDeclaredLinksInterface, SingletonResourceInterface, \haddowg\JsonApi\Serializer\DeclaresDocumentMetaInterface, \haddowg\JsonApi\Serializer\DeclaresResourceMetaInterface, \haddowg\JsonApi\Hydrator\DeclaresRequestDocumentMetaInterface
{
    use RendersRelationsTrait;

    /**
     * The JSON:API resource type. Subclasses set this.
     */
    public static string $type = '';

    /**
     * The URI path segment for this resource type, used in generated links (and,
     * by hosts, routes) — e.g. `books` for the type `book`. Empty means "use
     * {@see $type}". Subclasses override to decouple the URL segment from the
     * JSON:API type (a plural, or a kebab-cased name).
     */
    public static string $uriType = '';

    /**
     * Whether this type is a singleton, served at `/{uriType}` for the caller's own resource
     * with no `{id}` segment. A singleton overrides {@see resolveSingletonId()} to name that
     * resource; see {@see SingletonResourceInterface}.
     */
    public static bool $singleton = false;

    protected ?\haddowg\JsonApi\Resource\SerializerResolverInterface $serializerResolver = null;

    /**
     * @var list<\haddowg\JsonApi\Resource\Field\FieldInterface>|null
     */
    private ?array $fieldCache = null;

    /**
     * The field inventory with each inverse relation bound, and the resolver it was bound on.
     *
     * @var array{\haddowg\JsonApi\Resource\SerializerResolverInterface, list<\haddowg\JsonApi\Resource\Field\FieldInterface>}|null
     */
    private ?array $boundFields = null;

    /**
     * @var list<\haddowg\JsonApi\Resource\Filter\FilterInterface>|null
     */
    private ?array $filterCache = null;

    /**
     * @var list<\haddowg\JsonApi\Resource\Link\DeclaredLink>|null
     */
    private ?array $linkCache = null;

    /**
     * @var list<\haddowg\JsonApi\Resource\Link\ActionLink>|null
     */
    private ?array $actionLinkCache = null;

    /**
     * Each attribute field as it renders under a server default output zone, keyed by
     * zone then field name. The original is kept beside it so a field a subclass
     * rebuilds is never answered from a stale entry.
     *
     * @var array<string, array<string, array{\haddowg\JsonApi\Resource\Field\FieldInterface, \haddowg\JsonApi\Resource\Field\FieldInterface}>>
     */
    private array $outputTimezoneFieldCache = [];

    /**
     * Whether the primary collection is client-countable via `?withCount=_self_`,
     * set by {@see countable()}. Off by default — counting is opt-in.
     */
    private bool $isCountable = false;

    /**
     * The resource's field inventory (attributes + relationships). Each entry may
     * be a **field builder** ({@see \haddowg\JsonApi\Resource\Field\FieldBuilderInterface}
     * — what `Str::make(…)->…` returns) or an already-built
     * {@see \haddowg\JsonApi\Resource\Field\FieldInterface}; {@see allFields()}
     * builds any builder into its value object before use.
     *
     * @return list<\haddowg\JsonApi\Resource\Field\FieldInterface|\haddowg\JsonApi\Resource\Field\FieldBuilderInterface>
     */
    abstract public function fields(): array;

    /**
     * The filters this resource exposes (metadata; execution lives in adapter
     * handlers). Default: none. Each entry may be a **filter builder**
     * ({@see \haddowg\JsonApi\Resource\Filter\FilterBuilderInterface} — what
     * `Where::make(…)->…` returns) or an already-built
     * {@see \haddowg\JsonApi\Resource\Filter\FilterInterface}; {@see allFilters()}
     * builds any builder into its value object before use.
     *
     * @return list<\haddowg\JsonApi\Resource\Filter\FilterInterface|\haddowg\JsonApi\Resource\Filter\FilterBuilderInterface>
     */
    public function filters(): array
    {
        return [];
    }

    /**
     * Sorts that don't map directly to a single sortable field. The base
     * already derives a {@see \haddowg\JsonApi\Resource\Sort\SortByField} for
     * every field that declared `->sortable()`; override only to add computed or
     * multi-column sorts, or a {@see \haddowg\JsonApi\Resource\Sort\SortFamily}
     * matching a family of keys by prefix.
     *
     * @return list<\haddowg\JsonApi\Resource\Sort\SortInterface>
     */
    public function sorts(): array
    {
        return [];
    }

    /**
     * The default sort order applied to a collection of this resource **only when
     * the request carries no `sort` parameter**. An explicit `?sort=` overrides it
     * entirely (the default is not appended to it).
     *
     * Each entry is a {@see \haddowg\JsonApi\Resource\Sort\SortDirective} — the
     * same shape a data layer builds for a requested sort — pairing one
     * {@see \haddowg\JsonApi\Resource\Sort\SortInterface} (any sort the resource
     * exposes, typically a {@see \haddowg\JsonApi\Resource\Sort\SortByField}) with
     * its direction, most significant first. Default: `[]` (no default order, the
     * collection is returned in storage order).
     *
     * A default sort makes an otherwise unsorted collection — and therefore its
     * pagination — deterministic. The directives are applied through the resource's
     * sort handler exactly as a requested sort would be, so a default must name a
     * sort the handler can execute.
     *
     * @return list<\haddowg\JsonApi\Resource\Sort\SortDirective>
     */
    public function defaultSort(): array
    {
        return [];
    }

    /**
     * The `sort` example the generated OpenAPI document shows for this resource's
     * collections, as the tokens a client sends (`['-publishedAt', 'title']`, a leading
     * `-` for descending). Returning `null` (the default) lets the generator derive one:
     * the declared {@see defaultSort()} when there is one, else the first sort the
     * collection accepts. A relation's related and relationship endpoints show the
     * relation's own default order before this.
     *
     * Consumed by the adapter's OpenAPI metadata source through
     * {@see \haddowg\JsonApi\OpenApi\Metadata\DeclaresSortExample}, not core's projector.
     *
     * @return list<string>|null
     */
    public function sortExample(): ?array
    {
        return null;
    }

    /**
     * A zero-ceremony default `page[size]` for this resource's primary collection.
     * When set, the base {@see pagination()} returns a page-based paginator with this
     * default size (capped by {@see $maxPerPage} when also set) instead of the server
     * default — the common case without writing a paginator. Leave `null` to inherit
     * the server default. Overriding {@see pagination()} directly replaces this
     * shorthand entirely (the explicit strategy wins).
     */
    protected ?int $perPage = null;

    /**
     * The maximum `page[size]` a client may request, applied only when {@see $perPage}
     * drives the paginator. `null` leaves the paginator's own default cap in place.
     */
    protected ?int $maxPerPage = null;

    /**
     * The pagination strategy for this resource's collections. The return value is
     * the **single source of truth** — used verbatim, with `null` meaning *no
     * pagination* (the collection is fetched whole). The base implementation returns a
     * page-based paginator when {@see $perPage} is set, otherwise the `$serverDefault`
     * argument (the {@see \haddowg\JsonApi\Server\Server}'s resolved default paginator,
     * or `null` when the server has none), so a resource:
     *
     * - sets `$perPage` → page-based with that default size (and `$maxPerPage` cap);
     * - returns `$serverDefault` (or don't override, no `$perPage`) → inherit the server default;
     * - returns a paginator → pin that strategy for this resource;
     * - returns `null` → no pagination, fetch-all (renders `meta.total` unconditionally).
     */
    public function pagination(?\haddowg\JsonApi\Pagination\PaginatorInterface $serverDefault): ?\haddowg\JsonApi\Pagination\PaginatorInterface
    {
        if ($this->perPage !== null) {
            $paginator = \haddowg\JsonApi\Pagination\PagePaginator::make()->withDefaultPerPage($this->perPage);

            return $this->maxPerPage !== null ? $paginator->withMaxPerPage($this->maxPerPage) : $paginator;
        }

        return $serverDefault;
    }

    /**
     * Declares this resource's primary collection **countable**: a client may then
     * request its total via `?withCount=_self_` (under the negotiated Countable
     * profile), which renders `meta.total` (and, when paginated, `meta.page.total`
     * + the `last` link). Off by default — counting is opt-in; an unrequested
     * collection paginates count-free. Mirrors {@see \haddowg\JsonApi\Resource\Field\AbstractRelationBuilder::countable()}
     * for relations. Fluent: returns `$this`.
     *
     * @return static
     */
    public function countable(): static
    {
        $this->isCountable = true;

        return $this;
    }

    /**
     * Whether this resource's primary collection is countable via
     * `?withCount=_self_` (see {@see countable()}). Off by default.
     */
    public function isCountable(): bool
    {
        return $this->isCountable;
    }

    /**
     * Every sort the resource accepts: the field-derived
     * {@see \haddowg\JsonApi\Resource\Sort\SortByField}s, each carrying its field's
     * description, plus any explicit {@see sorts()}. A sortable `Id` is keyed `id`, the
     * wire member it renders as, whatever its field is named, and orders by the column
     * its lookups compare ({@see \haddowg\JsonApi\Resource\Field\Id::lookupColumn()}). Keyed by sort key (later entries
     * win, so an explicit sort replaces a field's own), returned as a list; a
     * {@see \haddowg\JsonApi\Resource\Sort\SortFamilyInterface} never replaces an
     * exact sort sharing its key ({@see \haddowg\JsonApi\Resource\Sort\SortMatcher::merge()}).
     *
     * @return list<\haddowg\JsonApi\Resource\Sort\SortInterface>
     */
    public function allSorts(): array
    {
        $derived = [];
        foreach ($this->allFields() as $field) {
            if ($field->isSortable()) {
                // The id is always the wire member `id`, whatever its field is named, and
                // sorts by the column its lookups compare.
                $sort = $field instanceof \haddowg\JsonApi\Resource\Field\Id
                    ? \haddowg\JsonApi\Resource\Sort\SortByField::make('id', $field->lookupColumn())
                    : \haddowg\JsonApi\Resource\Sort\SortByField::make(
                        $field->name(),
                        $field->column() ?? $field->name(),
                    );
                $description = $field->getDescription();
                if ($description !== null && $description !== '') {
                    $sort = $sort->describedAs($description);
                }
                $derived[] = $field instanceof Deprecatable && $field->isDeprecated() ? $sort->deprecated() : $sort;
            }
        }

        return \haddowg\JsonApi\Resource\Sort\SortMatcher::merge($derived, $this->sorts());
    }

    /**
     * Injects the resolver relationships use to serialize related resources.
     * The {@see \haddowg\JsonApi\Server\Server} calls this when it hands out the
     * resource; standalone use leaves it null (relationships are then omitted).
     */
    public function setSerializerResolver(\haddowg\JsonApi\Resource\SerializerResolverInterface $resolver): void
    {
        $this->serializerResolver = $resolver;
    }

    public function serializerResolver(): ?\haddowg\JsonApi\Resource\SerializerResolverInterface
    {
        return $this->serializerResolver;
    }

    public function getType(mixed $object): string
    {
        return static::$type;
    }

    public function uriType(): string
    {
        return static::$uriType !== '' ? static::$uriType : static::$type;
    }

    public static function isSingleton(): bool
    {
        return static::$singleton;
    }

    /**
     * The id of the caller's resource when this type is a singleton, or `null` when the
     * caller has none, which answers `404`. A singleton must override it; registering one
     * that doesn't is an error.
     */
    public function resolveSingletonId(SingletonContext $context): ?string
    {
        return null;
    }

    /**
     * An optional human-readable description for this resource's **resource object**,
     * surfaced on its OpenAPI component schema. Returning `null` (the default) lets
     * the generator emit a sensible generated default naming the type. Override to
     * supply your own.
     *
     * Consumed by the bundle's OpenAPI metadata source, not core's projector (core
     * projects from {@see \haddowg\JsonApi\OpenApi\Metadata\TypeMetadataInterface}).
     */
    public function getDescription(): ?string
    {
        return null;
    }

    /**
     * The noun the generated OpenAPI prose uses for one resource of this type, as
     * words and without an article (`media item`, `person`). Returning `null` (the
     * default) lets the generator inflect it from the type name, so `agencies` reads
     * "an agency" and `export-jobs` "an export job". Override when the inflection is
     * wrong or awkward for your type.
     *
     * Consumed by the adapter's OpenAPI metadata source through
     * {@see \haddowg\JsonApi\OpenApi\Metadata\DeclaresSingularName}, not core's projector.
     */
    public function getSingularName(): ?string
    {
        return null;
    }

    /**
     * An optional human-readable description for one of this resource's CRUD
     * operations, surfaced on that operation in the generated OpenAPI document.
     * Returning `null` (the default) lets the generator emit a sensible generated
     * default describing the operation. Override to supply your own per operation.
     *
     * Consumed by the bundle's OpenAPI metadata source, not core's projector.
     */
    public function describeOperation(\haddowg\JsonApi\OpenApi\Metadata\OperationType $op): ?string
    {
        return null;
    }

    /**
     * The members of the top-level `meta` of the document `$operation` answers with: none,
     * unless overridden. Return field builders, for example with a `match` on the operation.
     * A member's `extractUsing()` hook receives the document's primary data, one resource or
     * the page of resources, and the request; a member with none is set by the handler or an
     * After hook through `withMeta()`.
     *
     * The OpenAPI projection calls it with no request, so the result must not depend on one.
     * A delete's members apply when it answers a meta-only `200`, their hooks receiving the
     * resource it removed. A related endpoint serving this type takes its
     * `FetchCollection` members for a to-many and its `FetchOne` members for a to-one. A
     * collection keeps the `page` and `total` members core writes; declaring either there is
     * refused.
     *
     * The relationship write cases, `UpdateRelationship`, `AddRelationship` and
     * `RemoveRelationship`, declare the meta-only `200` that write answers with in place of
     * its linkage, their hooks receiving the parent resource. `$relation` is the name of
     * the relation written for those cases and `null` for the others, so an override can
     * declare the document for one relationship only. An override that ignores it declares
     * the same members on every relationship. `CreateAccepted` and `UpdateAccepted`
     * declare the job document a `202` answers with, their hooks receiving the job
     * resource. Any other case falls through a `default` arm to none.
     *
     * @return iterable<\haddowg\JsonApi\Resource\Field\FieldInterface|\haddowg\JsonApi\Resource\Field\FieldBuilderInterface>
     */
    public function documentMeta(\haddowg\JsonApi\OpenApi\Metadata\OperationType $operation, ?string $relation = null): iterable
    {
        return [];
    }

    /**
     * The members a write request's top-level `meta` may carry, per write, typically
     * through a `match` on the context:
     *
     *     return match (true) {
     *         $context->is(OperationType::Create) => [Str::make('idempotencyKey')->required()],
     *         $context->isRelationship('items') => [Str::make('reason')],
     *         default => [],
     *     };
     *
     * Values are validated as attributes are, a member the declaration does not name is a
     * `422` unless an `AdditionalProperties` entry opens the object, and the typed values
     * reach the write's hooks through {@see WrittenMeta}. Declaring nothing leaves `meta`
     * open and unchecked.
     *
     * The OpenAPI projection calls it with no request, so the result must not depend on one.
     *
     * @return iterable<\haddowg\JsonApi\Resource\Field\FieldInterface|\haddowg\JsonApi\Resource\Field\FieldBuilderInterface>
     */
    public function requestDocumentMeta(RequestMetaContext $context): iterable
    {
        return [];
    }

    /**
     * The members of this type's resource object `meta`, read and written. A read renders
     * each member whose `extractUsing()` hook supplies it; a create or update validates
     * `data.meta` as attributes are validated and hands each member to its `fillUsing()`
     * hook, or leaves it on the {@see WrittenMeta} for the write's hooks when it has none.
     * `readOnly()` and `writeOnly()` split one list between the directions. Declaring
     * nothing leaves `meta` open in both directions.
     *
     * The OpenAPI projection calls it with no request, so the result must not depend on one.
     *
     * @return iterable<\haddowg\JsonApi\Resource\Field\FieldInterface|\haddowg\JsonApi\Resource\Field\FieldBuilderInterface>
     */
    public function resourceMeta(MetaContext $context): iterable
    {
        return [];
    }

    public function getId(mixed $object): string
    {
        $idField = $this->idField();
        if ($idField === null) {
            return '';
        }

        $value = $idField->serializeWithoutRequest($object);

        return \is_scalar($value) ? (string) $value : '';
    }

    /**
     * Every declared field name (the full member namespace) for strict
     * `fields[type]` sparse-fieldset member validation: every name from the field
     * inventory — attributes AND relationships, request-independent and
     * **unfiltered** by visibility, so hidden / write-only / conditionally-hidden
     * / non-sparse fields and `id` are all included. A `fields[type]` member is
     * therefore "unknown" only when it names no declared field at all.
     *
     * @return list<string>
     */
    public function declaredFieldNames(): array
    {
        return \array_values(\array_map(
            static fn(\haddowg\JsonApi\Resource\Field\FieldInterface $field): string => $field->name(),
            $this->allFields(),
        ));
    }

    /**
     * The dedup set of every flattened (`on()`) attribute's backing relation chain
     * — the to-one relation paths a host eager-loads before serializing this
     * resource. Load-not-render: never expanded into `included`. Order is preserved
     * (field-declared `on()` paths, in field order), deduplicated. Each entry is a
     * `.`-separated chain of declared to-one relations (`'author'` or
     * `'publisher.country'`).
     *
     * @return list<string>
     */
    public function eagerLoadRelationshipPaths(): array
    {
        $paths = [];
        foreach ($this->allFields() as $field) {
            $relatedVia = $field->relatedVia();
            if ($relatedVia !== null && !\in_array($relatedVia, $paths, true)) {
                $paths[] = $relatedVia;
            }
        }

        return $paths;
    }

    /**
     * @deprecated to be removed in the next major. Declare the members in
     *             {@see resourceMeta()} instead; an `AdditionalProperties` entry whose
     *             `extractUsing()` returns what this method returned renders the same `meta`
     *             and documents the object as open.
     */
    public function getMeta(mixed $object, JsonApiRequestInterface $request): array
    {
        return [];
    }

    public function getLinks(mixed $object, JsonApiRequestInterface $request): ?ResourceLinks
    {
        return null;
    }

    /**
     * The named links each resource object carries beside its `self`, declared the way
     * {@see fields()} declares attributes so the OpenAPI projection can describe them.
     * Each entry may be a {@see \haddowg\JsonApi\Resource\Link\DeclaredLinkBuilder}
     * (what `DeclaredLink::make(…)->…` returns) or a built
     * {@see \haddowg\JsonApi\Resource\Link\DeclaredLink}, or an action link: an
     * {@see \haddowg\JsonApi\Resource\Link\ActionLinkBuilder} (what
     * `ActionLink::for(…)->…` returns) or a built
     * {@see \haddowg\JsonApi\Resource\Link\ActionLink}, which renders one of the type's
     * resource-scope custom actions as a link. Default: none.
     *
     * @return list<\haddowg\JsonApi\Resource\Link\DeclaredLink|\haddowg\JsonApi\Resource\Link\DeclaredLinkBuilder|\haddowg\JsonApi\Resource\Link\ActionLink|\haddowg\JsonApi\Resource\Link\ActionLinkBuilder>
     */
    public function links(): array
    {
        return [];
    }

    /**
     * The resource's **built** declared links: every {@see links()} entry that is not an
     * action link, frozen into its value object and cached for the resource's lifetime.
     * This is what the renderer and an adapter's OpenAPI metadata read. Two links with one
     * name, or a link named like an action link, are a wiring error.
     *
     * @return list<\haddowg\JsonApi\Resource\Link\DeclaredLink>
     */
    final public function allLinks(): array
    {
        if ($this->linkCache === null) {
            $this->buildLinks();
        }

        return $this->linkCache ?? [];
    }

    /**
     * The resource's **built** action links, in declaration order: every {@see links()}
     * entry that is an action link. An adapter reads them to render the actions they name
     * as links. Two action links for one path are a wiring error.
     *
     * @return list<\haddowg\JsonApi\Resource\Link\ActionLink>
     */
    final public function allActionLinks(): array
    {
        if ($this->actionLinkCache === null) {
            $this->buildLinks();
        }

        return $this->actionLinkCache ?? [];
    }

    private function buildLinks(): void
    {
        $links = [];
        $actionLinks = [];
        foreach ($this->links() as $link) {
            if ($link instanceof \haddowg\JsonApi\Resource\Link\ActionLinkBuilder || $link instanceof \haddowg\JsonApi\Resource\Link\ActionLink) {
                $link = $link instanceof \haddowg\JsonApi\Resource\Link\ActionLinkBuilder ? $link->build() : $link;
                if (isset($actionLinks[$link->path])) {
                    throw new \LogicException(\sprintf('Resource "%s" declares the action link "%s" twice.', static::class, $link->path));
                }
                $actionLinks[$link->path] = $link;

                continue;
            }

            $link = $link instanceof \haddowg\JsonApi\Resource\Link\DeclaredLinkBuilder ? $link->build() : $link;
            if (isset($links[$link->name])) {
                throw new \LogicException(\sprintf('Resource "%s" declares the link "%s" twice.', static::class, $link->name));
            }
            $links[$link->name] = $link;
        }

        foreach ($links as $name => $link) {
            if (isset($actionLinks[$name])) {
                throw new \LogicException(\sprintf('Resource "%s" declares the link "%s" and an action link for the "%s" action, which renders under the same name. Rename the declared link.', static::class, $name, $name));
            }
        }

        $this->linkCache = \array_values($links);
        $this->actionLinkCache = \array_values($actionLinks);
    }

    public function renderDeclaredLinks(mixed $object, JsonApiRequestInterface $request): array
    {
        $outputTimezone = $this->serializerResolver instanceof ProvidesOutputTimezoneInterface
            ? $this->serializerResolver->outputTimezone()
            : null;

        $rendered = [];
        foreach ($this->allLinks() as $link) {
            $resolved = $link->resolve($object, $request, $outputTimezone);
            if ($resolved !== null) {
                $rendered[$link->name] = $resolved;
            }
        }

        return $rendered;
    }

    /**
     * Emits the spec-recommended by-convention resource `self` link
     * (`{baseUri}/{uriType}/{id}`) by default. Override to return `false` to opt
     * this resource out of the convention self link (a `getLinks()` self still
     * wins regardless).
     */
    public function emitsSelfLink(): bool
    {
        return true;
    }

    public function getAttributes(mixed $object, JsonApiRequestInterface $request): array
    {
        $attributes = [];
        $type = $this->getType($object);
        $selections = NestedFieldsets::requestedKeys($request, $type);
        $outputTimezone = $this->serializerResolver instanceof ProvidesOutputTimezoneInterface
            ? $this->serializerResolver->outputTimezone()
            : null;

        foreach ($this->attributeFields() as $field) {
            if ($outputTimezone !== null) {
                $field = $this->fieldInOutputTimezone($field, $outputTimezone);
            }

            // A write-only field is accepted on write but never rendered: skip it
            // here, alongside the sparse-fieldset filtering, so it appears on no
            // read and a fields[type] parameter naming it cannot resurrect it.
            // The request-aware resolver also skips a field whose write-only state
            // is a per-request predicate (attributeFields() filters only the
            // *unconditionally* hidden, so a conditionally-hidden field flows here
            // and isHiddenFor() gates it against the request + model).
            if ($field->isWriteOnlyFor($request) || $field->isHiddenFor($request, $object)) {
                continue;
            }

            // `fields[type]=<attr>.<key>` narrows an attribute declaring a nested fieldset
            // to the keys it accepts, and `<list>.*` lists a list whole. Any other dotted
            // member is unrecognized: the server rejects it under strict validation and
            // it selects nothing here.
            $fieldset = null;
            $listedWhole = false;
            if (isset($selections[$field->name()])) {
                $listedWhole = NestedFieldsets::selectsWhole($field, $selections[$field->name()], $request);
                $fieldset = $listedWhole || !$field instanceof \haddowg\JsonApi\Resource\Field\DeclaresNestedFieldsetInterface ? null : NestedFieldsets::fieldset($field, $selections[$field->name()], $request);
                if (!$listedWhole && $fieldset === null) {
                    continue;
                }
            }

            // A sparse-by-default field is omitted from the default response and
            // rendered ONLY when the client explicitly names it in `fields[type]`
            // Skipping it before the value hook is added means its
            // (potentially expensive) serialization never runs on a request that did
            // not ask for it. `getIncludedFields()` lists the names explicitly
            // requested for this type (empty when the type carries no `fields[type]`
            // member), so an unrequested sparse field is dropped here.
            if ($field->isSparseByDefault() && $fieldset === null && !$listedWhole
                && !\in_array($field->name(), $request->getIncludedFields($type), true)) {
                continue;
            }

            // A flattened attribute (`on('publisher.country')`) reads its backing
            // member off the FINAL related model in a to-one chain, not the owning
            // one: walk the chain hop by hop (each hop honouring its relation's
            // column()/storedAs()) and hand the final related object to the field's
            // serialize() — any intermediate null short-circuits the whole chain to a
            // null value.
            $relatedVia = $field->relatedVia();
            if ($fieldset !== null && $field instanceof \haddowg\JsonApi\Resource\Field\DeclaresNestedFieldsetInterface) {
                $attributes[$field->name()] = new \haddowg\JsonApi\Resource\Internal\NestedFieldsetAttribute(
                    $field,
                    $fieldset,
                    $relatedVia === null
                        ? static fn(mixed $model): mixed => $model
                        : fn(mixed $model, JsonApiRequestInterface $request): mixed => $this->resolveRelatedChain($field->name(), $relatedVia, $model, $request),
                );

                continue;
            }

            $render = $relatedVia !== null
                ? function (mixed $model, JsonApiRequestInterface $request, string $fieldName) use ($field, $relatedVia): mixed {
                    $owner = $this->resolveRelatedChain($field->name(), $relatedVia, $model, $request);

                    return $owner === null ? null : $field->serialize($owner, $request, $fieldName);
                }
            : static fn(mixed $model, JsonApiRequestInterface $request, string $fieldName): mixed
                => $field->serialize($model, $request, $fieldName);

            $attributes[$field->name()] = $field->isSparseField() ? $render : new Internal\NonSparseMember($render);
        }

        return $attributes;
    }

    /**
     * The field as it renders under the server's default output zone.
     */
    private function fieldInOutputTimezone(\haddowg\JsonApi\Resource\Field\FieldInterface $field, string $timezone): \haddowg\JsonApi\Resource\Field\FieldInterface
    {
        if (!$field instanceof \haddowg\JsonApi\Resource\Field\AcceptsDefaultOutputTimezoneInterface) {
            return $field;
        }

        $cached = $this->outputTimezoneFieldCache[$timezone][$field->name()] ?? null;
        if ($cached !== null && $cached[0] === $field) {
            return $cached[1];
        }

        $zoned = $field->withDefaultOutputTimezone($timezone);
        $this->outputTimezoneFieldCache[$timezone][$field->name()] = [$field, $zoned];

        return $zoned;
    }

    public function getDefaultIncludedRelationships(mixed $object): array
    {
        return [];
    }

    /**
     * The relationship names this resource has opted out of inclusion for, derived
     * from {@see relationFields()} where the relation declared
     * {@see \haddowg\JsonApi\Resource\Field\AbstractRelationBuilder::cannotBeIncluded()}.
     *
     * @return list<string>
     */
    public function getNonIncludableRelationships(JsonApiRequestInterface $request, mixed $object): array
    {
        $names = [];
        foreach ($this->relationFields() as $relation) {
            if ($relation->isIncludableFor($request, $object) === false) {
                $names[] = $relation->name();
            }
        }

        return $names;
    }

    /**
     * The relationship names this resource declares countable, derived from
     * {@see relationFields()} where the relation is to-many and declared
     * {@see \haddowg\JsonApi\Resource\Field\AbstractRelationBuilder::countable()}. A
     * `?withCount` naming any other relationship is rejected (400).
     *
     * @return list<string>
     */
    public function getCountableRelationships(mixed $object): array
    {
        $names = [];
        foreach ($this->relationFields() as $relation) {
            if ($relation->isToMany() && $relation->isCountable()) {
                $names[] = $relation->name();
            }
        }

        return $names;
    }

    /**
     * No per-resource maximum include depth by default — the server default (if
     * any) applies. Override to cap includes for this resource specifically.
     */
    public function maxIncludeDepth(): ?int
    {
        return null;
    }

    /**
     * No allowed-include-paths whitelist by default — includes are unrestricted
     * (subject to per-relation includability and the max include depth). Override
     * to return the full dotted paths permissible when this resource is the
     * request's primary/root type.
     *
     * @return list<string>|null
     */
    public function getAllowedIncludePaths(): ?array
    {
        return null;
    }

    /**
     * No excluded include paths by default. Override to return the full dotted
     * paths refused, along with everything below them, when this resource is the
     * request's primary/root type.
     *
     * @return list<string>
     */
    public function getExcludedIncludePaths(): array
    {
        return [];
    }

    public function getRelationships(mixed $object, JsonApiRequestInterface $request): array
    {
        $resolver = $this->serializerResolver;
        if ($resolver === null) {
            return [];
        }

        // relationFields() filters only the *unconditionally* hidden relations, so
        // a relation whose hidden state is a per-request predicate still backs the
        // build-time relationNamed() lookup (a conditionally-hidden relation must
        // resolve, else a cannotReplaceFor 403 would degrade to a 404). It is
        // excluded from the *rendered* relationships here, against the request. A
        // sparse-by-default relation is likewise excluded unless the request names it
        // in `fields[type]`, symmetric with the attribute path. A write-only
        // relation is accepted on write but never rendered, like a write-only attribute.
        $type = $this->getType($object);
        $visible = \array_values(\array_filter(
            $this->relationFields(),
            fn(RelationInterface $relation): bool => !$relation->isWriteOnlyFor($request)
                && !$relation->isHiddenFor($request, $object)
                && !($relation->isSparseByDefault() && !\in_array($relation->name(), $request->getIncludedFields($type), true)),
        ));

        return self::relationshipCallables($visible, $resolver);
    }

    public function hydrate(JsonApiRequestInterface $request, mixed $domainObject): mixed
    {
        $method = $request->getMethod();
        if ($method === 'POST') {
            return $this->hydrateForCreate($request, $domainObject);
        }

        if ($method === 'PATCH') {
            return $this->hydrateForUpdate($request, $domainObject);
        }

        return $domainObject;
    }

    /**
     * Applies a relationship-endpoint mutation
     * (`/{type}/{id}/relationships/{name}`) to `$domainObject`, returning the
     * mutated object. The verb selects the mode — `PATCH` replaces, `POST` adds,
     * `DELETE` removes — and this method enforces both cardinality (add/remove are
     * to-many only) and the relation's mutability flags before applying the
     * storage-agnostic baseline (a scalar column write); a data-layer adapter
     * overrides the apply to mutate the real association.
     *
     * @param mixed $domainObject
     * @return mixed
     *
     * @throws RelationshipNotExists when this resource has no such relationship (404)
     * @throws RelationshipTypeInappropriate when add/remove targets a to-one relationship (400)
     * @throws FullReplacementProhibited when a replace targets a relation that {@see RelationInterface::allowsReplace()} === false (403)
     * @throws AdditionProhibited when an add targets a relation that {@see RelationInterface::allowsAdd()} === false (403)
     * @throws RemovalProhibited when a removal (or a to-one clear) targets a relation that {@see RelationInterface::allowsRemove()} === false (403)
     * @throws \haddowg\JsonApi\Exception\MembershipChangeProhibited when a to-many replace changes the members of a relation declared with `cannotChangeMembership()` (403)
     */
    public function hydrateRelationship(
        string $relationship,
        JsonApiRequestInterface $request,
        mixed $domainObject,
    ): mixed {
        $relation = $this->relationNamed($relationship);
        if ($relation === null) {
            throw new RelationshipNotExists($relationship);
        }

        $mode = match ($request->getMethod()) {
            'POST' => Mode::Add,
            'DELETE' => Mode::Remove,
            default => Mode::Replace,
        };

        // Add / remove are to-many operations: POST / DELETE to a to-one
        // relationship endpoint is a cardinality error.
        if ($mode !== Mode::Replace && $relation->isToMany() === false) {
            throw RelationshipTypeInappropriate::atRelationship($relationship, 'to-one', 'to-many');
        }

        if ($relation->isToMany()) {
            return $this->mutateToMany($relation, $relationship, $request, $domainObject, $mode);
        }

        return $this->mutateToOne($relation, $relationship, $request, $domainObject);
    }

    /**
     * Applies a `PATCH` to a to-one relationship endpoint: a non-null linkage is a
     * full replacement (gated by {@see RelationInterface::allowsReplace()}); a
     * `data: null` clears it (a removal, gated by
     * {@see RelationInterface::allowsRemove()}).
     *
     * @param mixed $domainObject
     * @return mixed
     *
     * @throws FullReplacementProhibited
     * @throws RemovalProhibited
     */
    protected function mutateToOne(
        RelationInterface $relation,
        string $relationship,
        JsonApiRequestInterface $request,
        mixed $domainObject,
    ): mixed {
        $linkage = $request->getRelationshipDataToOne($relationship);

        if ($linkage->isEmpty()) {
            if ($relation->allowsRemoveFor($request, $domainObject) === false) {
                throw RemovalProhibited::atRelationship($relationship);
            }
        } elseif ($relation->allowsReplaceFor($request, $domainObject) === false) {
            throw FullReplacementProhibited::atRelationship($relationship);
        }

        return $relation->hydrateRelationship($domainObject, $linkage);
    }

    /**
     * Applies a to-many relationship-endpoint mutation under `$mode`: `PATCH`
     * replaces (gated by {@see RelationInterface::allowsReplace()}), `POST` adds
     * (gated by {@see RelationInterface::allowsAdd()}), `DELETE` removes (gated by
     * {@see RelationInterface::allowsRemove()}).
     *
     * @param mixed $domainObject
     * @return mixed
     *
     * @throws FullReplacementProhibited
     * @throws AdditionProhibited
     * @throws RemovalProhibited
     * @throws \haddowg\JsonApi\Exception\MembershipChangeProhibited
     */
    protected function mutateToMany(
        RelationInterface $relation,
        string $relationship,
        JsonApiRequestInterface $request,
        mixed $domainObject,
        Mode $mode,
    ): mixed {
        if ($mode === Mode::Replace && $relation->allowsReplaceFor($request, $domainObject) === false) {
            throw FullReplacementProhibited::atRelationship($relationship);
        }

        if ($mode === Mode::Add && $relation->allowsAddFor($request, $domainObject) === false) {
            throw AdditionProhibited::atRelationship($relationship);
        }

        if ($mode === Mode::Remove && $relation->allowsRemoveFor($request, $domainObject) === false) {
            throw RemovalProhibited::atRelationship($relationship);
        }

        $linkage = $request->getRelationshipDataToMany($relationship);
        if ($mode === Mode::Replace) {
            try {
                $this->guardMembership($relation, $request, $domainObject, $linkage);
            } catch (\haddowg\JsonApi\Exception\MembershipChangeProhibited $refused) {
                // The relation raises the resource-body form; here the linkage is the body.
                throw \haddowg\JsonApi\Exception\MembershipChangeProhibited::atRelationship($refused->relationshipName);
            }
        }

        return $relation->applyToMany($domainObject, $linkage, $mode);
    }

    /**
     * Rejects a to-many replacement that would change the members of a relation
     * declared with `cannotChangeMembership()`, reading the current members through
     * {@see currentMembers()} only when the request may not change them.
     *
     * @throws \haddowg\JsonApi\Exception\MembershipChangeProhibited
     */
    protected function guardMembership(
        RelationInterface $relation,
        JsonApiRequestInterface $request,
        mixed $domainObject,
        \haddowg\JsonApi\Hydrator\Relationship\ToManyRelationship $linkage,
    ): void {
        if (!$relation instanceof \haddowg\JsonApi\Resource\Field\GuardsMembershipInterface || $relation->allowsMembershipChangeFor($request, $domainObject)) {
            return;
        }

        $relation->assertMembershipUnchanged($request, $domainObject, $this->currentMembers($relation, $domainObject, $request), $linkage);
    }

    /**
     * The members `$relation` holds on `$domainObject` now, as `[type, id]` pairs with
     * the wire id, for the membership check. The baseline reads the relation's value:
     * a resource identifier or a pair as it is, a scalar as an id of the single
     * related type, and an object through its serializer. An identified `MorphToMany`
     * reads its stored pairs. A data layer that holds the members elsewhere overrides
     * it.
     *
     * @return list<array{0: string, 1: string|int}>
     */
    protected function currentMembers(RelationInterface $relation, mixed $domainObject, JsonApiRequestInterface $request): array
    {
        $resolver = $this->serializerResolver;
        $types = $relation->relatedTypes();

        if ($relation instanceof \haddowg\JsonApi\Resource\Field\MorphToMany && $relation->storesIdentifiers()) {
            return \array_map(
                static fn(array $pair): array => $resolver !== null && $resolver->hasSerializerFor($pair[0])
                    ? [$pair[0], \haddowg\JsonApi\Resource\Field\Internal\StoredPair::wireId($resolver->serializerFor($pair[0]), $pair[0], $pair[1], $resolver)]
                    : $pair,
                $relation->storedIdentifierList($domainObject, $request),
            );
        }

        $value = $relation->readValue($domainObject, $request);
        $members = [];
        foreach (\is_iterable($value) ? $value : [] as $member) {
            if ($member instanceof \haddowg\JsonApi\Schema\ResourceIdentifier) {
                $members[] = [$member->type, $member->id ?? ''];
            } elseif (\is_string($member) || \is_int($member)) {
                $members[] = [$types[0] ?? '', $member];
            } elseif (\is_object($member)) {
                $serializer = $resolver !== null ? $relation->resolveSerializer($member, $resolver) : null;
                $id = \haddowg\JsonApi\Resource\Field\Accessor::get($member, 'id');
                if ($serializer !== null) {
                    $members[] = [$serializer->getType($member), $serializer->getId($member)];
                } elseif (\is_string($id) || \is_int($id)) {
                    $members[] = [$types[0] ?? '', $id];
                }
            }
        }

        return $members;
    }

    /**
     * Validates the resource `type` member against this resource's type.
     *
     * @param array<string, mixed> $data
     *
     * @throws ResourceTypeMissing
     * @throws ResourceTypeUnacceptable
     */
    protected function validateType(array $data): void
    {
        if (empty($data['type'])) {
            throw new ResourceTypeMissing();
        }

        $type = $data['type'];
        if (!\is_string($type)) {
            throw new ResourceTypeUnacceptable(\gettype($type), [static::$type]);
        }

        if ($type !== static::$type) {
            throw new ResourceTypeUnacceptable($type, [static::$type]);
        }
    }

    /**
     * @param mixed $domainObject
     * @return mixed
     *
     * @throws DataMemberMissing
     * @throws ResourceTypeMissing
     * @throws ResourceTypeUnacceptable
     * @throws AttributeWriteProhibited
     * @throws RelationshipWriteProhibited
     * @throws AttributeMemberUnrecognized
     */
    protected function hydrateForCreate(JsonApiRequestInterface $request, mixed $domainObject): mixed
    {
        $data = $request->getResource();
        if (!\is_array($data)) {
            throw new DataMemberMissing();
        }

        /** @var array<string, mixed> $data */
        $this->validateType($data);

        $this->rejectUndeclaredAttributeMembers($data);
        $this->rejectReadOnlyAttributes($data, $request, true);
        $this->rejectReadOnlyRelationships($data, $request, true);

        $request = $this->withCreateDefaults($request);
        /** @var array<string, mixed> $data */
        $data = $request->getResource();

        $domainObject = $this->hydrateId($domainObject, $data);
        $domainObject = $this->hydrateAttributes($domainObject, $data, $request, true);
        $domainObject = $this->hydrateRelationships($domainObject, $request, true);

        // Flattened (`on()`) attributes hydrate LAST: a relation associated in this
        // same request body must be visible so the value can be written onto the
        // freshly resolved related model.
        $domainObject = $this->hydrateRelatedAttributes($domainObject, $data, $request, true);

        return $this->hydrateResourceMeta($domainObject, $data, $request, true);
    }

    /**
     * @param mixed $domainObject
     * @return mixed
     *
     * @throws DataMemberMissing
     * @throws ResourceTypeMissing
     * @throws ResourceTypeUnacceptable
     * @throws ResourceIdMissing
     * @throws ResourceIdInvalid
     * @throws AttributeWriteProhibited
     * @throws RelationshipWriteProhibited
     * @throws AttributeMemberUnrecognized
     */
    protected function hydrateForUpdate(JsonApiRequestInterface $request, mixed $domainObject): mixed
    {
        $data = $request->getResource();
        if (!\is_array($data)) {
            throw new DataMemberMissing();
        }

        /** @var array<string, mixed> $data */
        $this->validateType($data);
        $this->validateUpdateId($data);

        $this->rejectUndeclaredAttributeMembers($data);
        $this->rejectReadOnlyAttributes($data, $request, false);
        $this->rejectReadOnlyRelationships($data, $request, false);

        $domainObject = $this->hydrateAttributes($domainObject, $data, $request, false);
        $domainObject = $this->hydrateRelationships($domainObject, $request, false);

        // Flattened (`on()`) attributes hydrate LAST (see hydrateForCreate()).
        $domainObject = $this->hydrateRelatedAttributes($domainObject, $data, $request, false);

        return $this->hydrateResourceMeta($domainObject, $data, $request, false);
    }

    /**
     * Hands the members of `data.meta` this type's {@see resourceMeta()} declares to their
     * `fillUsing()` hooks. A member with no hook never reaches the model; an adapter puts its
     * value on the {@see WrittenMeta}. The adapter has validated `data.meta` already. A request
     * its adapter marks as an operation of an Atomic Operations batch
     * ({@see MetaContext::ATOMIC_ATTRIBUTE}) fills through the atomic declaration.
     *
     * @param array<string, mixed> $data
     */
    protected function hydrateResourceMeta(mixed $domainObject, array $data, JsonApiRequestInterface $request, bool $creating): mixed
    {
        $meta = $data['meta'] ?? null;
        if (!\is_array($meta) || $meta === []) {
            return $domainObject;
        }

        $shape = ResourceMeta::forType(
            $this,
            MetaContext::write($creating ? \haddowg\JsonApi\OpenApi\Metadata\OperationType::Create : \haddowg\JsonApi\OpenApi\Metadata\OperationType::Update, MetaContext::inAtomicOperation($request)),
            static::$type,
        );

        return $shape->isEmpty() ? $domainObject : $shape->fill($domainObject, $meta, $creating, $request);
    }

    /**
     * Refuses an update body whose resource object has no `id`, or one that isn't a
     * string. The spec requires every update to name the resource it changes, a
     * singleton's included.
     *
     * @param array<string, mixed> $data
     *
     * @throws ResourceIdMissing
     * @throws ResourceIdInvalid
     */
    protected function validateUpdateId(array $data): void
    {
        $id = $data['id'] ?? null;
        if ($id === null || $id === '') {
            throw new ResourceIdMissing();
        }

        if (!\is_string($id)) {
            throw new ResourceIdInvalid(\gettype($id));
        }
    }

    /**
     * Refuses a body that sends a member the resource does not declare, at the top of
     * `data.attributes` or inside a declared object value ({@see UndeclaredAttributeMembers}).
     * Runs before anything is hydrated and names every offending member at once.
     *
     * @param array<string, mixed> $data
     *
     * @throws AttributeMemberUnrecognized
     */
    protected function rejectUndeclaredAttributeMembers(array $data): void
    {
        $attributes = $data['attributes'] ?? null;
        if (!\is_array($attributes)) {
            return;
        }

        $pointers = UndeclaredAttributeMembers::in($this->attributeFields(), $attributes);
        if ($pointers !== []) {
            throw new AttributeMemberUnrecognized($pointers);
        }
    }

    /**
     * Refuses a body that sends an attribute the client cannot write in this request,
     * when the server opted in through its resolver
     * ({@see RejectsReadOnlyAttributesInterface}). Runs before anything is hydrated, so
     * a refused write leaves the domain object untouched, and names every offending
     * attribute at once. A server that did not opt in ignores such attributes, as
     * {@see hydrateAttributes()} always has.
     *
     * @param array<string, mixed> $data
     *
     * @throws AttributeWriteProhibited
     */
    protected function rejectReadOnlyAttributes(array $data, JsonApiRequestInterface $request, bool $creating): void
    {
        $resolver = $this->serializerResolver;
        if (!$resolver instanceof RejectsReadOnlyAttributesInterface || !$resolver->rejectsReadOnlyAttributes()) {
            return;
        }

        $attributes = $data['attributes'] ?? null;
        if (!\is_array($attributes)) {
            return;
        }

        $prohibited = [];
        foreach ($this->attributeFields() as $field) {
            if (\array_key_exists($field->name(), $attributes) && $field->isReadOnlyFor($creating, $request) && !FieldDefaults::suppliedByServer($field, $request)) {
                $prohibited[] = $field->name();
            }
        }

        if ($prohibited !== []) {
            throw new AttributeWriteProhibited($prohibited);
        }
    }

    /**
     * Refuses a body that sends a relationship the client cannot write in this request,
     * when the server opted in through its resolver
     * ({@see RejectsReadOnlyRelationshipsInterface}). Runs before anything is hydrated, so
     * a refused write leaves the domain object untouched, and names every offending
     * relationship at once. A server that did not opt in ignores such relationships, as
     * {@see hydrateRelationships()} always has.
     *
     * @param array<string, mixed> $data
     *
     * @throws RelationshipWriteProhibited
     */
    protected function rejectReadOnlyRelationships(array $data, JsonApiRequestInterface $request, bool $creating): void
    {
        $resolver = $this->serializerResolver;
        if (!$resolver instanceof RejectsReadOnlyRelationshipsInterface || !$resolver->rejectsReadOnlyRelationships()) {
            return;
        }

        $relationships = $data['relationships'] ?? null;
        if (!\is_array($relationships)) {
            return;
        }

        $prohibited = [];
        foreach ($this->relationFields() as $relation) {
            if (\array_key_exists($relation->name(), $relationships) && $relation->isReadOnlyFor($creating, $request)) {
                $prohibited[] = $relation->name();
            }
        }

        if ($prohibited !== []) {
            throw new RelationshipWriteProhibited($prohibited);
        }
    }

    /**
     * Sources the new resource's id from two orthogonal axes declared on the
     * {@see Id} field. A client-supplied `data.id` is honoured per the field's
     * client-id policy (default: forbidden); when none is supplied the field's
     * server-side fallback applies (default: store-provided — set nothing and let
     * the store/DB assign the id).
     *
     * @param mixed $domainObject
     * @param array<string, mixed> $data
     * @return mixed
     *
     * @throws ResourceIdInvalid
     * @throws ClientGeneratedIdNotSupported
     * @throws ClientGeneratedIdRequired
     * @throws ResourceIdUndecodable
     */
    protected function hydrateId(mixed $domainObject, array $data): mixed
    {
        $idField = $this->idField();
        if ($idField === null) {
            return $domainObject;
        }

        $clientId = '';
        if (!empty($data['id'])) {
            if (!\is_string($data['id'])) {
                throw new ResourceIdInvalid(\gettype($data['id']));
            }
            $clientId = $data['id'];
        }

        $column = $idField->column();

        if ($clientId !== '') {
            if (!$idField->allowsClientId()) {
                throw new ClientGeneratedIdNotSupported($clientId);
            }

            if ($column === null) {
                return $domainObject;
            }

            // An encoder makes the id the wire form of a distinct storage key, so a
            // *client-supplied* id must be decoded back to its storage key before it is
            // set (its serialized id then re-encodes and round-trips). A well-formed but
            // undecodable client id 422s. A generated/closure value is a storage key
            // already and is never decoded.
            $encoder = $idField->encoder();
            if ($encoder !== null) {
                $storageKey = $encoder->decode($clientId);
                if ($storageKey === null) {
                    throw new ResourceIdUndecodable($clientId);
                }

                return Accessor::set($domainObject, $column, $storageKey);
            }

            return Accessor::set($domainObject, $column, $clientId);
        }

        // No client id supplied.
        if ($idField->requiresClientId()) {
            throw new ClientGeneratedIdRequired();
        }

        $generated = $idField->generateIdValue();
        if ($generated === null || $column === null) {
            // Store-provided: set nothing — the persister/DB assigns the id.
            return $domainObject;
        }

        return Accessor::set($domainObject, $column, $generated);
    }

    /**
     * The request a create works from: each attribute it leaves out that declares a
     * `default()` is added to `data.attributes`, so validation, hooks and hydration see the
     * value the create stores. Applying it again changes nothing. {@see hydrate()} applies
     * it; an adapter that validates before hydrating applies it first, after refusing any
     * read-only attribute the request sent. An attribute read-only for this caller takes
     * its default whatever was sent, and hydration then stores it as the server's own value.
     */
    final public function withCreateDefaults(JsonApiRequestInterface $request): JsonApiRequestInterface
    {
        $body = $request->getParsedBody();
        $data = \is_array($body) ? $body['data'] ?? null : null;
        $sent = \is_array($data) ? $data['attributes'] ?? [] : null;
        if (!\is_array($body) || !\is_array($data) || !\is_array($sent)) {
            return $request;
        }

        $attributes = FieldDefaults::fill($this->attributeFields(), $sent, $request);
        $supplied = [];
        foreach ($this->attributeFields() as $field) {
            if (FieldDefaults::overrides($field, true, $request) && !FieldDefaults::suppliedByServer($field, $request)) {
                $attributes[$field->name()] = FieldDefaults::valueOf($field, $request);
                $supplied[] = $field->name();
            }
        }
        if ($attributes === $sent && $supplied === []) {
            return $request;
        }

        $data['attributes'] = $attributes;
        $body['data'] = $data;
        if ($supplied !== []) {
            $request = $request->withAttribute(FieldDefaults::SUPPLIED_ATTRIBUTE, $supplied);
        }

        return $request->withParsedBody($body);
    }

    /**
     * @param mixed $domainObject
     * @param array<string, mixed> $data
     * @return mixed
     */
    protected function hydrateAttributes(mixed $domainObject, array $data, JsonApiRequestInterface $request, bool $creating): mixed
    {
        $attributes = $data['attributes'] ?? null;
        if (!\is_array($attributes)) {
            return $domainObject;
        }

        foreach ($this->attributeFields() as $field) {
            // Flattened (`on()`) attributes hydrate in a later pass, after
            // relationships — see hydrateRelatedAttributes().
            if ($field->relatedVia() !== null) {
                continue;
            }

            if (!FieldDefaults::suppliedByServer($field, $request) && $field->isReadOnlyFor($creating, $request)) {
                continue;
            }

            if (!\array_key_exists($field->name(), $attributes)) {
                continue;
            }

            $domainObject = $this->hydrateField($field, $domainObject, $attributes[$field->name()], $data, $request, $creating);
        }

        return $domainObject;
    }

    /**
     * Hydrates one attribute, through the server's storage cast when it has one.
     *
     * @param array<string, mixed> $data
     */
    private function hydrateField(FieldInterface $field, mixed $model, mixed $value, array $data, JsonApiRequestInterface $request, bool $creating): mixed
    {
        $cast = $this->serializerResolver instanceof ProvidesStorageCastInterface ? $this->serializerResolver->storageCast() : null;
        if ($cast !== null && $field instanceof AbstractFieldValue) {
            return $field->hydrateForStorage($model, $value, $data, $request, $creating, $cast);
        }

        return $field->hydrate($model, $value, $data, $request, $creating);
    }

    /**
     * Hydrates the flattened (`on()`) attributes — those whose value lives on the
     * final related model of a declared, to-one relation chain. Runs **after**
     * {@see hydrateRelationships()} so a relation associated in the same request
     * body is visible. For each present, writable flattened attribute it walks the
     * chain to its final related model (each hop honouring the relation's
     * `column()`/`storedAs()`) and writes the deserialized value onto it (the
     * related entity is mutated in place — Doctrine's UoW persists the dirty loaded
     * entity on flush, the in-memory store shares the reference; no related-persister
     * change). Any null hop in the chain is a 422
     * ({@see RelatedAttributeOwnerMissing}, require-exists): a flattened attribute
     * never auto-instantiates a related model. Before each write the server's
     * {@see RelationAuthorizerInterface} (when the resolver carries one) is asked
     * whether the caller may write onto that related model; a refusal is a 403.
     *
     * @param mixed $domainObject
     * @param array<string, mixed> $data
     * @return mixed
     *
     * @throws RelatedAttributeOwnerMissing
     * @throws \haddowg\JsonApi\Exception\AccessDenied
     */
    protected function hydrateRelatedAttributes(mixed $domainObject, array $data, JsonApiRequestInterface $request, bool $creating): mixed
    {
        $attributes = $data['attributes'] ?? null;
        if (!\is_array($attributes)) {
            return $domainObject;
        }

        foreach ($this->attributeFields() as $field) {
            $relatedVia = $field->relatedVia();
            if ($relatedVia === null) {
                continue;
            }

            if ($field->isReadOnlyFor($creating, $request)) {
                continue;
            }

            if (!\array_key_exists($field->name(), $attributes)) {
                continue;
            }

            $lastHop = null;
            $owner = $this->resolveRelatedChain($field->name(), $relatedVia, $domainObject, $request, $lastHop);
            if ($owner === null) {
                throw new RelatedAttributeOwnerMissing($field->name(), $relatedVia);
            }

            $authorizer = $this->serializerResolver instanceof \haddowg\JsonApi\Resource\ProvidesRelationAuthorizerInterface
                ? $this->serializerResolver->relationAuthorizer()
                : null;
            if ($authorizer !== null && !$authorizer->canWriteRelatedAttribute($owner, $lastHop, $field, $domainObject, $request)) {
                throw new \haddowg\JsonApi\Exception\AccessDenied();
            }

            // The field writes its own backing member (column() ?? name()) onto the
            // final related model and returns it; the parent's association to that
            // related model is unchanged, so we keep $domainObject (only $owner is
            // mutated).
            $this->hydrateField($field, $owner, $attributes[$field->name()], $data, $request, $creating);
        }

        return $domainObject;
    }

    /**
     * Walks a flattened (`on()`) attribute's to-one relation chain `model -> seg1
     * -> … -> segN`, returning the **final** related model (the object whose
     * `column() ?? name()` the field reads/writes) or `null` when any intermediate
     * hop is null (short-circuit). Each segment is resolved against the owning
     * type's **hidden-inclusive** relation set (a flattened attribute may back onto
     * a {@see \haddowg\JsonApi\Resource\Field\AbstractRelationBuilder::hidden()} relation —
     * the idiomatic internal association) and read via its `readValue()` (honouring
     * its `column()`/`storedAs()`), unless an injected
     * {@see \haddowg\JsonApi\Serializer\ToOneRelationshipLinkageInterface} supplies
     * the hop's target (a supplied none is a null hop); each successive segment is resolved on the prior
     * segment's related type's serializer, resolved through the injected
     * {@see SerializerResolverInterface}.
     *
     * Every segment must be a declared, to-one relation — enforced fail-loud at
     * boot / container warm-up by the host's eager-load validator. This runtime walk
     * enforces the same invariants as a defence-in-depth `\LogicException` (an
     * unknown segment, a to-many segment, or a chain that cannot be followed because
     * a related serializer is unresolvable), so a misconfiguration never silently
     * mis-reads.
     *
     * @return mixed the final related model, or `null` on any intermediate-null hop
     * @param-out RelationInterface $lastHop the relation of the last hop walked
     *
     * @throws \LogicException when a segment is undeclared, to-many, or its related
     *                         type cannot be resolved to continue the walk
     */
    private function resolveRelatedChain(string $attribute, string $path, mixed $model, JsonApiRequestInterface $request, ?RelationInterface &$lastHop = null): mixed
    {
        $segments = \explode('.', $path);
        $current = $model;
        $currentSerializer = $this;

        foreach ($segments as $index => $segment) {
            $relation = $currentSerializer->relationNamedIncludingHidden($segment);
            if ($relation === null) {
                throw new \LogicException(\sprintf(
                    'Attribute "%s" is flattened via on("%s"), but segment "%s" names no '
                    . 'declared relation.',
                    $attribute,
                    $path,
                    $segment,
                ));
            }

            if ($relation->isToMany()) {
                throw new \LogicException(\sprintf(
                    'Attribute "%s" is flattened via on("%s"), but segment "%s" is '
                    . 'to-many; on() flattens a scalar from a to-one chain — a to-many '
                    . 'is not flattenable, use ?include.',
                    $attribute,
                    $path,
                    $segment,
                ));
            }

            $lastHop = $relation;
            $current = \haddowg\JsonApi\Resource\Field\Internal\ToOneTarget::read($relation, $current, $request, $this->serializerResolver);
            if ($current === null) {
                return null;
            }

            // Past the final segment there is nothing further to resolve; the
            // current related model is the object the field reads/writes.
            if ($index === \count($segments) - 1) {
                break;
            }

            $currentSerializer = $this->serializerForRelatedChain($attribute, $path, $segment, $relation);
        }

        return $current;
    }

    /**
     * Resolves the serializer for the next hop of an `on()` chain: the single
     * declared related type of `$relation`, looked up through the injected
     * {@see SerializerResolverInterface}. The resolved serializer must itself
     * declare a relation inventory (an {@see AbstractResource}, in practice) so the
     * remaining segments can be resolved on it.
     *
     * @throws \LogicException when the relation's related type cannot be resolved to
     *                         a relation-declaring serializer (unregistered, bare, or
     *                         polymorphic — none of which can back an `on()` chain)
     */
    private function serializerForRelatedChain(
        string $attribute,
        string $path,
        string $segment,
        RelationInterface $relation,
    ): \haddowg\JsonApi\Serializer\DeclaresRelationsInterface {
        $resolver = $this->serializerResolver;
        $relatedTypes = $relation->relatedTypes();
        $nextType = $relatedTypes[0] ?? null;

        if ($resolver === null || $nextType === null || \count($relatedTypes) !== 1 || !$resolver->hasSerializerFor($nextType)) {
            throw new \LogicException(\sprintf(
                'Attribute "%s" is flattened via on("%s"), but segment "%s"\'s related '
                . 'type cannot be resolved to continue the chain (a polymorphic or '
                . 'unregistered relation cannot back an on() chain).',
                $attribute,
                $path,
                $segment,
            ));
        }

        $next = $resolver->serializerFor($nextType);
        if (!$next instanceof \haddowg\JsonApi\Serializer\DeclaresRelationsInterface) {
            throw new \LogicException(\sprintf(
                'Attribute "%s" is flattened via on("%s"), but segment "%s"\'s related '
                . 'type "%s" declares no relation inventory to continue the chain.',
                $attribute,
                $path,
                $segment,
                $nextType,
            ));
        }

        return $next;
    }

    /**
     * @param mixed $domainObject
     * @return mixed
     */
    protected function hydrateRelationships(mixed $domainObject, JsonApiRequestInterface $request, bool $creating): mixed
    {
        foreach ($this->relationFields() as $relation) {
            if ($relation->isReadOnlyFor($creating, $request)) {
                continue;
            }

            if ($relation->isToMany()) {
                if ($request->hasToManyRelationship($relation->name())) {
                    $linkage = $request->getToManyRelationship($relation->name());
                    if (!$creating) {
                        $this->guardMembership($relation, $request, $domainObject, $linkage);
                    }
                    $domainObject = $relation->hydrateRelationship($domainObject, $linkage);
                }

                continue;
            }

            if ($request->hasToOneRelationship($relation->name())) {
                $domainObject = $relation->hydrateRelationship($domainObject, $request->getToOneRelationship($relation->name()));
            }
        }

        return $domainObject;
    }

    /**
     * The resource's **built** field inventory: every {@see fields()} entry, with
     * any {@see \haddowg\JsonApi\Resource\Field\FieldBuilderInterface} frozen into
     * its {@see \haddowg\JsonApi\Resource\Field\FieldInterface} value object. This
     * is the single point every consumer — inside the resource and out (the
     * validation {@see \haddowg\JsonApi\Validation\SchemaCompiler}, the adapters) —
     * reads fields through, so a builder never leaks past the declaration boundary.
     *
     * Guards the reserved `?withCount` token `_self_` at build time: a relation
     * literally named `_self_` would be ambiguous with the token naming the primary
     * collection, so it is rejected here (the single point where every field is
     * first indexed) rather than letting the token silently win. It also rejects an
     * attribute or relationship named `type` or `id`, which JSON:API reserves for the
     * resource object itself, a name declared as both an attribute and a relationship,
     * since the two share one namespace, a name declared twice among the attributes or
     * among the relationships, where one of the two would silently win, and a declared
     * member named `relationships` or `links`
     * anywhere inside an `Obj`, `Map` or `OneOf` attribute value, which JSON:API
     * reserves in every object an attribute holds. The result is cached for the
     * resource's lifetime.
     *
     * A relation declared with {@see \haddowg\JsonApi\Resource\Field\BelongsToManyBuilder::inverseOf()}
     * is bound to its forward relation on the server whose resolver the resource holds, so
     * every lookup built on this one returns the bound copy, the same instance each time.
     * With no resolver, or when the server can't back it, it stays unbound.
     *
     * @return list<\haddowg\JsonApi\Resource\Field\FieldInterface>
     */
    final public function allFields(): array
    {
        $fields = $this->unboundFields();
        $resolver = $this->serializerResolver;
        if ($resolver === null) {
            return $fields;
        }
        if ($this->boundFields !== null && $this->boundFields[0] === $resolver) {
            return $this->boundFields[1];
        }

        $bound = [];
        $pending = false;
        foreach ($fields as $field) {
            if (Field\Internal\InverseBinding::needed($field)) {
                \assert($field instanceof \haddowg\JsonApi\Resource\Field\BelongsToMany);
                $field = Field\Internal\InverseBinding::bind($field, static::$type, $resolver, Field\Internal\InverseBinding::encoderIn($fields));
                $pending = $pending || !$field->isBound();
            }
            $bound[] = $field;
        }
        // A type registered later may still back an inverse left unbound.
        if (!$pending) {
            $this->boundFields = [$resolver, $bound];
        }

        return $bound;
    }

    /**
     * {@see allFields()} with each inverse relation as declared, not bound to its forward
     * relation.
     *
     * @internal
     *
     * @return list<\haddowg\JsonApi\Resource\Field\FieldInterface>
     */
    final public function unboundFields(): array
    {
        if ($this->fieldCache === null) {
            $fields = \array_values(\array_map(
                static fn(\haddowg\JsonApi\Resource\Field\FieldInterface|\haddowg\JsonApi\Resource\Field\FieldBuilderInterface $field): \haddowg\JsonApi\Resource\Field\FieldInterface => $field instanceof \haddowg\JsonApi\Resource\Field\FieldBuilderInterface
                    ? $field->build()
                    : $field,
                $this->fields(),
            ));
            $kinds = [];
            foreach ($fields as $position => $field) {
                if ($field->name() === '') {
                    throw new \LogicException(\sprintf('Resource "%s" declares a %s field with no name; only a Union member is declared unnamed.', static::class, (new \ReflectionClass($field))->getShortName()));
                }
                $isRelation = $field instanceof \haddowg\JsonApi\Resource\Field\RelationInterface;
                if ($isRelation && $field->name() === \haddowg\JsonApi\Schema\Profile\CountableProfile::SELF_TOKEN) {
                    throw new \LogicException(\sprintf(
                        'Relationship "%s" uses the reserved "?withCount" token; a relation cannot be named "%s".',
                        \haddowg\JsonApi\Schema\Profile\CountableProfile::SELF_TOKEN,
                        \haddowg\JsonApi\Schema\Profile\CountableProfile::SELF_TOKEN,
                    ));
                }
                if (!$field instanceof Id && \in_array($field->name(), ['type', 'id'], true)) {
                    throw new \LogicException(\sprintf(
                        'Resource "%s" declares the %s "%s" on the "%s" type, but a resource object reserves "type" and "id": JSON:API 1.1 shares one namespace between its fields and those two members.',
                        static::class,
                        $isRelation ? 'relationship' : 'attribute',
                        $field->name(),
                        static::$type,
                    ));
                }
                if (!$field instanceof Id) {
                    $kind = $isRelation ? 'relationship' : 'attribute';
                    $declaration = \sprintf('the %s at position %d', (new \ReflectionClass($field))->getShortName(), $position + 1);
                    if (isset($kinds[$field->name()][$kind])) {
                        throw new \LogicException(\sprintf(
                            'Resource "%s" declares the %s "%s" twice on the "%s" type, as %s and %s, but a resource object holds one member per name. Remove or rename one of them.',
                            static::class,
                            $kind,
                            $field->name(),
                            static::$type,
                            $kinds[$field->name()][$kind],
                            $declaration,
                        ));
                    }
                    $kinds[$field->name()][$kind] = $declaration;
                    if (\count($kinds[$field->name()]) > 1) {
                        throw new \LogicException(\sprintf(
                            'Resource "%s" declares "%s" as both an attribute and a relationship on the "%s" type, but JSON:API 1.1 shares one namespace between a resource object\'s attributes and relationships. Rename one of them.',
                            static::class,
                            $field->name(),
                            static::$type,
                        ));
                    }
                }
                if (!$isRelation) {
                    $this->guardReservedNestedMembers($field, $field->name());
                    FieldDefaults::check($field, $field->name());
                }
            }
            $this->fieldCache = $fields;
        }

        return $this->fieldCache;
    }

    /**
     * Walks the declared nesting of an attribute value, since JSON:API forbids a
     * `relationships` or `links` member in any object an attribute holds.
     */
    private function guardReservedNestedMembers(\haddowg\JsonApi\Resource\Field\FieldInterface $field, string $path): void
    {
        if ($field instanceof \haddowg\JsonApi\Resource\Field\ArrayList && $field->element() !== null) {
            $this->guardReservedNestedMembers($field->element(), $path);

            return;
        }

        $members = match (true) {
            $field instanceof \haddowg\JsonApi\Resource\Field\Obj, $field instanceof \haddowg\JsonApi\Resource\Field\Map => $field->children(),
            $field instanceof \haddowg\JsonApi\Resource\Field\OneOf => \array_merge(...\array_values(\array_map(
                static fn(\haddowg\JsonApi\Resource\Field\Obj $variant): array => $variant->children(),
                $field->variants(),
            ))),
            default => [],
        };
        $names = \array_map(static fn(\haddowg\JsonApi\Resource\Field\FieldInterface $member): string => $member->name(), $members);
        if ($field instanceof \haddowg\JsonApi\Resource\Field\OneOf && $field->discriminatorName() !== null) {
            $names[] = $field->discriminatorName();
        }

        foreach ($names as $name) {
            if (\in_array($name, ['relationships', 'links'], true)) {
                throw new \LogicException(\sprintf(
                    'Resource "%s" declares the attribute member "%s.%s", but JSON:API 1.1 reserves "relationships" and "links" in every object an attribute value holds.',
                    static::class,
                    $path,
                    $name,
                ));
            }
        }
        foreach ($members as $member) {
            $this->guardReservedNestedMembers($member, $path . '.' . $member->name());
        }
    }

    /**
     * The resource's **built** filter inventory: every {@see filters()} entry, with
     * any {@see \haddowg\JsonApi\Resource\Filter\FilterBuilderInterface} frozen into
     * its {@see \haddowg\JsonApi\Resource\Filter\FilterInterface} value object. This
     * is the single point every consumer (the OpenAPI projection, the adapters)
     * reads filters through, so a builder never leaks past the declaration boundary.
     * An id filter declared with no column compares the column the type's `Id` reads.
     * The result is cached for the resource's lifetime.
     *
     * @return list<\haddowg\JsonApi\Resource\Filter\FilterInterface>
     */
    final public function allFilters(): array
    {
        if ($this->filterCache === null) {
            $this->filterCache = \array_values(\array_map(
                fn(\haddowg\JsonApi\Resource\Filter\FilterInterface|\haddowg\JsonApi\Resource\Filter\FilterBuilderInterface $filter): \haddowg\JsonApi\Resource\Filter\FilterInterface => \haddowg\JsonApi\Resource\Filter\Internal\IdFilterColumn::apply($this->overCalendarDays($filter instanceof \haddowg\JsonApi\Resource\Filter\FilterBuilderInterface
                    ? $filter->build()
                    : $filter), $this->allFields()),
                $this->filters(),
            ));
        }

        return $this->filterCache;
    }

    /**
     * A {@see \haddowg\JsonApi\Resource\Filter\DateRange} whose column exactly one date
     * field backs compares calendar days, so its bounds take the full date that field
     * documents and every data layer compares the day rather than an instant.
     */
    private function overCalendarDays(\haddowg\JsonApi\Resource\Filter\FilterInterface $filter): \haddowg\JsonApi\Resource\Filter\FilterInterface
    {
        // A range reaching through relations reads the reached type's field, which
        // decides calendar days when the path is resolved.
        if (!$filter instanceof \haddowg\JsonApi\Resource\Filter\DateRange || $filter->calendarDays || $filter->through !== null) {
            return $filter;
        }

        $match = null;
        foreach ($this->allFields() as $field) {
            if ($field->column() !== $filter->column || $field->relatedVia() !== null) {
                continue;
            }
            if ($match !== null) {
                return $filter;
            }
            $match = $field;
        }

        $date = $match instanceof \haddowg\JsonApi\Resource\Field\Date
            || ($match instanceof \haddowg\JsonApi\Resource\Field\DateTime && $match->schemaFormat() === 'date');

        return $date ? $filter->withCalendarDays() : $filter;
    }

    /**
     * Non-id, non-relation, non-hidden attribute fields.
     *
     * @return list<\haddowg\JsonApi\Resource\Field\FieldInterface>
     */
    protected function attributeFields(): array
    {
        return \array_values(\array_filter(
            $this->allFields(),
            static fn(\haddowg\JsonApi\Resource\Field\FieldInterface $field): bool => !$field instanceof Id
                && !$field instanceof \haddowg\JsonApi\Resource\Field\RelationInterface
                && !$field->isHidden(),
        ));
    }

    /**
     * The relation field declared under the JSON:API member `$name`, or `null`
     * if this resource has no such (non-hidden) relationship. The single lookup
     * a data-layer adapter needs to drive the related / relationship endpoints:
     * the returned {@see \haddowg\JsonApi\Resource\Field\RelationInterface}
     * answers existence (non-null), cardinality
     * ({@see \haddowg\JsonApi\Resource\Field\RelationInterface::isToMany()}),
     * the related type(s)
     * ({@see \haddowg\JsonApi\Resource\Field\RelationInterface::relatedTypes()}),
     * and reads the related domain value(s) off the parent without serializing
     * ({@see \haddowg\JsonApi\Resource\Field\RelationInterface::readValue()}).
     */
    public function relationNamed(string $name): ?\haddowg\JsonApi\Resource\Field\RelationInterface
    {
        foreach ($this->relationFields() as $relation) {
            if ($relation->name() === $name) {
                return $relation;
            }
        }

        return null;
    }

    /**
     * The (non-hidden) relation whose related and relationship endpoints are served
     * under the URI segment `$uriFieldName`, or `null` when none is. The segment is the
     * relation's name unless `withUriFieldName()` set another, so a host routing
     * `/{type}/{id}/{segment}` resolves the segment here and builds its
     * {@see \haddowg\JsonApi\Operation\Target} with the relation's
     * {@see \haddowg\JsonApi\Resource\Field\RelationInterface::name()}. A relation renamed
     * in the URI is not found under its name.
     */
    public function relationAtUriFieldName(string $uriFieldName): ?\haddowg\JsonApi\Resource\Field\RelationInterface
    {
        foreach ($this->relationFields() as $relation) {
            $segment = $relation instanceof \haddowg\JsonApi\Resource\Field\AbstractRelationValue
                ? $relation->uriFieldName()
                : $relation->name();
            if ($segment === $uriFieldName) {
                return $relation;
            }
        }

        return null;
    }

    /**
     * The declared relation named `$name` **including hidden relations** — the
     * hidden-inclusive twin of {@see relationNamed()} (which filters hidden out).
     * A flattened (`on()`) attribute idiomatically names a `hidden()` "internal
     * association", so the eager-load walk and its validation must still find it.
     */
    public function relationNamedIncludingHidden(string $name): ?\haddowg\JsonApi\Resource\Field\RelationInterface
    {
        foreach ($this->allFields() as $field) {
            if ($field instanceof \haddowg\JsonApi\Resource\Field\RelationInterface && $field->name() === $name) {
                return $field;
            }
        }

        return null;
    }

    /**
     * @return list<\haddowg\JsonApi\Resource\Field\RelationInterface>
     */
    protected function relationFields(): array
    {
        $relations = [];
        foreach ($this->allFields() as $field) {
            if ($field instanceof \haddowg\JsonApi\Resource\Field\RelationInterface && !$field->isHidden()) {
                $relations[] = $field;
            }
        }

        return $relations;
    }

    protected function idField(): ?Id
    {
        foreach ($this->allFields() as $field) {
            if ($field instanceof Id) {
                return $field;
            }
        }

        return null;
    }
}
