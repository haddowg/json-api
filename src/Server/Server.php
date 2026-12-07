<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Server;

use haddowg\JsonApi\Hydrator\HydratorInterface;
use haddowg\JsonApi\Operation\OperationHandler;
use haddowg\JsonApi\Operation\Psr7ToOperationHandlerAdapter;
use haddowg\JsonApi\Pagination\Paginator;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Internal\TimezoneName;
use haddowg\JsonApi\Resource\ProvidesOutputTimezoneInterface;
use haddowg\JsonApi\Response\DataResponse;
use haddowg\JsonApi\Response\ErrorResponse;
use haddowg\JsonApi\Response\IdentifierResponse;
use haddowg\JsonApi\Response\MetaResponse;
use haddowg\JsonApi\Response\NoContentResponse;
use haddowg\JsonApi\Response\RelatedResponse;
use haddowg\JsonApi\Schema\JsonApiObject;
use haddowg\JsonApi\Schema\Profile\ProfileInterface;
use haddowg\JsonApi\Schema\Profile\ProfileRegistry;
use haddowg\JsonApi\Serializer\SerializerInterface;
use haddowg\JsonApi\Server\Internal\MiddlewareDecorator;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * The per-API-version configuration root: the Resource registry (+ overrides), the
 * profile registry, base URI, JSON:API version, default `jsonapi.meta`, default
 * paginator, `json_encode` flags, the PSR-17 factories, and the ordered
 * middleware list for one API surface.
 *
 * It is a value (built fluently, immutable: each `with…()`/`register()` returns
 * a new instance) and is itself a PSR-15 {@see RequestHandlerInterface}:
 * {@see handle()} runs the middleware chain composed with the inner handler.
 * {@see dispatch()} invokes the configured {@see OperationHandler} directly,
 * bypassing the chain (for integration tests and programmatic calls).
 *
 * Multiple servers = multiple API versions; routing outside core dispatches to
 * the right one. It implements the {@see ServerInterface} render contract, so
 * the response value objects drop in as-is.
 */
final class Server implements ResolvingServerInterface, RequestHandlerInterface, ProvidesOutputTimezoneInterface, ConfiguresLinksInterface, \haddowg\JsonApi\Resource\ProvidesRelationAuthorizerInterface, \haddowg\JsonApi\Resource\ProvidesStorageCastInterface, \haddowg\JsonApi\Resource\RejectsReadOnlyAttributesInterface, \haddowg\JsonApi\Resource\DeclaresRelatedOnlyTypesInterface, \haddowg\JsonApi\Resource\DeclaresSingletonTypesInterface, \haddowg\JsonApi\Resource\ProvidesResourcesInterface, \haddowg\JsonApi\Remote\ProvidesTargetLoaderInterface
{
    /**
     * The partitions one partitioned page may ask for unless {@see withMaxPagePartitions()}
     * says otherwise.
     */
    public const int DEFAULT_MAX_PAGE_PARTITIONS = 50;

    private ResourceRegistry $resources;

    private ProfileRegistry $profiles;

    private string $baseUri = '';

    private string $jsonApiVersion = JsonApiObject::VERSION;

    /**
     * @var array<string, mixed>
     */
    private array $defaultMeta = [];

    private int $encodeOptions = 0;

    private ?\haddowg\JsonApi\Pagination\PaginatorInterface $defaultPaginator = null;

    private ?int $maxIncludeDepth = null;

    private int $maxPagePartitions = self::DEFAULT_MAX_PAGE_PARTITIONS;

    /**
     * The zone `DateTime` attributes render in when the field sets none of its own,
     * or null to render each value in the zone it carries. Pushed into the
     * {@see ResourceRegistry}, where resources read it.
     */
    private ?string $outputTimezone = null;

    /**
     * Whether to reject an unrecognized query-parameter family with a `400`
     * up front (before the operation handler runs). Default on: a client typo —
     * `?foo`, a misspelled `?pag[number]`, a wrong-cased custom param — that the
     * server does not recognize surfaces as a clean error instead of being
     * silently dropped (a wrong-but-`200` result). Relax it
     * ({@see withStrictQueryParameters()} false) to restore the
     * tolerant-by-default behaviour (silent ignore).
     */
    private bool $strictQueryParameters = true;

    /**
     * The implementation-specific query-parameter family base names this server
     * recognizes in addition to the reserved JSON:API families and `withCount`,
     * registered by the host ({@see withCustomQueryParameter()}). A negotiated
     * profile's keywords are added per request from the profile registry, not here.
     *
     * @var list<string>
     */
    private array $customQueryParameters = [];

    private ?ResponseFactoryInterface $responseFactory = null;

    private ?StreamFactoryInterface $streamFactory = null;

    /**
     * @var list<MiddlewareInterface>
     */
    private array $middleware = [];

    /**
     * The registered server-level `serving` handlers, fired once per dispatch
     * (= once per request) at the start of {@see dispatch()}, before the
     * operation handler runs. Each may throw a {@see \haddowg\JsonApi\Exception\JsonApiExceptionInterface}
     * to abort; the throw propagates out of {@see dispatch()} unchanged.
     *
     * @var list<\Closure(\haddowg\JsonApi\Request\JsonApiRequestInterface): void>
     */
    private array $serving = [];

    private \haddowg\JsonApi\Operation\OperationHandlerInterface|RequestHandlerInterface|null $handler = null;

    /**
     * The storage-aware relationship load-state predicate, or null for the
     * standalone default (every relation treated as loaded; linkage data always
     * emitted). Pushed into the {@see ResourceRegistry} — the resolver relations
     * actually consult — the same way the lazy instantiation factory is.
     */
    private ?\haddowg\JsonApi\Serializer\RelationshipLoadStateInterface $relationshipLoadState = null;

    /**
     * The storage-aware resolver that supplies a countable relation's cardinality
     * (the `meta.total` rendered on a `?withCount`-named relationship), or null for
     * the standalone default (no count available, so no `meta.total`). Pushed into
     * the {@see ResourceRegistry} the same way the load-state predicate is.
     */
    private ?\haddowg\JsonApi\Serializer\RelationshipCountInterface $relationshipCount = null;

    /**
     * The storage-aware resolver that supplies a rendered to-many relation's
     * first-page pagination state (the relationship-object pagination links), or
     * null for the standalone default (no such links emitted). Pushed into the {@see ResourceRegistry} the same way the
     * count resolver is.
     */
    private ?\haddowg\JsonApi\Serializer\RelationshipPaginationInterface $relationshipPagination = null;

    /**
     * The storage-aware resolver that supplies a rendered to-many relation's linkage
     * `data` out-of-band (the windowed page), so core renders it without the host
     * writing it back onto the parent's shared backing property, or null for the
     * standalone default (linkage read off the model). Pushed into the
     * {@see ResourceRegistry} the same way the pagination resolver is.
     */
    private ?\haddowg\JsonApi\Serializer\RelationshipLinkageInterface $relationshipLinkage = null;

    /**
     * The out-of-band contributor that supplies extra `links` members merged onto a
     * rendered resource object (alongside the author's `getLinks()`, author keys
     * winning), or null for the standalone default (a resource's links are exactly
     * what its serializer produces). Pushed into the {@see ResourceRegistry} the
     * same way the linkage resolver is.
     */
    private ?\haddowg\JsonApi\Serializer\ResourceLinkContributorInterface $resourceLinkContributor = null;

    private ?\haddowg\JsonApi\Resource\RelationAuthorizerInterface $relationAuthorizer = null;

    private ?\haddowg\JsonApi\Resource\StorageCastInterface $storageCast = null;

    private bool $rejectsReadOnlyAttributes = false;

    /**
     * @var list<string>
     */
    private array $relatedOnlyTypes = [];

    private bool $linkObjects = true;

    private ?\haddowg\JsonApi\OpenApi\DescribedByResolverInterface $describedByResolver = null;

    /**
     * The lazy instantiation factory threaded into the {@see ResourceRegistry}, or
     * null to fall back to plain `new`. Server is the single source of truth and
     * pushes it into the cloned registry on every clone.
     *
     * @var (\Closure(class-string): object)|null
     */
    private ?\Closure $resolver = null;

    /**
     * The resolver that supplies a localized/overridden message template per error
     * code, or null for the default (each error renders its own inline copy).
     * Unlike the relationship resolvers this is read directly by the response layer
     * (via {@see ServerInterface}) at render time, so it is a plain config value —
     * not pushed into the {@see ResourceRegistry}.
     */
    private ?\haddowg\JsonApi\Schema\Error\ErrorMessageResolverInterface $errorMessageResolver = null;

    private ?\haddowg\JsonApi\Scope\ScopeEnforcer $scopeEnforcer = null;

    public function __construct()
    {
        $this->resources = new ResourceRegistry();
        $this->profiles = new ProfileRegistry();
    }

    public static function make(): self
    {
        return new self();
    }

    public function withBaseUri(string $baseUri): self
    {
        $self = clone $this;
        $self->baseUri = $baseUri;

        return $self;
    }

    public function withVersion(string $jsonApiVersion): self
    {
        $self = clone $this;
        $self->jsonApiVersion = $jsonApiVersion;

        return $self;
    }

    /**
     * @param array<string, mixed> $meta
     */
    public function withDefaultMeta(array $meta): self
    {
        $self = clone $this;
        $self->defaultMeta = $meta;

        return $self;
    }

    public function withEncodeOptions(int $encodeOptions): self
    {
        $self = clone $this;
        $self->encodeOptions = $encodeOptions;

        return $self;
    }

    public function withDefaultPaginator(?\haddowg\JsonApi\Pagination\PaginatorInterface $paginator): self
    {
        $self = clone $this;
        $self->defaultPaginator = $paginator;

        return $self;
    }

    /**
     * Sets the resolver the response layer consults to localize or override an
     * error's `title`/`detail` per its stable `code` (an integration binds a thin
     * adapter over its framework translator). Passing `null` (the default) restores
     * the standalone behaviour: every error renders its own inline copy. Only the
     * copy is resolvable — an error's `code` and `status` are never overridden.
     */
    public function withErrorMessageResolver(?\haddowg\JsonApi\Schema\Error\ErrorMessageResolverInterface $resolver): self
    {
        $self = clone $this;
        $self->errorMessageResolver = $resolver;

        return $self;
    }

    /**
     * Sets the default maximum include depth (number of relationship hops from the
     * primary resource) for every resource this server renders. Core is
     * unopinionated: `null` (the default) means unlimited, as does any value
     * `<= 0`. A resource may override it via
     * {@see \haddowg\JsonApi\Serializer\IncludeControlsInterface::maxIncludeDepth()}.
     */
    public function withMaxIncludeDepth(?int $depth): self
    {
        $self = clone $this;
        $self->maxIncludeDepth = $depth;

        return $self;
    }

    /**
     * Caps the partitions one partitioned page may ask for: a `page[partition]` request
     * whose filter holds more distinct values is refused with a `400`
     * {@see \haddowg\JsonApi\Exception\PagePartitionLimitExceeded}. The default is
     * {@see DEFAULT_MAX_PAGE_PARTITIONS}.
     *
     * @throws \InvalidArgumentException when `$max` is below one
     */
    public function withMaxPagePartitions(int $max): self
    {
        if ($max < 1) {
            throw new \InvalidArgumentException(\sprintf('The page partition cap must be at least 1, got %d.', $max));
        }

        $self = clone $this;
        $self->maxPagePartitions = $max;

        return $self;
    }

    /**
     * Toggles strict query-parameter validation (default `true`). When on, a
     * query parameter whose **family base name** the server does not recognize is
     * rejected with a `400` {@see \haddowg\JsonApi\Exception\QueryParamUnrecognized}
     * up front, before the operation handler runs — so a client typo surfaces as a
     * clean error rather than a silently-dropped, wrong-but-`200` result. Passing
     * `false` restores the tolerant behaviour: an unrecognized family is ignored.
     *
     * The recognized set is the reserved JSON:API families, `withCount`, every
     * {@see withCustomQueryParameter()} the host registered, and the reserved
     * keywords of every registered profile the request negotiated.
     */
    public function withStrictQueryParameters(bool $strict = true): self
    {
        $self = clone $this;
        $self->strictQueryParameters = $strict;

        return $self;
    }

    /**
     * Registers one or more implementation-specific query-parameter family base
     * names this server recognizes (e.g. a host's own `withTrashed`), so strict
     * validation does not reject them. Each name should carry a non-`a-z`
     * character to satisfy the spec's custom-parameter naming rule, though the
     * recognition itself is name-exact and does not enforce that.
     *
     * Appends to the existing set; `withCount` and the reserved JSON:API families
     * are always recognized and need not be registered. A negotiated profile's
     * keywords are recognized automatically and likewise need no registration.
     */
    public function withCustomQueryParameter(string ...$names): self
    {
        $self = clone $this;
        $self->customQueryParameters = [...$this->customQueryParameters, ...\array_values($names)];

        return $self;
    }

    public function withPsr17(ResponseFactoryInterface $responseFactory, StreamFactoryInterface $streamFactory): self
    {
        $self = clone $this;
        $self->responseFactory = $responseFactory;
        $self->streamFactory = $streamFactory;

        return $self;
    }

    /**
     * Registers a server-level `serving` handler, fired once per dispatch
     * (= once per request) at the start of {@see dispatch()}, before the
     * operation runs — the request-scoped seam for cross-cutting concerns
     * (authorization gates, request-wide setup) that every operation shares.
     *
     * Handlers are appended: each call adds one more, and on dispatch they fire
     * in registration order. A handler may throw a
     * {@see \haddowg\JsonApi\Exception\JsonApiExceptionInterface} to abort the
     * request — the throw propagates out of {@see dispatch()} unchanged (callers
     * already map JSON:API exceptions to error responses), so the operation
     * handler never runs.
     *
     * @param \Closure(\haddowg\JsonApi\Request\JsonApiRequestInterface): void $handler
     */
    public function withServing(\Closure $handler): self
    {
        $self = clone $this;
        $self->serving[] = $handler;

        return $self;
    }

    /**
     * Registers a Resource class for its declared type, with optional
     * serializer / hydrator overrides.
     *
     * @param class-string<AbstractResource>         $resource
     * @param class-string<SerializerInterface>|null $serializer
     * @param class-string<HydratorInterface>|null   $hydrator
     */
    public function register(string $resource, ?string $serializer = null, ?string $hydrator = null): self
    {
        $self = clone $this;
        $self->resources = clone $this->resources;
        $self->resources->setResolver($self->resolver);
        $self->resources->setRelationshipLoadState($self->relationshipLoadState);
        $self->resources->setRelationshipCount($self->relationshipCount);
        $self->resources->setRelationshipPagination($self->relationshipPagination);
        $self->resources->setRelationshipLinkage($self->relationshipLinkage);
        $self->resources->setResourceLinkContributor($self->resourceLinkContributor);
        $self->resources->register($resource, $serializer, $hydrator);

        return $self;
    }

    /**
     * Registers a bare serializer + hydrator pair under an explicit `$type`, with
     * no Resource class. At least one of the two must be supplied; the missing
     * concern has no Resource fallback. Use this when a type has no field-driven
     * Resource declaration.
     *
     * @param class-string<SerializerInterface>|null $serializer
     * @param class-string<HydratorInterface>|null   $hydrator
     */
    public function registerSerializerHydrator(string $type, ?string $serializer = null, ?string $hydrator = null): self
    {
        $self = clone $this;
        $self->resources = clone $this->resources;
        $self->resources->setResolver($self->resolver);
        $self->resources->setRelationshipLoadState($self->relationshipLoadState);
        $self->resources->setRelationshipCount($self->relationshipCount);
        $self->resources->setRelationshipPagination($self->relationshipPagination);
        $self->resources->setRelationshipLinkage($self->relationshipLinkage);
        $self->resources->setResourceLinkContributor($self->resourceLinkContributor);
        $self->resources->registerSerializerHydrator($type, $serializer, $hydrator);

        return $self;
    }

    /**
     * Sets the lazy instantiation factory the registry uses to build registered
     * Resources, serializers and hydrators. Accepts a PSR-11 container or any
     * `callable(class-string): object`; both are normalised to a `\Closure`. With
     * no resolver set the registry falls back to plain `new`.
     *
     * Lookups are lazy, so calling this before or after `register()` is
     * equivalent — the resolver lives on the registry and is consulted on first
     * lookup of each type.
     *
     * @param \Psr\Container\ContainerInterface|callable(class-string): object $resolver
     */
    public function withContainer(\Psr\Container\ContainerInterface|callable $resolver): self
    {
        $self = clone $this;
        $self->resolver = self::normalise($resolver);
        $self->resources = clone $this->resources;
        $self->resources->setResolver($self->resolver);
        $self->resources->setRelationshipLoadState($self->relationshipLoadState);
        $self->resources->setRelationshipCount($self->relationshipCount);
        $self->resources->setRelationshipPagination($self->relationshipPagination);
        $self->resources->setRelationshipLinkage($self->relationshipLinkage);
        $self->resources->setResourceLinkContributor($self->resourceLinkContributor);

        return $self;
    }

    /**
     * Injects the storage-aware predicate relations consult — when they are lazy
     * ({@see \haddowg\JsonApi\Resource\Field\RelationInterface::emitsDataOnlyWhenLoaded()})
     * — to decide whether their linkage is already loaded and so cheap to emit.
     * Passing `null` (the default) restores the standalone behaviour: every
     * relation is treated as loaded and its linkage data is emitted as today.
     */
    public function withRelationshipLoadState(?\haddowg\JsonApi\Serializer\RelationshipLoadStateInterface $relationshipLoadState): self
    {
        $self = clone $this;
        $self->relationshipLoadState = $relationshipLoadState;
        $self->resources = clone $this->resources;
        $self->resources->setResolver($self->resolver);
        $self->resources->setRelationshipLoadState($self->relationshipLoadState);
        $self->resources->setRelationshipCount($self->relationshipCount);
        $self->resources->setRelationshipPagination($self->relationshipPagination);
        $self->resources->setRelationshipLinkage($self->relationshipLinkage);
        $self->resources->setResourceLinkContributor($self->resourceLinkContributor);

        return $self;
    }

    /**
     * Injects the storage-aware resolver a countable relation consults — when it
     * is {@see \haddowg\JsonApi\Resource\Field\RelationInterface::isCountable()}
     * and named in the request's `?withCount` — for the `meta.total` rendered on
     * its relationship object. Passing `null` (the default) restores the standalone
     * behaviour: no count is available, so no `meta.total` is emitted even for a
     * countable, `?withCount`-named relation. The data-layer adapter batches the
     * counts across the fetched page (avoiding an N+1) and supplies them here.
     */
    public function withRelationshipCount(?\haddowg\JsonApi\Serializer\RelationshipCountInterface $relationshipCount): self
    {
        $self = clone $this;
        $self->relationshipCount = $relationshipCount;
        $self->resources = clone $this->resources;
        $self->resources->setResolver($self->resolver);
        $self->resources->setRelationshipLoadState($self->relationshipLoadState);
        $self->resources->setRelationshipCount($self->relationshipCount);
        $self->resources->setRelationshipPagination($self->relationshipPagination);
        $self->resources->setRelationshipLinkage($self->relationshipLinkage);
        $self->resources->setResourceLinkContributor($self->resourceLinkContributor);

        return $self;
    }

    /**
     * Injects the storage-aware resolver a rendered to-many relation consults for its
     * first-page pagination state, rendered as the relationship-object `first` /
     * `prev` / `next` / `last` links. Passing `null` (the default) restores the
     * standalone behaviour: no relationship-object pagination links are emitted. The
     * data-layer adapter cuts each rendered to-many to its first page under
     * {@see linkagePaginator()} and supplies the page here.
     */
    public function withRelationshipPagination(?\haddowg\JsonApi\Serializer\RelationshipPaginationInterface $relationshipPagination): self
    {
        $self = clone $this;
        $self->relationshipPagination = $relationshipPagination;
        $self->resources = clone $this->resources;
        $self->resources->setResolver($self->resolver);
        $self->resources->setRelationshipLoadState($self->relationshipLoadState);
        $self->resources->setRelationshipCount($self->relationshipCount);
        $self->resources->setRelationshipPagination($self->relationshipPagination);
        $self->resources->setRelationshipLinkage($self->relationshipLinkage);
        $self->resources->setResourceLinkContributor($self->resourceLinkContributor);

        return $self;
    }

    /**
     * Injects the storage-aware resolver a rendered to-many relation consults for its
     * linkage `data` supplied OUT-OF-BAND — the Relationship Queries profile's windowed
     * page, supplied per (parent, relation) so core renders it WITHOUT the host writing
     * it back onto (and corrupting) the parent's shared backing property. Passing `null`
     * (the default) restores the standalone behaviour: linkage is read off the model.
     */
    public function withRelationshipLinkage(?\haddowg\JsonApi\Serializer\RelationshipLinkageInterface $relationshipLinkage): self
    {
        $self = clone $this;
        $self->relationshipLinkage = $relationshipLinkage;
        $self->resources = clone $this->resources;
        $self->resources->setResolver($self->resolver);
        $self->resources->setRelationshipLoadState($self->relationshipLoadState);
        $self->resources->setRelationshipCount($self->relationshipCount);
        $self->resources->setRelationshipPagination($self->relationshipPagination);
        $self->resources->setRelationshipLinkage($self->relationshipLinkage);
        $self->resources->setResourceLinkContributor($self->resourceLinkContributor);

        return $self;
    }

    /**
     * Injects the out-of-band contributor a rendered resource object consults for EXTRA
     * `links` members — merged ALONGSIDE the author's `getLinks()` (an author-supplied
     * key wins; the convention `self` is still added when neither supplied one) — so a
     * framework binding can publish host-owned, router-generated links the author's
     * resource declaration knows nothing about (and so cannot drop). Passing `null`
     * (the default) restores the standalone behaviour: a resource's links are exactly
     * what its serializer's `getLinks()` plus the convention `self` produce.
     */
    public function withResourceLinkContributor(?\haddowg\JsonApi\Serializer\ResourceLinkContributorInterface $resourceLinkContributor): self
    {
        $self = clone $this;
        $self->resourceLinkContributor = $resourceLinkContributor;
        $self->resources = clone $this->resources;
        $self->resources->setResolver($self->resolver);
        $self->resources->setRelationshipLoadState($self->relationshipLoadState);
        $self->resources->setRelationshipCount($self->relationshipCount);
        $self->resources->setRelationshipPagination($self->relationshipPagination);
        $self->resources->setRelationshipLinkage($self->relationshipLinkage);
        $self->resources->setResourceLinkContributor($self->resourceLinkContributor);

        return $self;
    }

    /**
     * Whether the links the server builds (the by-convention resource and relationship
     * links, the top-level `self`, pagination links and contributed links) render as
     * JSON:API link objects (`{"href": …}`), the default, or as bare URI strings.
     * Links an author supplies through `getLinks()` keep the shape the author gave them
     * either way.
     */
    public function withLinkObjects(bool $enabled = true): self
    {
        $self = clone $this;
        $self->linkObjects = $enabled;

        return $self;
    }

    /**
     * Sets the resolver that gives each built link object a `describedby` pointing at
     * the OpenAPI operation that describes the link's target, and each document a
     * top-level `links.describedby` pointing at the operation that produced it. `null`
     * (the default) renders no `describedby`.
     */
    public function withDescribedByResolver(?\haddowg\JsonApi\OpenApi\DescribedByResolverInterface $resolver): self
    {
        $self = clone $this;
        $self->describedByResolver = $resolver;

        return $self;
    }

    /**
     * Renders every `DateTime` attribute in `$timezone` unless the field sets its own
     * `outputTimezone()`. `Date` and `Time` attributes are left alone: moving a
     * calendar date or a time of day into another zone can change its value, so they
     * convert only when the field asks. Passing `null` (the default) formats each
     * value in the zone it carries.
     *
     * @throws \InvalidArgumentException when PHP does not recognise `$timezone`
     */
    public function withOutputTimezone(?string $timezone): self
    {
        $self = clone $this;
        $self->outputTimezone = $timezone === null ? null : TimezoneName::assertValid($timezone, 'withOutputTimezone');
        $self->resources = clone $this->resources;
        $self->resources->setOutputTimezone($self->outputTimezone);

        return $self;
    }

    /**
     * Sets the host's relation authorizer, which decides per parent whether a rendered
     * relationship carries its data and included resources, and whether a flattened
     * `on()` attribute may be written onto its related model. Passing `null` (the
     * default) renders and writes without asking.
     */
    public function withRelationAuthorizer(?\haddowg\JsonApi\Resource\RelationAuthorizerInterface $relationAuthorizer): self
    {
        $self = clone $this;
        $self->relationAuthorizer = $relationAuthorizer;
        $self->resources = clone $this->resources;
        $self->resources->setRelationAuthorizer($relationAuthorizer);

        return $self;
    }

    public function relationAuthorizer(): ?\haddowg\JsonApi\Resource\RelationAuthorizerInterface
    {
        return $this->relationAuthorizer;
    }

    /**
     * Sets the host's storage cast, which puts each attribute value core writes to a
     * model in the form the data layer stores, such as a decimal column's string.
     * Passing `null` (the default) writes each value as its field hydrated it.
     */
    public function withStorageCast(?\haddowg\JsonApi\Resource\StorageCastInterface $storageCast): self
    {
        $self = clone $this;
        $self->storageCast = $storageCast;
        $self->resources = clone $this->resources;
        $self->resources->setStorageCast($storageCast);

        return $self;
    }

    public function storageCast(): ?\haddowg\JsonApi\Resource\StorageCastInterface
    {
        return $this->storageCast;
    }

    /**
     * Refuses an operation whose request's access token does not grant the scopes it
     * needs, with a `403 INSUFFICIENT_SCOPE`, and drops an included resource the caller
     * may not read from the rendered document. The check runs after query validation and
     * before the serving hooks and the handler, on {@see dispatch()} and on the PSR-15
     * {@see handle()} path alike. Passing `null` (the default) turns it off.
     */
    public function withScopeEnforcement(?\haddowg\JsonApi\Scope\ScopeEnforcer $enforcer): self
    {
        $self = clone $this;
        $self->scopeEnforcer = $enforcer;

        return $self;
    }

    public function scopeEnforcer(): ?\haddowg\JsonApi\Scope\ScopeEnforcer
    {
        return $this->scopeEnforcer;
    }

    /**
     * Rejects a write body that sends an attribute the client cannot write in that
     * request (read-only, computed, or read-only on this verb or by its predicate) with
     * a `403 ATTRIBUTE_WRITE_PROHIBITED`, one error per attribute. Off by default, which
     * ignores such attributes; the spec allows either.
     */
    public function withReadOnlyAttributesRejected(bool $reject = true): self
    {
        $self = clone $this;
        $self->rejectsReadOnlyAttributes = $reject;
        $self->resources = clone $this->resources;
        $self->resources->setRejectsReadOnlyAttributes($reject);

        return $self;
    }

    public function rejectsReadOnlyAttributes(): bool
    {
        return $this->rejectsReadOnlyAttributes;
    }

    /**
     * Marks types as related-only: they serve no endpoint of their own, so their
     * resources render no by-convention `self` link and their relationship objects no
     * `self`, `related` or page links. They still render as related and included
     * resources. Replaces any earlier set.
     */
    public function withRelatedOnlyTypes(string ...$types): self
    {
        $self = clone $this;
        $self->relatedOnlyTypes = \array_values(\array_unique($types));
        $self->resources = clone $this->resources;
        $self->resources->setRelatedOnlyTypes($self->relatedOnlyTypes);

        return $self;
    }

    public function isRelatedOnly(string $type): bool
    {
        return \in_array($type, $this->relatedOnlyTypes, true) || $this->resources->isRemote($type);
    }

    /**
     * Registers a type another server owns, from the descriptor `bin/json-api remote:import`
     * wrote. Its resources render through a {@see \haddowg\JsonApi\Remote\RemoteSerializer},
     * the include and scope checks walk its descriptor's relations, and it serves no
     * endpoint here, so it counts as related-only. A relation to it must be read-only.
     *
     * @throws \LogicException when the type is already registered
     */
    public function withRemoteType(\haddowg\JsonApi\Remote\RemoteTypeDescriptor $descriptor): self
    {
        $self = clone $this;
        $self->resources = clone $this->resources;
        $self->resources->registerRemote($descriptor);

        return $self;
    }

    /**
     * The descriptors of the remote types, in registration order.
     *
     * @return list<\haddowg\JsonApi\Remote\RemoteTypeDescriptor>
     */
    public function remoteTypes(): array
    {
        return $this->resources->remoteTypes();
    }

    /**
     * Injects the loader a remote resource's relation targets come from when its owner's
     * response didn't include them. Passing `null` (the default) renders such a target as
     * linkage only.
     */
    public function withRemoteTargetLoader(?\haddowg\JsonApi\Remote\TargetLoaderInterface $loader): self
    {
        $self = clone $this;
        $self->resources = clone $this->resources;
        $self->resources->setTargetLoader($loader);

        return $self;
    }

    public function targetLoader(): ?\haddowg\JsonApi\Remote\TargetLoaderInterface
    {
        return $this->resources->targetLoader();
    }

    /**
     * Whether the registered type `$type` is a singleton
     * ({@see \haddowg\JsonApi\Resource\SingletonResourceInterface}).
     */
    public function isSingleton(string $type): bool
    {
        return $this->resources->isSingleton($type);
    }

    /**
     * The caller's id for the singleton type `$type`, or `null` when the caller has none or
     * the type isn't a singleton. Resolve it once per request and carry it on a
     * {@see \haddowg\JsonApi\Operation\Target::singleton()} target;
     * {@see \haddowg\JsonApi\Operation\OperationFactory} does so for a singleton target
     * that has no id yet.
     */
    public function resolveSingletonId(string $type, \haddowg\JsonApi\Resource\SingletonContext $context): ?string
    {
        return $this->resources->resolveSingletonId($type, $context);
    }

    public function withProfile(ProfileInterface $profile): self
    {
        $self = clone $this;
        $self->profiles = clone $this->profiles;
        $self->profiles->register($profile);

        return $self;
    }

    /**
     * Replaces the ordered middleware list.
     *
     * @param list<MiddlewareInterface> $middleware
     */
    public function withMiddleware(array $middleware): self
    {
        $self = clone $this;
        $self->middleware = \array_values($middleware);

        return $self;
    }

    /**
     * Sets the inner handler the middleware chain wraps. An {@see OperationHandler}
     * is wrapped in {@see Psr7ToOperationHandlerAdapter} automatically; a bare
     * PSR-15 handler is also accepted directly.
     */
    public function withHandler(\haddowg\JsonApi\Operation\OperationHandlerInterface|RequestHandlerInterface $handler): self
    {
        $self = clone $this;
        $self->handler = $handler;

        return $self;
    }

    // --- ServerInterface -----------------------------------------------------

    public function baseUri(): string
    {
        return $this->baseUri;
    }

    public function jsonApiVersion(): string
    {
        return $this->jsonApiVersion;
    }

    public function defaultMeta(): array
    {
        return $this->defaultMeta;
    }

    public function encodeOptions(): int
    {
        return $this->encodeOptions;
    }

    public function profiles(): ProfileRegistry
    {
        return $this->profiles;
    }

    public function responseFactory(): ResponseFactoryInterface
    {
        return $this->responseFactory
            ?? throw new \LogicException('No PSR-17 response factory configured; call withPsr17().');
    }

    public function streamFactory(): StreamFactoryInterface
    {
        return $this->streamFactory
            ?? throw new \LogicException('No PSR-17 stream factory configured; call withPsr17().');
    }

    // --- Resource registry accessors ------------------------------------------

    /**
     * @internal the registry is package-internal; consumers reach a type's
     *           Resource via {@see resourceFor()}, and register through the fluent
     *           {@see register()} / {@see registerSerializerHydrator()}
     */
    public function resources(): ResourceRegistry
    {
        return $this->resources;
    }

    /**
     * The {@see AbstractResource} registered for `$type`.
     *
     * @throws \haddowg\JsonApi\Exception\NoResourceRegistered when `$type` has no Resource class
     */
    public function resourceFor(string $type): AbstractResource
    {
        return $this->resources->resourceFor($type);
    }

    /**
     * Whether `$type` has a Resource class (vs a bare serializer/hydrator pair) —
     * the presence-check mirror of {@see resourceFor()}.
     */
    public function hasResourceFor(string $type): bool
    {
        return $this->resources->hasResourceFor($type);
    }

    public function defaultPaginator(): ?\haddowg\JsonApi\Pagination\PaginatorInterface
    {
        return $this->defaultPaginator;
    }

    /**
     * The paginator `$relation`'s related collection is served with: the relation's
     * own `paginate()`, else its related resource's `pagination()`, else this server's
     * default. A polymorphic relation has no single related resource, so it skips that
     * step. `null` for a to-one, or for a relation declared `withoutPagination()`. It
     * never partitions: any partition keys are dropped, so a related or relationship read
     * ignores `page[partition]`.
     */
    public function relationPaginator(\haddowg\JsonApi\Resource\Field\RelationInterface $relation): ?\haddowg\JsonApi\Pagination\PaginatorInterface
    {
        if (!$relation->isToMany()) {
            return null;
        }

        $relatedTypes = $relation->relatedTypes();
        $relatedResource = !$relation instanceof \haddowg\JsonApi\Resource\Field\PolymorphicRelationInterface
            && \count($relatedTypes) === 1
            && $this->hasResourceFor($relatedTypes[0])
                ? $this->resourceFor($relatedTypes[0])
                : null;

        $paginator = $relation->pagination($relatedResource?->pagination($this->defaultPaginator) ?? $this->defaultPaginator);

        // Partitioned pages belong to the collection endpoint, so a relation never inherits its keys.
        return $paginator instanceof \haddowg\JsonApi\Pagination\PartitionablePaginatorInterface && $paginator->partitionKeys() !== []
            ? $paginator->partitionableBy()
            : $paginator;
    }

    /**
     * The paginator a rendered to-many's linkage is cut to: wherever its `data`
     * renders, included or declared `withData()`, it holds the first page under
     * {@see relationPaginator()}. `null` keeps the whole set: a to-one, a relation
     * declared `withoutPagination()`, and one that exposes neither its relationship
     * nor its related endpoint, which leaves no page to link to.
     */
    public function linkagePaginator(\haddowg\JsonApi\Resource\Field\RelationInterface $relation): ?\haddowg\JsonApi\Pagination\PaginatorInterface
    {
        if (!$relation->exposesRelationshipEndpoint() && !$relation->exposesRelatedEndpoint()) {
            return null;
        }

        return $this->relationPaginator($relation);
    }

    public function errorMessageResolver(): ?\haddowg\JsonApi\Schema\Error\ErrorMessageResolverInterface
    {
        return $this->errorMessageResolver;
    }

    public function outputTimezone(): ?string
    {
        return $this->outputTimezone;
    }

    /**
     * The most partitions one partitioned page may ask for.
     */
    public function maxPagePartitions(): int
    {
        return $this->maxPagePartitions;
    }

    public function maxIncludeDepth(): ?int
    {
        return $this->maxIncludeDepth;
    }

    /**
     * Whether strict query-parameter validation is on (default `true`).
     */
    public function strictQueryParameters(): bool
    {
        return $this->strictQueryParameters;
    }

    /**
     * The host-registered custom query-parameter family base names, in
     * registration order — exposed primarily for inspection and tests.
     *
     * @return list<string>
     */
    public function customQueryParameters(): array
    {
        return $this->customQueryParameters;
    }

    /**
     * The registered server-level `serving` handlers, in registration order —
     * exposed primarily for inspection and tests.
     *
     * @return list<\Closure(\haddowg\JsonApi\Request\JsonApiRequestInterface): void>
     */
    public function serving(): array
    {
        return $this->serving;
    }

    public function serializerFor(string $type): SerializerInterface
    {
        return $this->resources->serializerFor($type);
    }

    public function hasSerializerFor(string $type): bool
    {
        return $this->resources->hasSerializerFor($type);
    }

    public function relationshipLoadState(): ?\haddowg\JsonApi\Serializer\RelationshipLoadStateInterface
    {
        return $this->relationshipLoadState;
    }

    public function relationshipCount(): ?\haddowg\JsonApi\Serializer\RelationshipCountInterface
    {
        return $this->relationshipCount;
    }

    public function relationshipPagination(): ?\haddowg\JsonApi\Serializer\RelationshipPaginationInterface
    {
        return $this->relationshipPagination;
    }

    public function relationshipLinkage(): ?\haddowg\JsonApi\Serializer\RelationshipLinkageInterface
    {
        return $this->relationshipLinkage;
    }

    public function resourceLinkContributor(): ?\haddowg\JsonApi\Serializer\ResourceLinkContributorInterface
    {
        return $this->resourceLinkContributor;
    }

    public function rendersLinkObjects(): bool
    {
        return $this->linkObjects;
    }

    public function describedByResolver(): ?\haddowg\JsonApi\OpenApi\DescribedByResolverInterface
    {
        return $this->describedByResolver;
    }

    public function hydratorFor(string $type): HydratorInterface
    {
        return $this->resources->hydratorFor($type);
    }

    public function hasHydratorFor(string $type): bool
    {
        return $this->resources->hasHydratorFor($type);
    }

    // --- PSR-15 entry point + programmatic dispatch -------------------------

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $handler = $this->innerHandler();

        foreach (\array_reverse($this->middleware) as $middleware) {
            $handler = new MiddlewareDecorator($middleware, $handler);
        }

        return $handler->handle($request);
    }

    /**
     * Invokes the configured {@see OperationHandler} directly, without the PSR-15
     * chain. A resource or relationship write's numbers are first put in the type their
     * fields document, as {@see \haddowg\JsonApi\Resource\WireNumbers} describes. The operation is assumed pre-constructed and complete, so a singleton
     * target must already carry the caller's resolved id; only
     * {@see \haddowg\JsonApi\Operation\OperationFactory} resolves one.
     *
     * A {@see \haddowg\JsonApi\Response\SeeOtherResponse} returned by a custom action
     * whose declared {@see \haddowg\JsonApi\OpenApi\Metadata\SeeOther} names a media
     * type is marked as the action's URL, so it renders as the location document or the
     * `303` by the request's `Accept`. Any other stays the plain `303`.
     *
     * A {@see DataResponse} returned by a custom action declaring an
     * {@see \haddowg\JsonApi\OpenApi\Metadata\ActionCreated} and no `200` resource
     * document renders `201` unless the handler set its own status.
     */
    public function dispatch(
        \haddowg\JsonApi\Operation\JsonApiOperationInterface $operation,
    ): DataResponse|MetaResponse|RelatedResponse|IdentifierResponse|NoContentResponse|\haddowg\JsonApi\Response\AcceptedResponse|\haddowg\JsonApi\Response\SeeOtherResponse|\haddowg\JsonApi\Response\AtomicResultsResponse|ErrorResponse|\haddowg\JsonApi\Response\RawResponse {
        $handler = $this->handler;
        if (!$handler instanceof \haddowg\JsonApi\Operation\OperationHandlerInterface) {
            throw new \LogicException('Server::dispatch() requires an OperationHandler; call withHandler().');
        }

        $operation = \haddowg\JsonApi\Resource\WireNumbers::operation($operation, $this);
        $this->validateQueryParameters($operation);
        $this->scopeEnforcer?->enforce($operation, $this->resources);
        $this->fireServing($operation);

        $response = \haddowg\JsonApi\Response\Internal\PrimaryType::record($handler->handle($operation), $operation, $this);
        $location = $operation instanceof \haddowg\JsonApi\Operation\CustomActionOperation
            ? \haddowg\JsonApi\OpenApi\Metadata\ActionResponses::location($operation->responds())
            : null;
        if ($location?->mediaType !== null && $response instanceof \haddowg\JsonApi\Response\SeeOtherResponse) {
            $response = $response->fromAction($location);
        }
        $dataStatus = $operation instanceof \haddowg\JsonApi\Operation\CustomActionOperation
            ? \haddowg\JsonApi\OpenApi\Metadata\ActionResponses::dataStatus($operation->responds())
            : null;
        if ($dataStatus !== null && $response instanceof DataResponse) {
            $response = $response->withDefaultStatus($dataStatus);
        }

        return \haddowg\JsonApi\Schema\Link\Internal\LinkRendering::describeResponse($response, $operation, $this);
    }

    /**
     * Runs the up-front query-parameter validation for the dispatched operation
     * when it is backed by an HTTP request. A programmatic dispatch with no HTTP
     * message has no query string to validate and is skipped.
     *
     * @throws \haddowg\JsonApi\Exception\JsonApiExceptionInterface
     */
    private function validateQueryParameters(
        \haddowg\JsonApi\Operation\JsonApiOperationInterface $operation,
    ): void {
        $request = $operation->context()->httpRequest();
        if (!$request instanceof \haddowg\JsonApi\Request\JsonApiRequestInterface) {
            return;
        }

        $this->validateStrictQueryParametersOf($request);

        $target = $operation->target();
        if ($operation instanceof \haddowg\JsonApi\Operation\FetchResourceOperation && $target->id === null && !$target->singleton) {
            $this->validatePagePartition($request, $target->type);
        }
        if ($operation instanceof \haddowg\JsonApi\Operation\FetchRelatedOperation
            || $operation instanceof \haddowg\JsonApi\Operation\FetchRelationshipOperation) {
            $this->refuseWriteOnlyRelationRead($request, $target);
        }
        match (true) {
            $operation instanceof \haddowg\JsonApi\Operation\FetchResourceOperation,
            $operation instanceof \haddowg\JsonApi\Operation\CreateResourceOperation,
            $operation instanceof \haddowg\JsonApi\Operation\UpdateResourceOperation => $this->validateIncludePaths($request, $target, false),
            $operation instanceof \haddowg\JsonApi\Operation\FetchRelatedOperation => $this->validateIncludePaths($request, $target, true),
            $operation instanceof \haddowg\JsonApi\Operation\FetchRelationshipOperation => $this->validateRelationshipIncludePaths($request, $target, false),
            $operation instanceof \haddowg\JsonApi\Operation\UpdateRelationshipOperation,
            $operation instanceof \haddowg\JsonApi\Operation\AddToRelationshipOperation,
            $operation instanceof \haddowg\JsonApi\Operation\RemoveFromRelationshipOperation => $this->validateRelationshipIncludePaths($request, $target, true),
            default => null,
        };
    }

    /**
     * The PSR-15 twin of {@see validateQueryParameters()}, run by the adapter
     * before it builds the operation. The operation is not built yet, so the
     * include root comes from the routed {@see \haddowg\JsonApi\Operation\Target}
     * crossed with the HTTP method, the same shape {@see \haddowg\JsonApi\Operation\OperationFactory}
     * dispatches on.
     *
     * @throws \haddowg\JsonApi\Exception\JsonApiExceptionInterface
     */
    private function validateQueryParametersOfRequest(
        \haddowg\JsonApi\Request\JsonApiRequestInterface $request,
    ): void {
        $this->validateStrictQueryParametersOf($request);

        $target = $request->getAttribute(\haddowg\JsonApi\Operation\Target::class);
        if (!$target instanceof \haddowg\JsonApi\Operation\Target) {
            return;
        }

        $method = \strtoupper($request->getMethod());
        if ($method === 'GET' && !$target->hasRelationship() && $target->id === null && !$target->singleton) {
            $this->validatePagePartition($request, $target->type);
        }
        if ($method === 'GET' && $target->hasRelationship()) {
            $this->refuseWriteOnlyRelationRead($request, $target);
        }
        if (!$target->hasRelationship() && \in_array($method, ['GET', 'POST', 'PATCH'], true)) {
            $this->validateIncludePaths($request, $target, false);
        } elseif ($method === 'GET' && $target->hasRelationship() && !$target->isRelationshipEndpoint) {
            $this->validateIncludePaths($request, $target, true);
        } elseif ($method === 'GET' && $target->hasRelationship()) {
            $this->validateRelationshipIncludePaths($request, $target, false);
        } elseif ($target->hasRelationship() && \in_array($method, ['POST', 'PATCH', 'DELETE'], true)) {
            $this->validateRelationshipIncludePaths($request, $target, true);
        }
    }

    /**
     * Checks a collection read sent with `page[partition]` up front, when the collection's
     * paginator partitions by some key: the strategy must partition by the requested key, the request must send values for its filter, a
     * cursor strategy must get no cursor, and the values must not exceed
     * {@see maxPagePartitions()}.
     *
     * @throws \haddowg\JsonApi\Exception\JsonApiExceptionInterface
     */
    private function validatePagePartition(\haddowg\JsonApi\Request\JsonApiRequestInterface $request, string $type): void
    {
        $key = \haddowg\JsonApi\Pagination\PartitionRequest::key($request);
        if ($key === null) {
            return;
        }

        // A collection whose paginator partitions by no key ignores `page[partition]`.
        $paginator = $this->hasResourceFor($type) ? $this->resourceFor($type)->pagination($this->defaultPaginator) : $this->defaultPaginator;
        if (!$paginator instanceof \haddowg\JsonApi\Pagination\PartitionablePaginatorInterface) {
            return;
        }

        $window = $paginator->partitionedWindow($request);
        if ($window !== null && \count($window->values) > $this->maxPagePartitions) {
            throw new \haddowg\JsonApi\Exception\PagePartitionLimitExceeded($key, \count($window->values), $this->maxPagePartitions);
        }
    }

    /**
     * Refuses a read of the related or relationship endpoint of a relation that is
     * hidden from this caller, with the `404` an undeclared relation gets, so it
     * looks as absent there as it does from the rendered resource. A `hidden($when)`
     * predicate needs the parent, so a host calls this after loading the parent and
     * before reading the related data. Covers an unconditionally hidden relation
     * too. A target with no relationship, a type this server does not resolve to a
     * resource, or a relation it does not declare is left alone.
     *
     * @throws \haddowg\JsonApi\Exception\RelationshipNotExists
     */
    public function refuseHiddenRelationRead(
        \haddowg\JsonApi\Operation\Target $target,
        mixed $parent,
        \haddowg\JsonApi\Request\JsonApiRequestInterface $request,
    ): void {
        if ($target->relationship === null || !$this->resources->hasSerializerFor($target->type)) {
            return;
        }

        $serializer = $this->resources->serializerFor($target->type);
        if (!$serializer instanceof AbstractResource) {
            return;
        }

        if ($serializer->relationNamedIncludingHidden($target->relationship)?->isHiddenFor($request, $parent) === true) {
            throw new \haddowg\JsonApi\Exception\RelationshipNotExists($target->relationship);
        }
    }

    /**
     * Refuses a read of a write-only relation's related or relationship endpoint
     * with the `404` an undeclared relation gets. The relation stays writable, so
     * its relationship endpoint still takes `PATCH`/`POST`/`DELETE`.
     *
     * @throws \haddowg\JsonApi\Exception\RelationshipNotExists
     */
    private function refuseWriteOnlyRelationRead(
        \haddowg\JsonApi\Request\JsonApiRequestInterface $request,
        \haddowg\JsonApi\Operation\Target $target,
    ): void {
        if ($target->relationship === null || !$this->resources->hasSerializerFor($target->type)) {
            return;
        }

        $serializer = $this->resources->serializerFor($target->type);
        if (!$serializer instanceof AbstractResource) {
            return;
        }

        if ($serializer->relationNamed($target->relationship)?->isWriteOnlyFor($request) === true) {
            throw new \haddowg\JsonApi\Exception\RelationshipNotExists($target->relationship);
        }
    }

    /**
     * Validates `?include` against the primary type's relation tree before any
     * data exists, so an empty collection rejects an unknown path exactly as a
     * populated one does. The primary type is the target's own type, the parent on
     * a relationship endpoint, or for a related endpoint the relation's related
     * type(s). Runs whether or not
     * strict mode is on, because an unknown include path was never tolerated.
     *
     * Order matches the render-time checks it front-runs: the root's allowed
     * include paths, then the maximum include depth, then unknown and
     * non-includable segments level by level. A target this server cannot
     * resolve to a resource is left to the handler (and the render-time check).
     *
     * @throws \haddowg\JsonApi\Exception\InclusionUnrecognized
     * @throws \haddowg\JsonApi\Exception\InclusionNotAllowed
     * @throws \haddowg\JsonApi\Exception\InclusionDepthExceeded
     */
    private function validateIncludePaths(
        \haddowg\JsonApi\Request\JsonApiRequestInterface $request,
        \haddowg\JsonApi\Operation\Target $target,
        bool $related,
    ): void {
        $paths = $request->getIncludePaths();
        if ($paths === [] || !$this->resources->hasSerializerFor($target->type)) {
            return;
        }

        $serializer = $this->resources->serializerFor($target->type);

        if ($related) {
            if (!$serializer instanceof AbstractResource || $target->relationship === null) {
                return;
            }

            $relation = $serializer->relationNamed($target->relationship);
            if ($relation === null) {
                return;
            }

            $rootTypes = $relation->relatedTypes();
            // A polymorphic related endpoint renders through a PolymorphicSerializer,
            // which has no root whitelist or depth override of its own.
            $primary = \count($rootTypes) === 1 && $this->resources->hasSerializerFor($rootTypes[0])
                ? $this->resources->serializerFor($rootTypes[0])
                : null;
        } else {
            $rootTypes = [$target->type];
            $primary = $serializer;
        }

        \haddowg\JsonApi\Transformer\IncludePathGuard::rootSafeguards($paths, $primary, $this->maxIncludeDepth);
        \haddowg\JsonApi\Transformer\IncludePathGuard::validateTree($request, $rootTypes, $this->resources);
    }

    /**
     * Validates `?include` on a relationship endpoint before the parent loads. The
     * paths start at the parent type, as in the spec's
     * `/articles/1/relationships/comments?include=comments.author`, so the parent's
     * own safeguards apply and a path failing on any branch is rejected, not only
     * one under the requested relationship.
     *
     * A relation the parent does not declare is left to the handler's `404`. A
     * mutation of a relation that is write-only for this request answers `204` with
     * no document, so, like a delete, it ignores `include`.
     *
     * @throws \haddowg\JsonApi\Exception\InclusionUnrecognized
     * @throws \haddowg\JsonApi\Exception\InclusionNotAllowed
     * @throws \haddowg\JsonApi\Exception\InclusionDepthExceeded
     */
    private function validateRelationshipIncludePaths(
        \haddowg\JsonApi\Request\JsonApiRequestInterface $request,
        \haddowg\JsonApi\Operation\Target $target,
        bool $mutation,
    ): void {
        if ($request->getIncludePaths() === [] || $target->relationship === null || !$this->resources->hasSerializerFor($target->type)) {
            return;
        }

        $serializer = $this->resources->serializerFor($target->type);
        if ($serializer instanceof AbstractResource) {
            $relation = $serializer->relationNamed($target->relationship);
            if ($relation === null || ($mutation && $relation->isWriteOnlyFor($request))) {
                return;
            }
        }

        $this->validateIncludePaths($request, $target, false);
    }

    /**
     * Validates a JSON:API request's query parameters against this server's
     * recognized set, when strict mode is on. The recognized set is assembled per
     * the resolved primary resource's vocabulary: the reserved JSON:API families,
     * the host-registered custom params, and the reserved keywords of every
     * registered profile this request negotiated (including the Countable
     * profile's `withCount`). An unrecognized family
     * base name throws {@see \haddowg\JsonApi\Exception\QueryParamUnrecognized}
     * (`400`). Shared by the programmatic {@see dispatch()} path and the PSR-15
     * {@see handle()} path (via the adapter hook).
     *
     * @throws \haddowg\JsonApi\Exception\QueryParamUnrecognized
     * @throws \haddowg\JsonApi\Exception\FieldsetMemberUnrecognized
     */
    private function validateStrictQueryParametersOf(
        \haddowg\JsonApi\Request\JsonApiRequestInterface $request,
    ): void {
        if ($this->strictQueryParameters === false) {
            return;
        }

        $validator = new \haddowg\JsonApi\Negotiation\StrictQueryParameterValidator(
            $this->recognizedCustomQueryParameters($request),
        );
        $validator->validate($request);

        $this->validateStrictFieldsetMembers($request);
    }

    /**
     * Rejects an unrecognized `fields[type]` sparse-fieldset MEMBER under the same
     * strict gate as the family validation above. For each type named in the
     * request's `fields[...]` map that the registry can resolve to a serializer
     * declaring its field namespace ({@see \haddowg\JsonApi\Serializer\DeclaresFieldNamesInterface}),
     * every requested member must be a declared field name; the first type with an
     * unrecognized member throws {@see \haddowg\JsonApi\Exception\FieldsetMemberUnrecognized}
     * (`400`).
     *
     * The known-member set is the resource's FULL declared namespace
     * (request-independent) — attributes and relationships, including hidden /
     * write-only / conditionally-hidden / non-sparse fields and `id` — so a member
     * is unknown only when it names no declared field at all (a hidden field name
     * and a bogus one are indistinguishable, no info leak).
     *
     * Two cases are deliberately TOLERATED (skipped): a `fields[type]` for an
     * unregistered / unresolvable type (out of scope — only members of KNOWN types
     * are validated), and a type whose serializer does NOT declare its field names
     * (a standalone bare serializer with no field inventory). The check runs from
     * the registry pre-render, independent of the transformed result, so a
     * `fields[type]` for an INCLUDED type — or any requested type even when the
     * primary result is empty — is still validated.
     *
     * @throws \haddowg\JsonApi\Exception\FieldsetMemberUnrecognized
     */
    private function validateStrictFieldsetMembers(
        \haddowg\JsonApi\Request\JsonApiRequestInterface $request,
    ): void {
        foreach ($request->requestedFieldsetTypes() as $type) {
            if (!$this->resources->hasSerializerFor($type)) {
                continue;
            }

            $serializer = $this->resources->serializerFor($type);
            if (!$serializer instanceof \haddowg\JsonApi\Serializer\DeclaresFieldNamesInterface) {
                continue;
            }

            $declared = \array_flip($serializer->declaredFieldNames());
            $unrecognized = [];
            foreach ($request->getIncludedFields($type) as $member) {
                // The empty-string sentinel means "render no fields of this type"
                // (a valid `?fields[type]=` request, also produced by a leading/
                // trailing/double comma) — it is not an unknown member. See
                // {@see JsonApiRequest::isIncludedField()}, which guards it likewise.
                if ($member === '') {
                    continue;
                }

                if (!isset($declared[$member]) && !\haddowg\JsonApi\Resource\NestedFieldsets::recognizes($serializer, $member, $request, $this, $type)) {
                    $unrecognized[] = $member;
                }
            }

            if ($unrecognized !== []) {
                throw new \haddowg\JsonApi\Exception\FieldsetMemberUnrecognized($type, $unrecognized);
            }
        }
    }

    /**
     * Assembles the implementation-specific query-parameter family base names this
     * server recognizes for the given request: the host-registered
     * {@see withCustomQueryParameter()} names, and the reserved keywords of every
     * registered profile the client negotiated (so a profile's families — the
     * Relationship Queries `relatedQuery`/`rQ` and the Countable
     * `withCount` — are recognized only when its URI is requested, mirroring the gate
     * the profile's own parsers use).
     *
     * @return list<string>
     */
    private function recognizedCustomQueryParameters(
        \haddowg\JsonApi\Request\JsonApiRequestInterface $request,
    ): array {
        $families = [...$this->customQueryParameters];

        foreach ($this->profiles->all() as $profile) {
            if ($request->isProfileRequested($profile->uri())) {
                foreach ($profile->keywords() as $keyword) {
                    $families[] = $keyword;
                }
            }
        }

        return $families;
    }

    /**
     * Fires every registered `serving` handler once, in registration order,
     * before the operation handler runs. The JSON:API request is resolved from
     * the operation's {@see \haddowg\JsonApi\Operation\OperationContext}; a
     * programmatic dispatch with no HTTP message (or a non-JSON:API request) has
     * nothing to gate, so firing is skipped. A handler throwing a
     * {@see \haddowg\JsonApi\Exception\JsonApiExceptionInterface} propagates out
     * of {@see dispatch()} unchanged, so the operation handler never runs.
     */
    private function fireServing(\haddowg\JsonApi\Operation\JsonApiOperationInterface $operation): void
    {
        if ($this->serving === []) {
            return;
        }

        $request = $operation->context()->httpRequest();
        if (!$request instanceof \haddowg\JsonApi\Request\JsonApiRequestInterface) {
            return;
        }

        foreach ($this->serving as $serving) {
            $serving($request);
        }
    }

    /**
     * Normalises a PSR-11 container or a `callable(class-string): object` to one
     * `\Closure(class-string): object`.
     *
     * @param \Psr\Container\ContainerInterface|callable(class-string): object $resolver
     *
     * @return \Closure(class-string): object
     */
    private static function normalise(\Psr\Container\ContainerInterface|callable $resolver): \Closure
    {
        if ($resolver instanceof \Psr\Container\ContainerInterface) {
            return static function (string $class) use ($resolver): object {
                $instance = $resolver->get($class);

                if (!\is_object($instance)) {
                    throw new \LogicException(\sprintf(
                        'The container returned %s for "%s"; a JSON:API resolver must return an object.',
                        \get_debug_type($instance),
                        $class,
                    ));
                }

                return $instance;
            };
        }

        return \Closure::fromCallable($resolver);
    }

    private function innerHandler(): RequestHandlerInterface
    {
        $handler = $this->handler;
        if ($handler === null) {
            throw new \LogicException('No inner handler configured; call withHandler().');
        }

        if ($handler instanceof \haddowg\JsonApi\Operation\OperationHandlerInterface) {
            $enforcer = $this->scopeEnforcer;
            $resources = $this->resources;

            return new Psr7ToOperationHandlerAdapter(
                $handler,
                $this,
                strictQueryParameters: $this->validateQueryParametersOfRequest(...),
                operationGate: $enforcer === null
                    ? null
                    : static fn(\haddowg\JsonApi\Operation\JsonApiOperationInterface $operation) => $enforcer->enforce($operation, $resources),
            );
        }

        return $handler;
    }
}
