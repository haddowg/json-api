<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Resource\Field;

use haddowg\JsonApi\Exception\MembershipChangeProhibited;
use haddowg\JsonApi\Hydrator\Relationship\ToManyRelationship as InputToMany;
use haddowg\JsonApi\Hydrator\Relationship\ToOneRelationship as InputToOne;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\Constraint\RelationshipType;
use haddowg\JsonApi\Resource\Field\Internal\IdentifiedLinkage;
use haddowg\JsonApi\Resource\Field\Internal\StoredPair;
use haddowg\JsonApi\Resource\Field\Internal\ToOneTarget;
use haddowg\JsonApi\Resource\SerializerResolverInterface;
use haddowg\JsonApi\Schema\Relationship\AbstractRelationship;
use haddowg\JsonApi\Schema\Relationship\IdentifiedMember;
use haddowg\JsonApi\Schema\Relationship\ToManyRelationship as OutputToMany;
use haddowg\JsonApi\Schema\Relationship\ToOneRelationship as OutputToOne;
use haddowg\JsonApi\Serializer\SerializerInterface;

/**
 * The readonly base for a built {@see RelationInterface} value object — the
 * relation parallel of {@see AbstractFieldValue}. It holds the immutable
 * {@see RelationState} snapshot an {@see AbstractRelationBuilder} produced (beside
 * the inherited {@see FieldState}) and implements the whole relationship
 * consumption surface off it: the type / cardinality / link / linkage accessors,
 * the replace / add / remove / include gates, security, pagination, the
 * relation-scoped filters / sorts, and the serialize/hydrate routing relationships
 * use.
 *
 * The attribute serialize/hydrate paths are not used for relations — the schema
 * routes through {@see buildRelationship()} / {@see hydrateRelationship()} — so the
 * inherited {@see serialize()} returns the related value extraction and
 * {@see hydrate()} is a no-op (relationship hydration runs via the request's parsed
 * linkage, not a raw attribute value). Concrete value objects are `final readonly`
 * (or non-final where a sibling extends them) and implement {@see buildRelationship()}
 * and {@see isToMany()}; the fluent authoring surface lives on the mirror
 * {@see AbstractRelationBuilder}.
 */
abstract readonly class AbstractRelationValue extends AbstractFieldValue implements RelationInterface, ExemplifiedRelationInterface, DefaultSortedRelationInterface, DropsFilterDefaultsInterface, PositionedRelationInterface, GuardsMembershipInterface, ConditionalRelationInterface, GuardedRelationInterface, ForeignKeyedRelationInterface, HookedRelationInterface, WriteDescribedRelationInterface
{
    public function __construct(
        FieldState $state,
        protected RelationState $relationState,
    ) {
        parent::__construct($state);
    }

    public function relatedTypes(): array
    {
        return $this->relationState->relatedTypes;
    }

    public function includesLinks(): bool
    {
        return $this->relationState->includesLinks;
    }

    /**
     * Whether this relation emits its linkage `data` (its resource identifier(s),
     * distinct from the `self`/`related` links) only when the related value is
     * already loaded — the per-type default ({@see RelationState::$dataOnlyWhenLoaded}),
     * which {@see AbstractRelationBuilder::withData()} overrides to eager. Read by
     * the load-state seam.
     */
    public function emitsDataOnlyWhenLoaded(): bool
    {
        return $this->relationState->dataOnlyWhenLoaded;
    }

    public function readValue(mixed $model, JsonApiRequestInterface $request): mixed
    {
        return $this->relatedValue($model, $request, $this->state->name);
    }

    public function resolveSerializer(mixed $related, SerializerResolverInterface $resolver): ?SerializerInterface
    {
        $monomorphic = \count($this->relationState->relatedTypes) === 1;

        foreach ($this->relationState->relatedTypes as $type) {
            if (!$resolver->hasSerializerFor($type)) {
                continue;
            }

            $serializer = $resolver->serializerFor($type);
            if ($related === null || $monomorphic || $serializer->getType($related) === $type) {
                return $serializer;
            }
        }

        return null;
    }

    /**
     * A `fillUsing()` hook on a to-many receives `['mode' => Mode::Replace]`, since a
     * whole-resource write replaces the members, as the relationship endpoint's replace
     * does; a to-one's receives `[]`.
     */
    public function hydrateRelationship(mixed $model, object $relationship): mixed
    {
        if ($this->state->fillUsing !== null) {
            $result = ($this->state->fillUsing)($model, $relationship, $relationship instanceof InputToMany ? ['mode' => Mode::Replace] : [], $this->state->name);

            return $result ?? $model;
        }

        return $this->applyRelationship($model, $relationship);
    }

    public function allowsReplace(): bool
    {
        return $this->relationState->allowsReplace && !$this->isReadOnly(false);
    }

    public function allowsReplaceFor(JsonApiRequestInterface $request, mixed $model): bool
    {
        return $this->resolveAllowsMutation($this->relationState->allowsReplace, $this->relationState->cannotReplaceWhen, $request, $model);
    }

    public function allowsRemove(): bool
    {
        return $this->relationState->allowsRemove && $this->relationState->allowsMembershipChange && !$this->isReadOnly(false);
    }

    public function allowsRemoveFor(JsonApiRequestInterface $request, mixed $model): bool
    {
        return $this->resolveAllowsMutation($this->relationState->allowsRemove, $this->relationState->cannotRemoveWhen, $request, $model)
            && $this->allowsMembershipChangeFor($request, $model);
    }

    public function exposesRelatedEndpoint(): bool
    {
        return $this->relationState->exposesRelatedEndpoint && !$this->isWriteOnly();
    }

    public function exposesRelationshipEndpoint(): bool
    {
        return $this->relationState->exposesRelationshipEndpoint;
    }

    public function allowsAdd(): bool
    {
        return $this->relationState->allowsAdd && $this->relationState->allowsMembershipChange && !$this->isReadOnly(false);
    }

    public function allowsAddFor(JsonApiRequestInterface $request, mixed $model): bool
    {
        return $this->resolveAllowsMutation($this->relationState->allowsAdd, $this->relationState->cannotAddWhen, $request, $model)
            && $this->allowsMembershipChangeFor($request, $model);
    }

    public function allowsMembershipChange(): bool
    {
        return $this->relationState->allowsMembershipChange && !$this->isReadOnly(false);
    }

    public function fixesMembership(): bool
    {
        return !$this->relationState->allowsMembershipChange || $this->relationState->cannotChangeMembershipWhen !== null;
    }

    public function allowsMembershipChangeFor(JsonApiRequestInterface $request, mixed $model): bool
    {
        return $this->resolveAllowsMutation($this->relationState->allowsMembershipChange, $this->relationState->cannotChangeMembershipWhen, $request, $model);
    }

    public function assertMembershipUnchanged(JsonApiRequestInterface $request, mixed $model, iterable $current, InputToMany $incoming): void
    {
        if (!$this->allowsMembershipChangeFor($request, $model) && Membership::differs($current, $incoming)) {
            throw new MembershipChangeProhibited($this->state->name);
        }
    }

    public function hasMutationPredicate(Mode $mode): bool
    {
        return $this->hasGuardPredicate($mode) || $this->hasReadOnlyPredicate(false);
    }

    public function hasGuardPredicate(Mode $mode): bool
    {
        $own = match ($mode) {
            Mode::Replace => $this->relationState->cannotReplaceWhen,
            Mode::Add => $this->relationState->cannotAddWhen,
            Mode::Remove => $this->relationState->cannotRemoveWhen,
        };

        return $own !== null
            || ($mode !== Mode::Replace && $this->relationState->cannotChangeMembershipWhen !== null);
    }

    public function hasInclusionPredicate(): bool
    {
        return $this->relationState->cannotBeIncludedWhen !== null;
    }

    public function isIncludable(): bool
    {
        return $this->relationState->isIncludable && !$this->isWriteOnly();
    }

    public function isIncludableFor(JsonApiRequestInterface $request, mixed $model): bool
    {
        return !$this->isWriteOnlyFor($request)
            && $this->resolveAllows($this->relationState->isIncludable, $this->relationState->cannotBeIncludedWhen, $request, $model);
    }

    /**
     * The declared read security for this relation's read endpoints (see
     * {@see AbstractRelationBuilder::security()}), or `null` to inherit the owning
     * resource's read security.
     */
    public function securityRead(): string|bool|null
    {
        return $this->relationState->securityRead;
    }

    /**
     * The declared mutation security for this relation's relationship-mutation
     * endpoints (see {@see AbstractRelationBuilder::security()}), or `null` to
     * inherit the owning resource's update security.
     */
    public function securityMutate(): string|bool|null
    {
        return $this->relationState->securityMutate;
    }

    public function isCountable(): bool
    {
        return $this->relationState->isCountable && !$this->isWriteOnly();
    }

    /**
     * The effective paginator for this relation's related-collection endpoint
     * (`GET /{type}/{id}/{rel}`). When {@see AbstractRelationBuilder::withoutPagination()}
     * disabled it, returns `null` (fetch-all) regardless of `$fallback` — the opt-out
     * short-circuits *before* the fallback so the fallback can never override it.
     * Otherwise returns this relation's own paginator
     * ({@see AbstractRelationBuilder::paginate()}) when set, else `$fallback`. A
     * to-one relation has no collection and ignores this.
     */
    public function pagination(?\haddowg\JsonApi\Pagination\PaginatorInterface $fallback): ?\haddowg\JsonApi\Pagination\PaginatorInterface
    {
        return $this->relationState->paginationDisabled ? null : ($this->relationState->relationPaginator ?? $fallback);
    }

    public function filters(): array
    {
        return $this->relationState->relationFilters;
    }

    public function allFilters(): array
    {
        return \array_values(\array_map(
            static fn(\haddowg\JsonApi\Resource\Filter\FilterInterface|\haddowg\JsonApi\Resource\Filter\FilterBuilderInterface $filter): \haddowg\JsonApi\Resource\Filter\FilterInterface => $filter instanceof \haddowg\JsonApi\Resource\Filter\FilterBuilderInterface
                ? $filter->build()
                : $filter,
            $this->relationState->relationFilters,
        ));
    }

    public function sorts(): array
    {
        return $this->relationState->relationSorts;
    }

    public function defaultSort(): array
    {
        return $this->relationState->defaultSort;
    }

    public function dropsAllFilterDefaults(): bool
    {
        return $this->relationState->dropsAllFilterDefaults;
    }

    public function droppedFilterDefaults(): array
    {
        return $this->relationState->droppedFilterDefaults;
    }

    public function positionField(): ?string
    {
        return $this->relationState->positionField;
    }

    public function foreignKey(): ?string
    {
        return $this->relationState->foreignKey;
    }

    /**
     * Whether the relation was declared with {@see MorphMany} or {@see MorphOne}, so its
     * foreign key must name a `MorphTo` of the related type.
     */
    public function foreignKeyIsMorph(): bool
    {
        return $this->relationState->foreignKeyIsMorph;
    }

    /**
     * The members this relation's {@see AbstractRelationBuilder::identifierMeta()} resolver
     * declares it produces, in declaration order. Empty when it declares none.
     *
     * @return list<FieldInterface>
     */
    public function identifierMetaFields(): array
    {
        return $this->relationState->identifierMetaFields;
    }

    /**
     * The schema component the declared identifier meta projects as, or `null` when the
     * relation keeps its own.
     */
    public function identifierMetaComponent(): ?string
    {
        return $this->relationState->identifierMetaComponent;
    }

    public function extractsValue(): bool
    {
        return $this->state->extractUsing !== null;
    }

    public function fillsValue(): bool
    {
        return $this->state->fillUsing !== null;
    }

    public function resolvesIdentifierMeta(): bool
    {
        return $this->relationState->identifierMetaResolver !== null;
    }

    /**
     * The entry that opens the identifier `meta` to members {@see identifierMetaFields()}
     * does not name, or `null` when the declared object is closed.
     */
    public function identifierMetaAdditionalProperties(): ?AdditionalProperties
    {
        return $this->relationState->identifierMetaAdditional;
    }

    /**
     * The declared identifier `meta`, the members and the entry, as one {@see \haddowg\JsonApi\Resource\MetaShape}.
     * Empty when the relation declares none.
     */
    public function identifierMetaShape(): \haddowg\JsonApi\Resource\MetaShape
    {
        $entry = $this->relationState->identifierMetaAdditional;

        return \haddowg\JsonApi\Resource\MetaShape::of(
            $entry === null ? $this->relationState->identifierMetaFields : [...$this->relationState->identifierMetaFields, $entry],
            \sprintf('the identifier meta of relation "%s"', $this->state->name),
        );
    }

    /**
     * The URI segment for this relationship.
     */
    public function exampleId(): ?string
    {
        return $this->relationState->exampleId;
    }

    public function getWriteDescription(): ?string
    {
        return $this->relationState->writeDescription;
    }

    /**
     * Whether generated examples show this relation's linkage empty, `null` for a to-one
     * and `[]` for a to-many, as `exampleNull()` and `exampleEmpty()` declare.
     */
    public function exemplifiesEmptyLinkage(): bool
    {
        return $this->relationState->exampleEmpty;
    }

    /**
     * Whether the author declared with `guaranteed()` that every read renders this to-one's
     * linkage as an identifier, never `null`.
     */
    public function guaranteesLinkage(): bool
    {
        return $this->state->guaranteed;
    }

    public function uriFieldName(): string
    {
        return $this->relationState->uriFieldName ?? $this->state->name;
    }

    public function constraints(): array
    {
        $constraints = parent::constraints();

        if ($this->relationState->relatedTypes !== []) {
            $constraints[] = new RelationshipType($this->relationState->relatedTypes);
        }

        return $constraints;
    }

    public function serialize(mixed $model, JsonApiRequestInterface $request, string $name): mixed
    {
        return $this->relatedValue($model, $request, $name);
    }

    public function hydrate(mixed $model, mixed $value, array $data, JsonApiRequestInterface $request, bool $creating): mixed
    {
        return $model;
    }

    public function applyToMany(mixed $model, object $relationship, Mode $mode): mixed
    {
        if (!$relationship instanceof InputToMany) {
            return $model;
        }

        if ($this->state->fillUsing !== null) {
            $result = ($this->state->fillUsing)($model, $relationship, ['mode' => $mode], $this->state->name);

            return $result ?? $model;
        }

        $column = $this->state->column;
        if ($column === null) {
            return $model;
        }

        if ($mode === Mode::Replace) {
            return Accessor::set($model, $column, $relationship->getResourceIdentifierIds());
        }

        /** @var list<string> $current */
        $current = \array_values(\array_filter(
            (array) (Accessor::get($model, $column) ?? []),
            static fn(mixed $id): bool => $id !== null,
        ));
        /** @var list<string> $incoming */
        $incoming = \array_values(\array_filter(
            $relationship->getResourceIdentifierIds(),
            static fn(?string $id): bool => $id !== null,
        ));

        // A uuid-like id names the same member in either case.
        $key = static fn(mixed $id): string => match (true) {
            \is_string($id) => StoredIdForms::comparable($id),
            \is_scalar($id), $id instanceof \Stringable => (string) $id,
            default => "\0" . \get_debug_type($id) . "\0" . (\is_object($id) ? \spl_object_id($id) : \serialize($id)),
        };

        if ($mode === Mode::Add) {
            // Append, deduplicating so add is idempotent (set semantics), keeping the
            // case the set already holds a member in.
            $next = [];
            foreach ([...$current, ...$incoming] as $id) {
                $next[$key($id)] ??= $id;
            }

            return Accessor::set($model, $column, \array_values($next));
        }

        // Mode::Remove — subtract the incoming ids from the existing set.
        $gone = \array_flip(\array_map($key, $incoming));
        $next = \array_values(\array_filter($current, static fn(mixed $id): bool => !\is_string($id) || !isset($gone[$key($id)])));

        return Accessor::set($model, $column, $next);
    }

    /**
     * Resolves the related domain value(s) from the parent model — a single
     * object for a to-one relation, an iterable for a to-many one.
     */
    protected function relatedValue(mixed $model, JsonApiRequestInterface $request, string $name): mixed
    {
        if ($this->state->extractUsing !== null) {
            return ($this->state->extractUsing)($model, $request, $name);
        }

        return Accessor::get($model, $this->state->column ?? $name);
    }

    /**
     * Writes the parsed input relationship into the domain object. Default:
     * store the related id(s) on the field's column ({@see Mode::Replace}
     * semantics). Override for richer cardinality handling.
     *
     * @param InputToOne|InputToMany|object $relationship
     */
    protected function applyRelationship(mixed $model, object $relationship): mixed
    {
        $column = $this->state->column;
        if ($column === null) {
            return $model;
        }

        if ($relationship instanceof InputToOne) {
            return Accessor::set($model, $column, $relationship->resourceIdentifier?->id);
        }

        if ($relationship instanceof InputToMany) {
            return Accessor::set($model, $column, $relationship->getResourceIdentifierIds());
        }

        return $model;
    }

    /**
     * Builds a to-one output relationship for `$model`.
     *
     * When this relation is lazy (the per-type default, not overridden by
     * {@see AbstractRelationBuilder::withData()}) and the injected load-state
     * predicate reports the related value is *not* loaded, the linkage data read is
     * deferred behind a callable and the relationship is flagged
     * {@see AbstractRelationship::omitDataWhenNotIncluded()}: the transformer omits
     * the `data` member (emitting links only) unless the relationship is included,
     * in which case the callable runs and the value is read as today (include-wins).
     * Otherwise the value is read eagerly and the data member is set, exactly as
     * before. Either way the value comes from an injected
     * {@see \haddowg\JsonApi\Serializer\ToOneRelationshipLinkageInterface} when it
     * supplies one, and off the parent otherwise. A supplied
     * {@see IdentifiedMember} renders without an object ({@see bindIdentifiedTarget()}).
     */
    protected function buildToOne(
        mixed $model,
        JsonApiRequestInterface $request,
        SerializerResolverInterface $resolver,
    ): OutputToOne {
        $relationship = OutputToOne::create();
        if (!$this->isReadableFor($model, $request, $resolver)) {
            return $this->withheld($relationship);
        }

        $type = $this->relationState->relatedTypes[0] ?? null;
        if ($type !== null && $resolver->hasSerializerFor($type)) {
            $serializer = $resolver->serializerFor($type);
            if ($this->shouldDeferLinkage($model, $resolver)) {
                $relationship
                    ->setDataAsCallable(fn(): mixed => ToOneTarget::read($this, $model, $request, $resolver), $serializer)
                    ->omitDataWhenNotIncluded();
            } else {
                // Always bind the serializer (even for a null related value) so the
                // relationship carries its resource: an empty to-one then renders
                // `data: null` rather than omitting the data member, which the
                // relationship-linkage endpoint (`/relationships/{name}`) requires
                // per the spec. The data member stays sparse in a full resource
                // document via the transformer's include/current-relationship gate,
                // so omitting it there is unaffected.
                $supplied = ToOneTarget::supplied($this, $model, $request, $resolver);
                if ($supplied?->member !== null) {
                    $this->bindIdentifiedTarget($relationship, $supplied->member, $model, $request, $resolver);
                } else {
                    $relationship->setData($supplied !== null ? $supplied->target : $this->readValue($model, $request), $serializer);
                }
            }
        }

        $this->finalizeToOne($relationship, $model, $request);

        return $relationship;
    }

    /**
     * Builds a to-many output relationship for `$model`. Linkage is deferred and
     * omitted-unless-included under the same load-aware policy as
     * {@see buildToOne()}.
     */
    protected function buildToMany(
        mixed $model,
        JsonApiRequestInterface $request,
        SerializerResolverInterface $resolver,
    ): OutputToMany {
        $relationship = OutputToMany::create();
        if (!$this->isReadableFor($model, $request, $resolver)) {
            return $this->withheld($relationship);
        }

        $type = $this->relationState->relatedTypes[0] ?? null;
        if ($type !== null && $resolver->hasSerializerFor($type)) {
            $serializer = $resolver->serializerFor($type);

            // Out-of-band linkage: a host (the Relationship Queries profile's window)
            // may supply this relation's page-1 linkage data per (parent, relation) so
            // it need not write that page back onto the parent's backing property — a
            // write that would corrupt any SIBLING relation sharing the column. When a
            // page is supplied it is used eagerly (always emitting a `data` member),
            // never deferred; the parent property is left untouched for its bystanders.
            $linkage = $this->relationshipLinkage($model, $request, $resolver);
            $data = $linkage !== null ? IdentifiedLinkage::listed($linkage->data) : null;
            $members = IdentifiedLinkage::members($this, $data);
            if ($members !== null) {
                $relationship->setStoredMembersAsCallable(fn(): array => IdentifiedLinkage::entries($this, $members, $model, $request, $resolver, $this->boundIdentifierMeta($model, $request)), $serializer);
            } elseif ($linkage !== null) {
                $relationship->setData($data, $serializer);
            } elseif ($this->shouldDeferLinkage($model, $resolver)) {
                $relationship
                    ->setDataAsCallable(fn(): mixed => $this->relatedValue($model, $request, $this->state->name), $serializer)
                    ->omitDataWhenNotIncluded();
            } else {
                // Always bind the serializer (mirrors buildToOne): a to-many over a
                // null/absent related value then renders `data: []` rather than
                // omitting it, so the relationship-linkage endpoint is spec-correct.
                $relationship->setData($this->relatedValue($model, $request, $this->state->name), $serializer);
            }
        }

        $this->finalizeToMany($relationship, $model, $request, $resolver);

        return $relationship;
    }

    /**
     * Binds a host-supplied `$member` as a to-one's linkage. A member carrying its target,
     * or whose object core needs anyway, for an `identifierMeta()` resolver or the
     * serializer's own identifier meta, renders as that object does. Any other renders
     * its type and id without an object, which is found on the parent only when the
     * relationship is included. A member of a type with no registered serializer renders
     * as an empty relation, as a target of no declared type does.
     *
     * @throws \LogicException when the relation does not declare the member's type, its
     *                         type's id needs the object and the member carries none, or
     *                         core needs the object and finds it nowhere
     */
    protected function bindIdentifiedTarget(
        AbstractRelationship $relationship,
        IdentifiedMember $member,
        mixed $model,
        JsonApiRequestInterface $request,
        SerializerResolverInterface $resolver,
    ): void {
        $serializer = IdentifiedLinkage::serializer($this, $member, $resolver);
        if ($serializer === null) {
            foreach ($this->relationState->relatedTypes as $type) {
                if ($resolver->hasSerializerFor($type)) {
                    $relationship->setData(null, $resolver->serializerFor($type));

                    break;
                }
            }

            return;
        }

        $wireId = StoredPair::wireId($serializer, $member->type, $member->id, $resolver);
        $related = IdentifiedLinkage::related($this, $model, $request);
        $object = $member->target;
        if ($object === null && IdentifiedLinkage::idNeedsObject($serializer, $member->type, $resolver)) {
            throw IdentifiedLinkage::hookedIdWithoutTarget($this, $member);
        }
        // An identifierMeta() resolver or the serializer's own identifier meta reads the
        // object, so look for it on the parent now.
        if ($object === null && $this->relationState->identifierMetaResolver !== null) {
            $object = IdentifiedLinkage::requiredObject($this, $member, $serializer, $wireId, $related, $resolver, 'its identifierMeta() resolver');
        }
        if ($object === null && IdentifiedLinkage::metaNeedsObject($serializer, $member->type, $resolver)) {
            $object = IdentifiedLinkage::requiredObject($this, $member, $serializer, $wireId, $related, $resolver, 'its identifier meta, which its serializer reads off the object');
        }

        if ($object !== null) {
            $relationship->setData($object, $serializer);

            return;
        }

        $relationship->setStoredIdentifier(
            $member->type,
            $wireId,
            fn(): object => IdentifiedLinkage::requiredObject($this, $member, $serializer, $wireId, $related, $resolver, 'included'),
            $serializer,
            $member,
        );
    }

    /**
     * Finalizes a to-one relationship: convention links + the per-(parent, relation)
     * identifier meta. The shared tail of {@see buildToOne()} and {@see MorphTo}.
     */
    protected function finalizeToOne(AbstractRelationship $relationship, mixed $model, JsonApiRequestInterface $request): void
    {
        $this->applyConventionLinks($relationship);
        $this->applyIdentifierMeta($relationship, $model, $request);
    }

    /**
     * Finalizes a to-many relationship: convention links, the relationship-meta hook
     * (e.g. the countable `meta.total`), the per-(parent, relation) identifier meta,
     * and the pagination links. The shared tail of {@see buildToMany()} and
     * {@see MorphToMany} — applied in one order so a fifth relation type cannot
     * reintroduce an ordering drift.
     */
    protected function finalizeToMany(
        AbstractRelationship $relationship,
        mixed $model,
        JsonApiRequestInterface $request,
        SerializerResolverInterface $resolver,
    ): void {
        $this->applyConventionLinks($relationship);

        $pagination = $this->resolvePagination($model, $request, $resolver);

        // A countable relation's counted first page knows the member count, so it
        // renders as `meta.total` when no count seam supplied one.
        $meta = $this->relationshipMeta($model, $request, $resolver);
        if ($pagination?->total !== null && $this->isCountable() && !\array_key_exists('total', $meta)) {
            $meta['total'] = $pagination->total;
        }
        if ($meta !== []) {
            $relationship->setMeta([...$relationship->getMeta(), ...$meta]);
        }

        $this->applyIdentifierMeta($relationship, $model, $request);

        if ($pagination !== null) {
            $relationship->withPagination($pagination);
        }
    }

    /**
     * Resolves the first-page pagination state for this to-many relation on `$model`
     * (the relationship-object `first` / `prev` / `next` / `last` links, and the
     * total of a counted page) or `null` when none should be emitted. The injected
     * resolver owns the windowing and the plain-form link translation; core only
     * attaches the result.
     */
    protected function resolvePagination(
        mixed $model,
        JsonApiRequestInterface $request,
        SerializerResolverInterface $resolver,
    ): ?\haddowg\JsonApi\Schema\Relationship\RelationshipPagination {
        return $resolver->relationshipPagination()?->paginateRelationship($model, $this, $request);
    }

    /**
     * Resolves the out-of-band linkage `data` for this to-many relation on `$model`
     * under the Relationship Queries profile — the windowed page a host supplies per
     * (parent, relation) — or `null` when none is supplied, in which case linkage is
     * read off the model as before. The injected resolver owns the windowing; core
     * only reads the supplied page back.
     */
    protected function relationshipLinkage(
        mixed $model,
        JsonApiRequestInterface $request,
        SerializerResolverInterface $resolver,
    ): ?\haddowg\JsonApi\Schema\Relationship\RelationshipLinkage {
        return $resolver->relationshipLinkage()?->linkageForRelationship($model, $this, $request);
    }

    /**
     * The relationship-object `meta` this relation contributes for `$model` — the
     * general per-relationship meta-contribution hook merged onto the built
     * relationship by {@see buildToMany()}. Its first consumer is the countable
     * relation `meta.total`. With no resolver injected, a non-countable relation, or
     * a relation the request did not name, this returns `[]` and no meta is emitted.
     * Override (calling `parent`) to contribute further relationship meta.
     *
     * @return array<string, mixed>
     */
    protected function relationshipMeta(
        mixed $model,
        JsonApiRequestInterface $request,
        SerializerResolverInterface $resolver,
    ): array {
        $meta = [];

        $total = $this->resolveCount($model, $request, $resolver);
        if ($total !== null) {
            $meta['total'] = $total;
        }

        return $meta;
    }

    /**
     * Attaches this relation's {@see AbstractRelationBuilder::identifierMeta()}
     * resolver (if any) onto a freshly built relationship, bound to the owning
     * `$model` and `$request`, so every resource identifier the relationship renders
     * in its linkage is augmented with the parent-aware meta. A no-op when no
     * resolver was declared.
     */
    protected function applyIdentifierMeta(
        AbstractRelationship $relationship,
        mixed $model,
        JsonApiRequestInterface $request,
    ): void {
        $bound = $this->boundIdentifierMeta($model, $request);
        if ($bound !== null) {
            $relationship->withIdentifierMeta($bound);
        }
    }

    /**
     * This relation's {@see AbstractRelationBuilder::identifierMeta()} resolver bound to
     * `$model` and `$request`, or `null` when none was declared. Only a relation that
     * stores pairs hands it an {@see IdentifiedMember}; any other hands it the related
     * object, so a supplied member reaching it without one is refused.
     *
     * @return (\Closure(mixed): array<string, mixed>)|null
     */
    protected function boundIdentifierMeta(mixed $model, JsonApiRequestInterface $request): ?\Closure
    {
        $resolver = $this->relationState->identifierMetaResolver;
        if ($resolver === null) {
            return null;
        }

        // A pivot relation's `pivot` is a declared member of its identifier meta, so it wins
        // over a resolver returning the same name.
        $pivot = $this instanceof PivotRelationInterface && ($this->pivotFields() !== [] || $this->pivotAdditionalProperties() !== null);
        $takesMembers = $this instanceof StoresIdentifiersInterface && $this->storesIdentifiers();
        $name = $this->name();

        return static function (mixed $related) use ($resolver, $model, $request, $pivot, $takesMembers, $name): array {
            if (!$takesMembers && $related instanceof IdentifiedMember) {
                $related = $related->target ?? throw new \LogicException(\sprintf(
                    'Relation "%s" needs the "%s" resource "%s" for its identifierMeta() resolver, but the host supplied it as an %s with no target and the parent holds no such object. Supply the member with its target.',
                    $name,
                    $related->type,
                    (string) $related->id,
                    IdentifiedMember::class,
                ));
            }

            $meta = $resolver($model, $related, $request);
            if ($pivot && \array_key_exists('pivot', $meta)) {
                \haddowg\JsonApi\Resource\RenderedMeta::clash($request, \sprintf('the identifier meta of relation "%s"', $name), 'pivot', 'identifierMeta() resolver');
                unset($meta['pivot']);
            }

            return $meta;
        };
    }

    /**
     * Whether the linkage data read for this relation should be deferred and the
     * data member omitted-unless-included, per the load-aware policy. True only
     * when the relation is lazy (the per-type default, not overridden by
     * {@see AbstractRelationBuilder::withData()}), it carries the convention links,
     * an injected {@see \haddowg\JsonApi\Serializer\RelationshipLoadStateInterface}
     * is present, and that predicate reports the related value is *not* loaded.
     * With no predicate injected the relation is treated as loaded (standalone
     * default).
     */
    protected function shouldDeferLinkage(
        mixed $model,
        SerializerResolverInterface $resolver,
    ): bool {
        if ($this->relationState->dataOnlyWhenLoaded === false || $this->relationState->includesLinks === false) {
            return false;
        }

        $loadState = $resolver->relationshipLoadState();
        if ($loadState === null) {
            return false;
        }

        return $loadState->isRelationshipLoaded($model, $this) === false;
    }

    /**
     * Whether the server's {@see \haddowg\JsonApi\Resource\RelationAuthorizerInterface}
     * lets the caller see this relation's data on `$model`. With no authorizer on the
     * resolver it does.
     */
    protected function isReadableFor(
        mixed $model,
        JsonApiRequestInterface $request,
        SerializerResolverInterface $resolver,
    ): bool {
        $authorizer = $resolver instanceof \haddowg\JsonApi\Resource\ProvidesRelationAuthorizerInterface
            ? $resolver->relationAuthorizer()
            : null;

        return $authorizer === null || $authorizer->canReadRelationship($model, $this, $request);
    }

    /**
     * Turns a fresh relationship into one that renders only its links, for a caller
     * the relation authorizer denies. No data, count, pagination or identifier meta
     * is read for it.
     *
     * @template T of AbstractRelationship
     *
     * @param T $relationship
     * @return T
     */
    protected function withheld(AbstractRelationship $relationship): AbstractRelationship
    {
        $this->applyConventionLinks($relationship);
        $relationship->withholdData();

        return $relationship;
    }

    /**
     * Builds the output relationship value object the serializer emits for
     * `$model`, resolving the related type's serializer through `$resolver`.
     * Abstract — each concrete relation implements it.
     */
    abstract public function buildRelationship(
        mixed $model,
        JsonApiRequestInterface $request,
        SerializerResolverInterface $resolver,
    ): AbstractRelationship;

    /**
     * Applies the convention `self`/`related` links to a relationship when this
     * relation emits links — the shared link tail of every relationship builder.
     */
    /**
     * Whether the relationship endpoint pages this relation's linkage: a to-many whose
     * members are one type, or stored pairs. A polymorphic to-many's pages are its
     * related endpoint's.
     */
    private function pagesLinkage(): bool
    {
        if ($this instanceof \haddowg\JsonApi\Resource\Field\StoresIdentifiersInterface && $this->storesIdentifiers()) {
            return true;
        }

        return !$this instanceof PolymorphicRelationInterface && \count($this->relatedTypes()) === 1;
    }

    private function applyConventionLinks(AbstractRelationship $relationship): void
    {
        if ($this->relationState->includesLinks) {
            $relationship->withConventionLinks(
                $this->uriFieldName(),
                $this->relationState->exposesRelationshipEndpoint,
                $this->relationState->exposesRelatedEndpoint,
                $this->pagesLinkage(),
            );
        }
    }

    /**
     * A relationship mutation changes an existing resource, so a relation that is
     * read-only on update for this request permits none.
     *
     * @param \Closure(mixed, JsonApiRequestInterface): bool|null $predicate
     */
    private function resolveAllowsMutation(bool $allows, ?\Closure $predicate, JsonApiRequestInterface $request, mixed $model): bool
    {
        return !$this->isReadOnlyFor(false, $request) && $this->resolveAllows($allows, $predicate, $request, $model);
    }

    /**
     * Resolves a `cannotX` gate for this request: an unconditional prohibition
     * (`$allows === false`) always denies; otherwise the request predicate (if
     * declared) denies when it returns `true` ("restricted when predicate true").
     * Returns whether the operation is *allowed*.
     *
     * @param \Closure(mixed, JsonApiRequestInterface): bool|null $predicate
     */
    private function resolveAllows(bool $allows, ?\Closure $predicate, JsonApiRequestInterface $request, mixed $model): bool
    {
        if ($allows === false) {
            return false;
        }

        return $predicate === null || !$predicate($model, $request);
    }

    /**
     * Resolves the countable cardinality for this relation on `$model`, or `null`
     * when no count should be emitted: the relation is not
     * {@see AbstractRelationBuilder::countable()}, the request did not name it in
     * `?withCount`, no {@see \haddowg\JsonApi\Serializer\RelationshipCountInterface}
     * was injected, or the resolver itself returned `null` (no count available for
     * this parent).
     */
    private function resolveCount(
        mixed $model,
        JsonApiRequestInterface $request,
        SerializerResolverInterface $resolver,
    ): ?int {
        if ($this->relationState->isCountable === false || $request->countsRelationship($this->state->name) === false) {
            return null;
        }

        return $resolver->relationshipCount()?->countRelationship($model, $this);
    }
}
