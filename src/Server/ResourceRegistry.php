<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Server;

use haddowg\JsonApi\Exception\NoResourceRegistered;
use haddowg\JsonApi\Hydrator\HydratorInterface;
use haddowg\JsonApi\Hydrator\HydratorResolverInterface;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Internal\InverseBinding;
use haddowg\JsonApi\Resource\ProvidesOutputTimezoneInterface;
use haddowg\JsonApi\Resource\SerializerResolverAwareInterface;
use haddowg\JsonApi\Resource\SerializerResolverInterface;
use haddowg\JsonApi\Serializer\SerializerInterface;

/**
 * The per-server registry mapping a JSON:API resource type to its
 * {@see AbstractResource} (the Resource class, default serializer + hydrator) and
 * any optional serializer / hydrator overrides. Lookups resolve an override first
 * and fall back to the Resource class.
 *
 * The registry is itself the {@see SerializerResolverInterface} relationships use:
 * when it hands out an {@see AbstractResource} serializer it injects itself, so a
 * relationship can serialize related resources of any registered type.
 *
 * Registration takes class-strings and the resource's `static $type` keys the
 * entry — read **without** instantiating the class. Instances are built **lazily**
 * on first lookup, through an optional injected resolver (a `callable(class-string):
 * object` or a PSR-11 container, normalised to a `\Closure`); with no resolver the
 * registry falls back to plain `new $class()`. Registering two resources with the
 * same type is a configuration error.
 *
 * @internal package-internal registry; consumers register via the fluent
 *           {@see Server::register()} / {@see Server::registerSerializerHydrator()}
 *           and resolve a type via {@see Server::resourceFor()},
 *           {@see Server::serializerFor()} and {@see Server::hydratorFor()}
 */
final class ResourceRegistry implements SerializerResolverInterface, HydratorResolverInterface, ProvidesOutputTimezoneInterface, \haddowg\JsonApi\Resource\ProvidesRelationAuthorizerInterface, \haddowg\JsonApi\Resource\ProvidesStorageCastInterface, \haddowg\JsonApi\Resource\RejectsReadOnlyAttributesInterface, \haddowg\JsonApi\Resource\RejectsReadOnlyRelationshipsInterface, \haddowg\JsonApi\Resource\DeclaresRelatedOnlyTypesInterface, \haddowg\JsonApi\Resource\DeclaresFetchOneTypesInterface, \haddowg\JsonApi\Resource\DeclaresSingletonTypesInterface, \haddowg\JsonApi\Resource\ProvidesResourcesInterface, \haddowg\JsonApi\Resource\BindsInverseRelationsInterface
{
    /**
     * @var array<string, Entry>
     */
    private array $entries = [];

    /**
     * @var array<string, AbstractResource>
     */
    private array $resourceInstances = [];

    /**
     * @var array<string, SerializerInterface>
     */
    private array $serializerInstances = [];

    /**
     * @var array<string, HydratorInterface>
     */
    private array $hydratorInstances = [];

    /**
     * The injected factory used to build registered classes lazily, or null to
     * fall back to plain `new $class()`. Always a `\Closure(class-string): object`
     * (a PSR-11 container is normalised to one by the caller).
     *
     * @var (\Closure(class-string): object)|null
     */
    private ?\Closure $resolver = null;

    /**
     * The storage-aware predicate that answers whether a relation's linkage is
     * already loaded, or null when none is injected (standalone core treats
     * every relation as loaded). Threaded down from the {@see Server}, the same
     * way the lazy {@see $resolver} is.
     */
    private ?\haddowg\JsonApi\Serializer\RelationshipLoadStateInterface $relationshipLoadState = null;

    /**
     * The storage-aware resolver that supplies a countable relation's cardinality
     * (`meta.total`), or null when none is injected (standalone core emits no
     * count). Threaded down from the {@see Server}, the same way the lazy
     * {@see $resolver} is.
     */
    private ?\haddowg\JsonApi\Serializer\RelationshipCountInterface $relationshipCount = null;

    /**
     * The storage-aware resolver that supplies a rendered to-many relation's
     * first-page pagination state (the relationship-object pagination links), or
     * null when none is injected (standalone core emits no such links). Threaded down from the {@see Server}, the same way the
     * lazy {@see $resolver} is.
     */
    private ?\haddowg\JsonApi\Serializer\RelationshipPaginationInterface $relationshipPagination = null;

    /**
     * The storage-aware resolver that supplies a rendered to-many relation's linkage
     * `data` out-of-band (the windowed page) so core renders it without the host
     * writing it back onto the parent's shared backing property, or null when none is
     * injected (standalone core reads linkage off the model). Threaded down from the
     * {@see Server}, the same way the lazy {@see $resolver} is.
     */
    private ?\haddowg\JsonApi\Serializer\RelationshipLinkageInterface $relationshipLinkage = null;

    /**
     * The out-of-band contributor that supplies extra `links` members merged onto a
     * rendered resource object (alongside the author's `getLinks()`, author keys
     * winning), or null when none is injected (standalone core: a resource's links
     * are exactly what its serializer produces). Threaded down from the
     * {@see Server}, the same way the lazy {@see $resolver} is.
     */
    private ?\haddowg\JsonApi\Serializer\ResourceLinkContributorInterface $resourceLinkContributor = null;

    /**
     * The server's default output zone for `DateTime` attributes, or null for none.
     * Threaded down from the {@see Server} so the resources it serves can read it
     * off their injected resolver.
     */
    private ?string $outputTimezone = null;

    /**
     * The host's relation authorizer, or null for none. Threaded down from the
     * {@see Server} so relations and resources can read it off their resolver.
     */
    private ?\haddowg\JsonApi\Resource\RelationAuthorizerInterface $relationAuthorizer = null;

    /**
     * The host's storage cast, or null for none. Threaded down from the
     * {@see Server} like the relation authorizer.
     */
    private ?\haddowg\JsonApi\Resource\StorageCastInterface $storageCast = null;

    /**
     * Whether a read-only attribute in a write body is rejected rather than ignored.
     * Threaded down from the {@see Server} like the relation authorizer.
     */
    private bool $rejectsReadOnlyAttributes = false;

    /**
     * Whether a read-only relationship in a create or update body is rejected rather than
     * ignored. Threaded down from the {@see Server} like the relation authorizer.
     */
    private bool $rejectsReadOnlyRelationships = false;

    /**
     * The related-only types, keyed by type. Threaded down from the {@see Server} like
     * the relation authorizer.
     *
     * @var array<string, true>
     */
    private array $relatedOnlyTypes = [];

    /**
     * The types that serve no fetch-one route, keyed by type. Threaded down from the
     * {@see Server} like the related-only types.
     *
     * @var array<string, true>
     */
    private array $typesWithoutFetchOne = [];

    /**
     * Reads the relations a host declares for a type outside a Resource, or null for none.
     * Threaded down from the {@see Server} like the relation authorizer.
     *
     * @var (\Closure(string): (iterable<\haddowg\JsonApi\Resource\Field\RelationInterface>|null))|null
     */
    private ?\Closure $standaloneRelations = null;

    /**
     * Each standalone inverse relation's bound copies, keyed by the type it was bound for.
     *
     * @var \WeakMap<\haddowg\JsonApi\Resource\Field\RelationInterface, array<string, \haddowg\JsonApi\Resource\Field\RelationInterface>>|null
     */
    private ?\WeakMap $boundRelations = null;

    public function __clone()
    {
        $this->boundRelations = null;
    }

    /**
     * Sets (or clears) the lazy instantiation factory. Resolved instances are
     * cached, so changing the resolver after a type has been looked up does not
     * re-resolve that type.
     *
     * @param (\Closure(class-string): object)|null $resolver
     */
    public function setResolver(?\Closure $resolver): void
    {
        $this->resolver = $resolver;
    }

    public function setOutputTimezone(?string $outputTimezone): void
    {
        $this->outputTimezone = $outputTimezone;
    }

    public function outputTimezone(): ?string
    {
        return $this->outputTimezone;
    }

    public function setRelationAuthorizer(?\haddowg\JsonApi\Resource\RelationAuthorizerInterface $relationAuthorizer): void
    {
        $this->relationAuthorizer = $relationAuthorizer;
    }

    public function relationAuthorizer(): ?\haddowg\JsonApi\Resource\RelationAuthorizerInterface
    {
        return $this->relationAuthorizer;
    }

    /**
     * @param (\Closure(string): (iterable<\haddowg\JsonApi\Resource\Field\RelationInterface>|null))|null $relations
     */
    public function setStandaloneRelations(?\Closure $relations): void
    {
        $this->standaloneRelations = $relations;
        $this->boundRelations = null;
    }

    public function standaloneRelations(string $type): array
    {
        $relations = $this->standaloneRelations !== null ? ($this->standaloneRelations)($type) : null;

        return $relations === null ? [] : \iterator_to_array($relations, false);
    }

    public function bindRelations(string $type, iterable $relations): array
    {
        $bound = [];
        foreach ($relations as $relation) {
            if ($relation instanceof \haddowg\JsonApi\Resource\Field\BelongsToMany && InverseBinding::needed($relation)) {
                $this->boundRelations ??= new \WeakMap();
                $copies = $this->boundRelations[$relation] ?? [];
                $copy = $copies[$type] ?? InverseBinding::bind($relation, $type, $this, InverseBinding::encoderIn(InverseBinding::resource($type, $this)?->unboundFields() ?? []));
                if ($copy !== $relation) {
                    $this->boundRelations[$relation] = [...$copies, $type => $copy];
                }
                $relation = $copy;
            }
            $bound[] = $relation;
        }

        return $bound;
    }

    public function setStorageCast(?\haddowg\JsonApi\Resource\StorageCastInterface $storageCast): void
    {
        $this->storageCast = $storageCast;
    }

    public function storageCast(): ?\haddowg\JsonApi\Resource\StorageCastInterface
    {
        return $this->storageCast;
    }

    public function setRejectsReadOnlyAttributes(bool $reject): void
    {
        $this->rejectsReadOnlyAttributes = $reject;
    }

    public function rejectsReadOnlyAttributes(): bool
    {
        return $this->rejectsReadOnlyAttributes;
    }

    public function setRejectsReadOnlyRelationships(bool $reject): void
    {
        $this->rejectsReadOnlyRelationships = $reject;
    }

    public function rejectsReadOnlyRelationships(): bool
    {
        return $this->rejectsReadOnlyRelationships;
    }

    /**
     * @param list<string> $types
     */
    public function setRelatedOnlyTypes(array $types): void
    {
        $this->relatedOnlyTypes = \array_fill_keys($types, true);
    }

    public function isRelatedOnly(string $type): bool
    {
        return isset($this->relatedOnlyTypes[$type]);
    }

    /**
     * @param list<string> $types
     */
    public function setTypesWithoutFetchOne(array $types): void
    {
        $this->typesWithoutFetchOne = \array_fill_keys($types, true);
    }

    public function servesFetchOne(string $type): bool
    {
        return !isset($this->typesWithoutFetchOne[$type]);
    }

    /**
     * Sets (or clears) the relationship load-state predicate consulted for a lazy
     * relation ({@see \haddowg\JsonApi\Resource\Field\RelationInterface::emitsDataOnlyWhenLoaded()}).
     */
    public function setRelationshipLoadState(?\haddowg\JsonApi\Serializer\RelationshipLoadStateInterface $relationshipLoadState): void
    {
        $this->relationshipLoadState = $relationshipLoadState;
    }

    public function relationshipLoadState(): ?\haddowg\JsonApi\Serializer\RelationshipLoadStateInterface
    {
        return $this->relationshipLoadState;
    }

    /**
     * Sets (or clears) the relationship-count resolver consulted for a relation
     * that is {@see \haddowg\JsonApi\Resource\Field\RelationInterface::isCountable()}
     * and named in the request's `?withCount`.
     */
    public function setRelationshipCount(?\haddowg\JsonApi\Serializer\RelationshipCountInterface $relationshipCount): void
    {
        $this->relationshipCount = $relationshipCount;
    }

    public function relationshipCount(): ?\haddowg\JsonApi\Serializer\RelationshipCountInterface
    {
        return $this->relationshipCount;
    }

    /**
     * Sets (or clears) the relationship-pagination resolver consulted for a
     * to-many relation when the Relationship Queries profile is negotiated.
     */
    public function setRelationshipPagination(?\haddowg\JsonApi\Serializer\RelationshipPaginationInterface $relationshipPagination): void
    {
        $this->relationshipPagination = $relationshipPagination;
    }

    public function relationshipPagination(): ?\haddowg\JsonApi\Serializer\RelationshipPaginationInterface
    {
        return $this->relationshipPagination;
    }

    /**
     * Sets (or clears) the relationship-linkage resolver consulted for a rendered
     * to-many relation to supply its linkage `data` out-of-band (the windowed page).
     */
    public function setRelationshipLinkage(?\haddowg\JsonApi\Serializer\RelationshipLinkageInterface $relationshipLinkage): void
    {
        $this->relationshipLinkage = $relationshipLinkage;
    }

    public function relationshipLinkage(): ?\haddowg\JsonApi\Serializer\RelationshipLinkageInterface
    {
        return $this->relationshipLinkage;
    }

    /**
     * Sets (or clears) the resource-link contributor consulted for a rendered
     * resource object to supply extra `links` members out-of-band (author keys win).
     */
    public function setResourceLinkContributor(?\haddowg\JsonApi\Serializer\ResourceLinkContributorInterface $resourceLinkContributor): void
    {
        $this->resourceLinkContributor = $resourceLinkContributor;
    }

    public function resourceLinkContributor(): ?\haddowg\JsonApi\Serializer\ResourceLinkContributorInterface
    {
        return $this->resourceLinkContributor;
    }

    /**
     * Registers a Resource class for its declared `static $type`, with optional
     * serializer / hydrator overrides. The type is read statically from
     * `$resource::$type` — the class is **not** instantiated here.
     *
     * @param class-string<AbstractResource>         $resource
     * @param class-string<SerializerInterface>|null $serializer
     * @param class-string<HydratorInterface>|null   $hydrator
     *
     * @throws \LogicException when the resource's type is empty or already registered
     */
    public function register(string $resource, ?string $serializer = null, ?string $hydrator = null): void
    {
        $type = $resource::$type;

        if ($type === '') {
            throw new \LogicException(\sprintf('Resource "%s" must declare a non-empty $type.', $resource));
        }

        $this->guardUnregistered($type);
        self::guardSingletonResolves($resource);

        $this->entries[$type] = new Entry($resource, $serializer, $hydrator, $type);
    }

    /**
     * Registers a bare serializer + hydrator pair under an explicit `$type`, with
     * no Resource class. At least one of the two must be supplied. A bare pair has
     * no Resource fallback: a missing concern (or any `resourceFor()` lookup)
     * throws {@see NoResourceRegistered}.
     *
     * @param class-string<SerializerInterface>|null $serializer
     * @param class-string<HydratorInterface>|null   $hydrator
     *
     * @throws \LogicException when `$type` is empty, already registered, or neither class is given
     */
    public function registerSerializerHydrator(string $type, ?string $serializer = null, ?string $hydrator = null): void
    {
        if ($type === '') {
            throw new \LogicException('A bare serializer/hydrator pair must be registered under a non-empty $type.');
        }

        if ($serializer === null && $hydrator === null) {
            throw new \LogicException(\sprintf('A bare pair for type "%s" must supply a serializer, a hydrator, or both.', $type));
        }

        $this->guardUnregistered($type);

        $this->entries[$type] = new Entry(null, $serializer, $hydrator, $type);
    }

    /**
     * Whether `$type` is a singleton: its Resource class declares itself one, or, with no
     * Resource class or one that doesn't, its serializer class does. Read from the classes,
     * so nothing is built.
     */
    public function isSingleton(string $type): bool
    {
        return $this->singletonClass($type) !== null;
    }

    /**
     * The caller's id for the singleton `$type`, resolved by the class that declares it a
     * singleton, or `null` when the type isn't one or the caller has none.
     */
    public function resolveSingletonId(string $type, \haddowg\JsonApi\Resource\SingletonContext $context): ?string
    {
        $class = $this->singletonClass($type);
        if ($class === null) {
            return null;
        }

        $entry = $this->entries[$type];
        $resolver = $entry->resource === $class ? $this->resourceFor($type) : $this->serializerFor($type);

        return $resolver instanceof \haddowg\JsonApi\Resource\SingletonResourceInterface ? $resolver->resolveSingletonId($context) : null;
    }

    public function has(string $type): bool
    {
        return isset($this->entries[$type]);
    }

    /**
     * Whether `$type` has a Resource class (vs a bare serializer/hydrator pair).
     * The presence-check mirror of {@see resourceFor()}, so a caller can branch on
     * a standalone-registered type without catching {@see NoResourceRegistered}.
     */
    public function hasResourceFor(string $type): bool
    {
        $entry = $this->entries[$type] ?? null;

        return $entry !== null && $entry->resource !== null;
    }

    public function hasSerializerFor(string $type): bool
    {
        $entry = $this->entries[$type] ?? null;

        return $entry !== null && ($entry->resource !== null || $entry->serializer !== null);
    }

    /**
     * The Resource class for `$type`, built lazily and cached. A bare pair has no
     * Resource class, so this throws {@see NoResourceRegistered}.
     *
     * @throws NoResourceRegistered
     */
    public function resourceFor(string $type): AbstractResource
    {
        $entry = $this->entries[$type] ?? throw new NoResourceRegistered($type);

        if ($entry->resource === null) {
            throw new NoResourceRegistered($type);
        }

        return $this->resourceInstances[$type] ??= $this->makeResource($entry->resource);
    }

    /**
     * The serializer for `$type`: the registered override, else the Resource class.
     * For a bare pair, only the explicit serializer applies — there is no Resource
     * fallback.
     *
     * @throws NoResourceRegistered
     */
    public function serializerFor(string $type): SerializerInterface
    {
        $entry = $this->entries[$type] ?? throw new NoResourceRegistered($type);

        if ($entry->serializer !== null) {
            return $this->serializerInstances[$type] ??= $this->makeSerializer($entry->serializer);
        }

        if ($entry->resource === null) {
            throw new NoResourceRegistered($type);
        }

        return $this->resourceFor($type);
    }

    /**
     * The hydrator for `$type`: the registered override, else the Resource class.
     * For a bare pair, only the explicit hydrator applies — there is no Resource
     * fallback.
     *
     * @throws NoResourceRegistered
     */
    public function hydratorFor(string $type): HydratorInterface
    {
        $entry = $this->entries[$type] ?? throw new NoResourceRegistered($type);

        if ($entry->hydrator !== null) {
            return $this->hydratorInstances[$type] ??= $this->makeHydrator($entry->hydrator);
        }

        if ($entry->resource === null) {
            throw new NoResourceRegistered($type);
        }

        return $this->resourceFor($type);
    }

    public function hasHydratorFor(string $type): bool
    {
        $entry = $this->entries[$type] ?? null;

        return $entry !== null && ($entry->resource !== null || $entry->hydrator !== null);
    }

    /**
     * The registered resource types.
     *
     * @return list<string>
     */
    public function types(): array
    {
        return \array_keys($this->entries);
    }

    /**
     * The class that declares `$type` a singleton, or `null` when none does.
     *
     * @return class-string|null
     */
    private function singletonClass(string $type): ?string
    {
        $entry = $this->entries[$type] ?? null;
        if ($entry === null) {
            return null;
        }

        foreach ([$entry->resource, $entry->serializer] as $class) {
            if ($class !== null && \is_a($class, \haddowg\JsonApi\Resource\SingletonResourceInterface::class, true) && $class::isSingleton()) {
                return $class;
            }
        }

        return null;
    }

    /**
     * Refuses a singleton Resource class that doesn't say how to resolve the caller's id,
     * which would answer every request with a `404`.
     *
     * @param class-string<AbstractResource> $resource
     *
     * @throws \LogicException
     */
    private static function guardSingletonResolves(string $resource): void
    {
        if (!$resource::isSingleton()) {
            return;
        }

        if ((new \ReflectionMethod($resource, 'resolveSingletonId'))->getDeclaringClass()->getName() === AbstractResource::class) {
            throw new \LogicException(\sprintf(
                'Resource "%s" is a singleton, so it must override resolveSingletonId() to name the caller\'s resource.',
                $resource,
            ));
        }
    }

    /**
     * @throws \LogicException when `$type` is already registered
     */
    private function guardUnregistered(string $type): void
    {
        if (isset($this->entries[$type])) {
            throw new \LogicException(\sprintf('A resource is already registered for type "%s".', $type));
        }
    }

    /**
     * Builds a registered class through the injected resolver, or plain `new` when
     * none is injected.
     *
     * @param class-string $class
     */
    private function instantiate(string $class): object
    {
        return $this->resolver !== null ? ($this->resolver)($class) : new $class();
    }

    /**
     * Injects this registry (it is the {@see SerializerResolverInterface}) into a
     * resolved instance that opts in via {@see SerializerResolverAwareInterface},
     * so it can render relationships. An instance that does not implement the
     * interface is left untouched.
     *
     * @template T of object
     *
     * @param T $instance
     *
     * @return T
     */
    private function injectResolver(object $instance): object
    {
        if ($instance instanceof SerializerResolverAwareInterface) {
            $instance->setSerializerResolver($this);
        }

        return $instance;
    }

    /**
     * @param class-string<AbstractResource> $class
     */
    private function makeResource(string $class): AbstractResource
    {
        $instance = $this->instantiate($class);

        if (!$instance instanceof AbstractResource) {
            throw new \LogicException(\sprintf(
                'The resolver returned %s for "%s", which is not a %s.',
                \get_debug_type($instance),
                $class,
                AbstractResource::class,
            ));
        }

        return $this->injectResolver($instance);
    }

    /**
     * @param class-string<SerializerInterface> $class
     */
    private function makeSerializer(string $class): SerializerInterface
    {
        $instance = $this->instantiate($class);

        if (!$instance instanceof SerializerInterface) {
            throw new \LogicException(\sprintf(
                'The resolver returned %s for "%s", which is not a %s.',
                \get_debug_type($instance),
                $class,
                SerializerInterface::class,
            ));
        }

        return $this->injectResolver($instance);
    }

    /**
     * @param class-string<HydratorInterface> $class
     */
    private function makeHydrator(string $class): HydratorInterface
    {
        $instance = $this->instantiate($class);

        if (!$instance instanceof HydratorInterface) {
            throw new \LogicException(\sprintf(
                'The resolver returned %s for "%s", which is not a %s.',
                \get_debug_type($instance),
                $class,
                HydratorInterface::class,
            ));
        }

        return $instance;
    }
}
