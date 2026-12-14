<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Resource\Field;

use haddowg\JsonApi\Collection\CollectionResult;
use haddowg\JsonApi\Collection\CursorCollectionResult;
use haddowg\JsonApi\Collection\LinkRows\InMemoryLinkRows;
use haddowg\JsonApi\Collection\LinkRows\LinkRowQuery;
use haddowg\JsonApi\Pagination\OffsetWindow;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\Field\Internal\StoredPair;
use haddowg\JsonApi\Resource\ProvidesOutputTimezoneInterface;
use haddowg\JsonApi\Resource\SerializerResolverInterface;
use haddowg\JsonApi\Resource\Sort\RelationSorts;
use haddowg\JsonApi\Schema\Relationship\AbstractRelationship;
use haddowg\JsonApi\Schema\Relationship\IdentifiedMember;
use haddowg\JsonApi\Schema\Relationship\RelationshipLinkage;
use haddowg\JsonApi\Schema\Relationship\ToManyRelationship as OutputToMany;
use haddowg\JsonApi\Serializer\PolymorphicSerializer;
use haddowg\JsonApi\Serializer\SerializerInterface;

/**
 * A polymorphic to-many relationship (`morphToMany`): the collection's members
 * may each be one of several declared types, passed as the mandatory list to
 * {@see make()}; each member's serializer is resolved at runtime by its own
 * `getType()` — the to-many parallel of {@see MorphTo}, and the built, readonly
 * value object the engine walks. The mixed-type members are rendered by binding a
 * {@see PolymorphicSerializer} that resolves and delegates per member. Authors
 * declare one with {@see make()}, which returns a mutable {@see MorphToManyBuilder}.
 *
 * Declared with {@see MorphToManyBuilder::identifiedByRows()} or
 * {@see MorphToManyBuilder::identifiedBy()}, the relation reads its members' `[type, id]`
 * pairs off the parent's link rows instead, so its linkage never loads a member. The
 * first declares the rows' fields ({@see linkRowFields()}), so a data layer can query
 * the rows itself, and writes them from a plan core computes unless a `fillUsing()` hook
 * writes them ({@see writesLinkRows()}); the second reads them through a closure only
 * core can run. {@see storedIdentifiers()} gives a host the pairs of many parents grouped by
 * type, to load each type's members in one query.
 *
 * An identified relation can declare **pivot fields** on the rows it reads its pairs
 * from, exactly as a {@see BelongsToMany} declares them on its join table. Each member's
 * readable fields render as `meta.pivot` on its identifier, its relationship and related
 * endpoints sort by them and filter by the relation's `pivot.`-prefixed filters, all over
 * the link rows ({@see LinkRowQuery}).
 *
 * Declared with {@see MorphToManyBuilder::queriedBy()}, the relation's pages come from a
 * closure that runs the {@see LinkRowQuery} itself ({@see queryMembers()}), and its
 * linkage renders only on its own endpoints.
 */
final readonly class MorphToMany extends AbstractRelationValue implements PolymorphicRelationInterface, StoresIdentifiersInterface, PivotRelationInterface
{
    use ReadsPivotFields;

    /**
     * @param (\Closure(mixed, JsonApiRequestInterface): mixed)|null               $identifiedBy validated per call, since nothing checks a closure's return type
     * @param array<string, FieldInterface>                                        $pivotFields  the declared pivot fields, keyed by field name (declaration order preserved)
     * @param (\Closure(mixed, LinkRowQuery, JsonApiRequestInterface): mixed)|null $queriedBy    validated per call, as $identifiedBy is
     */
    public function __construct(
        FieldState $state,
        RelationState $relationState,
        private ?\Closure $identifiedBy = null,
        private array $pivotFields = [],
        private ?string $pivotThrough = null,
        private ?LinkRowFields $linkRowFields = null,
        private ?\Closure $queriedBy = null,
    ) {
        parent::__construct($state, $relationState);
    }

    /**
     * @param non-empty-list<string> $types
     */
    public static function make(string $name, array $types): MorphToManyBuilder
    {
        return MorphToManyBuilder::make($name, $types);
    }

    public function isToMany(): bool
    {
        return true;
    }

    public function storesIdentifiers(): bool
    {
        return $this->identifiedBy !== null || $this->linkRowFields !== null || $this->queriedBy !== null;
    }

    /**
     * Whether the relation was declared with `queriedBy()`: a closure runs each
     * {@see LinkRowQuery} and returns the page ({@see queryMembers()}), and the linkage
     * renders only on the relation's own endpoints.
     */
    public function isQueried(): bool
    {
        return $this->queriedBy !== null;
    }

    /**
     * The page of `$parent`'s members `$query` selects, as the `queriedBy()` closure
     * returns it: in its order, cut to the query's window, with the total when the query
     * is countable, else whether more members follow. A data layer calls this in place of
     * a {@see \haddowg\JsonApi\Collection\LinkRows\LinkRowQueryInterface} for a
     * relation that {@see isQueried()}, and narrows nothing first: the closure decides
     * which members the caller may see.
     *
     * @return CollectionResult<IdentifiedMember>
     *
     * @throws \LogicException when the relation was not declared with queriedBy(), the query
     *                         carries a window other than an offset window, or the
     *                         closure returns anything but a CollectionResult of members of
     *                         the declared types, each with the row its stored pivot fields
     *                         read, and with a total for a counted page
     */
    public function queryMembers(mixed $parent, LinkRowQuery $query, JsonApiRequestInterface $request): CollectionResult
    {
        if ($this->queriedBy === null) {
            throw new \LogicException(\sprintf('MorphToMany relation "%s" was not declared with queriedBy(), so it has no closure to query its members.', $this->state->name));
        }

        if ($query->window !== null && !$query->window instanceof OffsetWindow) {
            throw new \LogicException(LinkRowQuery::cursorRefusal($this->state->name));
        }

        $result = ($this->queriedBy)($parent, $query, $request);
        if (!$result instanceof CollectionResult) {
            throw new \LogicException(\sprintf(
                'The queriedBy() closure of MorphToMany relation "%s" on %s returned %s; it must return a %s of %s values.',
                $this->state->name,
                StoredPair::declaringClass($this->queriedBy, $parent),
                \get_debug_type($result),
                CollectionResult::class,
                IdentifiedMember::class,
            ));
        }

        $members = [];
        foreach ($result->items as $member) {
            if (!$member instanceof IdentifiedMember) {
                throw new \LogicException(\sprintf(
                    'The queriedBy() closure of MorphToMany relation "%s" on %s returned a page holding %s; each member must be an %s.',
                    $this->state->name,
                    StoredPair::declaringClass($this->queriedBy, $parent),
                    \get_debug_type($member),
                    IdentifiedMember::class,
                ));
            }

            $this->assertDeclared($parent, $member->type);
            $this->assertRow($member, $parent);
            $members[] = $member;
        }

        if ($query->window instanceof OffsetWindow && $query->countable && $result->total === null) {
            throw new \LogicException(\sprintf(
                'The queriedBy() closure of MorphToMany relation "%s" on %s returned no total for a counted page. When the query is countable and has a window, set the CollectionResult\'s total to the number of members its filters select.',
                $this->state->name,
                StoredPair::declaringClass($this->queriedBy, $parent),
            ));
        }

        $windowed = $result->windowed || $query->window !== null;

        return $result instanceof CursorCollectionResult
            ? new CursorCollectionResult($members, $result->cursorBefore, $result->cursorAfter, $result->hasPrevious, $result->hasMore, $result->total)
            : new CollectionResult($members, $result->total, $windowed, $result->hasMore);
    }

    /**
     * How many members `$parent` has, counted by the `queriedBy()` closure from an empty,
     * counted page of the relation's unfiltered members.
     *
     * @throws \LogicException as {@see queryMembers()} does
     */
    public function countMembers(mixed $parent, JsonApiRequestInterface $request): int
    {
        return $this->queryMembers($parent, LinkRowQuery::resolve($this, request: $request, window: new OffsetWindow(0, 0), countable: true), $request)->total ?? 0;
    }

    /**
     * How the link rows map to members, when the relation was declared with
     * `identifiedByRows()`: what a data layer reads to query the rows itself. `null` for
     * a relation declared with `identifiedBy()`, whose rows only the closure can read.
     */
    public function linkRowFields(): ?LinkRowFields
    {
        return $this->linkRowFields;
    }

    /**
     * Whether a data layer writes the link rows from a
     * {@see \haddowg\JsonApi\Collection\LinkRows\LinkRowWritePlan}: the relation was
     * declared with `identifiedByRows()` and no `fillUsing()`. A `fillUsing()` hook
     * writes the relation on every write path instead, and the declared rows drive only
     * its reads.
     */
    public function writesLinkRows(): bool
    {
        return $this->linkRowFields !== null && $this->state->fillUsing === null;
    }

    /**
     * The members' `[type, id]` pairs as the parent stores them, in order, with each
     * `id` the storage key rather than its encoded wire form. A pair repeated in the
     * list is kept once, at its first position.
     *
     * @return list<array{0: string, 1: string|int}>
     *
     * @throws \LogicException when the relation stores no identifiers, or the list or
     *                         a pair is malformed or names a type the relation does
     *                         not declare
     */
    public function storedIdentifierList(mixed $model, JsonApiRequestInterface $request): array
    {
        return \array_map(
            static fn(IdentifiedMember $member): array => [$member->type, $member->id],
            $this->identifiedMembers($model, $request),
        );
    }

    /**
     * The members the parent stores, in order, each carrying the link row its pair was
     * read from. Declared with `identifiedByRows()`, they are the relation's value on the
     * parent, one member per row that names a declared type and an id, other rows left
     * out. Declared with `identifiedBy()`, they are what the closure returns, with a row
     * when it returned one. A pair repeated in the list is kept once, at its first
     * position. These are the rows the relation's pivot fields read and a
     * {@see LinkRowQuery} filters, sorts and pages. Declared with `queriedBy()`, they are
     * every member the closure returns for an unfiltered, unpaged query in the relation's
     * default order, which only a write reads.
     *
     * @return list<IdentifiedMember>
     *
     * @throws \LogicException when the relation stores no identifiers, or the list or
     *                         a member is malformed, names a type the relation does
     *                         not declare, or lacks the row its stored pivot fields
     *                         are read from
     */
    public function identifiedMembers(mixed $model, JsonApiRequestInterface $request): array
    {
        if ($this->linkRowFields !== null) {
            return $this->rowMembers($model, $request, $this->linkRowFields);
        }

        if ($this->queriedBy !== null) {
            $members = [];
            foreach ($this->queryMembers($model, LinkRowQuery::resolve($this, request: $request), $request)->items as $member) {
                $members[] = $member;
            }

            return $members;
        }

        if ($this->identifiedBy === null) {
            throw new \LogicException(\sprintf('MorphToMany relation "%s" was not declared with identifiedBy() or identifiedByRows(), so it stores no identifiers.', $this->state->name));
        }

        $returned = ($this->identifiedBy)($model, $request);
        if (!\is_iterable($returned)) {
            throw $this->malformed($model, $returned);
        }

        $members = [];
        $seen = [];
        foreach ($returned as $member) {
            if (!StoredPair::isMember($member)) {
                throw $this->malformed($model, $member);
            }

            $this->assertDeclared($model, $member[0]);
            $identified = IdentifiedMember::of([$member[0], $member[1]], row: $member[2] ?? null);
            $this->assertRow($identified, $model);
            $key = $member[0] . "\0" . $member[1];
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $members[] = $identified;
            }
        }

        return $members;
    }

    /**
     * The `meta.pivot` one member renders: each pivot field readable for this request,
     * keyed by name, its stored value read off the member's row and cast by the field,
     * or produced by its hook. A stored field the row doesn't hold renders `null`. The
     * same values a host renders on the member's resource object on the related
     * endpoint. `$outputTimezone` is the server's default output zone, which a date
     * field adopts unless it set its own.
     *
     * @return array<string, mixed>
     */
    public function pivotValues(IdentifiedMember $member, mixed $parent, JsonApiRequestInterface $request, ?string $outputTimezone = null): array
    {
        $stored = [];
        foreach ($this->storedPivotFields() as $field) {
            $stored[$field->name()] = $member->row === null ? null : Accessor::get($member->row, $field->column() ?? $field->name());
        }

        $hooked = $this->hookedPivotValues($parent, $member->target, $stored, $request, $outputTimezone);

        $values = [];
        foreach ($this->readablePivotFieldsFor($request, $member->target) as $field) {
            $name = $field->name();
            if (\array_key_exists($name, $hooked)) {
                $values[$name] = $hooked[$name];

                continue;
            }

            if ($outputTimezone !== null && $field instanceof AcceptsDefaultOutputTimezoneInterface) {
                $field = $field->withDefaultOutputTimezone($outputTimezone);
            }
            $values[$name] = $field->serializeWithoutRequest([$field->column() ?? $name => $stored[$name] ?? null]);
        }

        return $values;
    }

    public function storedIdentifiers(iterable $models, JsonApiRequestInterface $request): array
    {
        $seen = [];
        foreach ($models as $model) {
            foreach ($this->storedIdentifierList($model, $request) as [$type, $id]) {
                $seen[$type][(string) $id] ??= $id;
            }
        }

        $grouped = [];
        foreach ($this->relationState->relatedTypes as $type) {
            if (isset($seen[$type])) {
                $grouped[$type] = \array_values($seen[$type]);
            }
        }

        return $grouped;
    }

    /**
     * An identified relation renders its linkage from the stored pairs, which need no
     * load, so its policy is never load-aware. A queried one renders its linkage only on
     * its own endpoints, so it never emits data on a parent.
     */
    public function emitsDataOnlyWhenLoaded(): bool
    {
        if ($this->queriedBy !== null) {
            return true;
        }

        return !$this->storesIdentifiers() && parent::emitsDataOnlyWhenLoaded();
    }

    public function buildRelationship(
        mixed $model,
        JsonApiRequestInterface $request,
        SerializerResolverInterface $resolver,
    ): AbstractRelationship {
        $relationship = OutputToMany::create();
        if (!$this->isReadableFor($model, $request, $resolver)) {
            return $this->withheld($relationship);
        }

        // One decorator drives every member: it resolves the per-member serializer
        // (matching the member's own type against a declared one) and delegates, so
        // a mixed-type collection renders correct per-member type/id/attributes
        // without any transformer or ToManyRelationship change.
        $serializer = PolymorphicSerializer::forRelation($this, $resolver);

        if ($this->queriedBy !== null) {
            // The linkage renders only where the document is this relationship's own, so
            // neither the host's seam nor the closure runs for a parent's document.
            $relationship
                ->setStoredMembersAsCallable(fn(): array => $this->storedMembers($model, $request, $resolver, $this->relationshipLinkage($model, $request, $resolver)), $serializer)
                ->omitDataWhenNotIncluded();
            $this->finalizeToMany($relationship, $model, $request, $resolver);

            return $relationship;
        }

        // Out-of-band linkage, as for a monomorphic to-many: a host may supply this
        // relation's members per (parent, relation), for example narrowed to the rows
        // each member type's provider admits, without writing them onto the parent.
        $linkage = $this->relationshipLinkage($model, $request, $resolver);
        if ($this->storesIdentifiers()) {
            $relationship->setStoredMembers($this->storedMembers($model, $request, $resolver, $linkage), $serializer);
        } elseif ($linkage !== null) {
            $relationship->setData($linkage->data, $serializer);
        } elseif ($this->shouldDeferLinkage($model, $resolver)) {
            $relationship
                ->setDataAsCallable(fn(): mixed => $this->relatedValue($model, $request, $this->state->name), $serializer)
                ->omitDataWhenNotIncluded();
        } else {
            $relationship->setData($this->relatedValue($model, $request, $this->state->name), $serializer);
        }

        // Convention links, the relationship-meta hook (its first consumer is the
        // countable `meta.total` — so a countable polymorphic to-many
        // named in `?withCount` renders its cardinality), identifier meta, and the
        // Relationship-Queries pagination links — the shared to-many tail.
        $this->finalizeToMany($relationship, $model, $request, $resolver);

        return $relationship;
    }

    /**
     * A relation the data layer writes from a {@see \haddowg\JsonApi\Collection\LinkRows\LinkRowWritePlan}
     * ({@see writesLinkRows()}) holds its link rows on the parent, so the default write
     * leaves the parent as it is rather than writing ids over them. A `fillUsing()` hook
     * still runs.
     */
    public function applyToMany(mixed $model, object $relationship, Mode $mode): mixed
    {
        return $this->writesLinkRows() ? $model : parent::applyToMany($model, $relationship, $mode);
    }

    protected function applyRelationship(mixed $model, object $relationship): mixed
    {
        return $this->writesLinkRows() ? $model : parent::applyRelationship($model, $relationship);
    }

    protected function shouldDeferLinkage(mixed $model, SerializerResolverInterface $resolver): bool
    {
        return !$this->storesIdentifiers() && parent::shouldDeferLinkage($model, $resolver);
    }

    /**
     * The members to render as the linkage: the host-supplied ones, or else the pairs
     * the parent stores, ordered by the relation's default sort over their rows, ties
     * broken as a declared row query breaks them. A member whose type has no registered
     * serializer is left out. A member with no supplied target is matched, only if the
     * relationship is included, against the relation's usual value on the parent, unless
     * that value is the link rows themselves. Each carries its `meta.pivot` and its
     * identifier meta.
     *
     * @return list<array{type: string, id: string, resource: SerializerInterface, target: \Closure(): mixed, meta: array<string, mixed>}>
     */
    private function storedMembers(
        mixed $model,
        JsonApiRequestInterface $request,
        SerializerResolverInterface $resolver,
        ?RelationshipLinkage $linkage,
    ): array {
        if ($linkage !== null) {
            $members = $this->suppliedMembers($model, $linkage);
        } else {
            $members = $this->identifiedMembers($model, $request);
            $order = RelationSorts::ownDefault($this);
            if ($this->queriedBy === null && ($order !== [] || $this->linkRowFields !== null)) {
                $members = (new InMemoryLinkRows())->apply($members, new LinkRowQuery($order, fields: $this->linkRowFields))->items;
            }
        }

        $onParent = null;
        $readParent = function () use (&$onParent, $model, $request): array {
            if ($onParent === null) {
                $value = $this->linkRowFields === null && $this->queriedBy === null ? $this->relatedValue($model, $request, $this->state->name) : [];
                $onParent = [];
                foreach (\is_iterable($value) ? $value : [] as $object) {
                    if (\is_object($object)) {
                        $onParent[] = $object;
                    }
                }
            }

            return $onParent;
        };

        $outputTimezone = $resolver instanceof ProvidesOutputTimezoneInterface ? $resolver->outputTimezone() : null;
        $identifierMeta = $this->relationState->identifierMetaResolver;

        $stored = [];
        foreach ($members as $member) {
            if (!$resolver->hasSerializerFor($member->type)) {
                continue;
            }

            $serializer = $resolver->serializerFor($member->type);
            $id = StoredPair::wireId($serializer, $member->type, $member->id, $resolver);
            $target = $member->target;
            $pivot = $this->pivotFields === [] ? null : $this->pivotValues($member, $model, $request, $outputTimezone);
            // A request hiding every pivot field still renders `pivot`, as an object.
            $meta = $pivot === null ? [] : ['pivot' => $pivot === [] ? new \stdClass() : $pivot];
            if ($identifierMeta !== null) {
                $meta = [...$meta, ...$identifierMeta($model, $member, $request)];
            }
            $stored[] = [
                'type' => $member->type,
                'id' => $id,
                'resource' => $serializer,
                'target' => $target !== null
                    ? static fn(): object => $target
                    : static function () use ($readParent, $serializer, $member, $id): ?object {
                        foreach ($readParent() as $object) {
                            if ($serializer->getType($object) === $member->type && $serializer->getId($object) === $id) {
                                return $object;
                            }
                        }

                        return null;
                    },
                'meta' => $meta,
            ];
        }

        return $stored;
    }

    /**
     * @return list<IdentifiedMember>
     */
    private function suppliedMembers(mixed $model, RelationshipLinkage $linkage): array
    {
        $members = [];
        foreach (\is_iterable($linkage->data) ? $linkage->data : [] as $member) {
            if (!$member instanceof IdentifiedMember) {
                throw new \LogicException(\sprintf(
                    'The linkage supplied for MorphToMany relation "%s", which stores its identifiers, must list %s values; got %s.',
                    $this->state->name,
                    IdentifiedMember::class,
                    \get_debug_type($member),
                ));
            }

            $this->assertDeclared($model, $member->type);
            $this->assertRow($member, $model);
            $members[] = $member;
        }

        return $members;
    }

    /**
     * @return list<IdentifiedMember>
     */
    private function rowMembers(mixed $model, JsonApiRequestInterface $request, LinkRowFields $fields): array
    {
        $rows = $this->relatedValue($model, $request, $this->state->name);
        if ($rows === null) {
            return [];
        }

        if (!\is_iterable($rows)) {
            throw new \LogicException(\sprintf(
                'MorphToMany relation "%s", declared with identifiedByRows(), reads its link rows as its value on the parent, which is %s on a parent of type %s; it must be iterable. Point storedAs() or extractUsing() at the parent\'s link rows.',
                $this->state->name,
                \get_debug_type($rows),
                \get_debug_type($model),
            ));
        }

        $members = [];
        $seen = [];
        foreach ($rows as $row) {
            $member = $fields->member($row);
            if ($member === null) {
                continue;
            }

            $key = $member->type . "\0" . $member->id;
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $members[] = $member;
            }
        }

        return $members;
    }

    private function assertDeclared(mixed $model, string $type): void
    {
        if (!\in_array($type, $this->relationState->relatedTypes, true)) {
            throw new \LogicException(\sprintf(
                'MorphToMany relation "%s" on %s identified a member of type "%s", which it does not declare. Declared types: %s.',
                $this->state->name,
                StoredPair::declaringClass($this->identifiedBy ?? $this->queriedBy, $model),
                $type,
                \implode(', ', $this->relationState->relatedTypes),
            ));
        }
    }

    /**
     * A member of a relation whose pivot fields are stored must carry the row they are
     * read from.
     */
    private function assertRow(IdentifiedMember $member, mixed $model): void
    {
        if ($member->row !== null || $this->storedPivotFields() === []) {
            return;
        }

        throw new \LogicException(\sprintf(
            'MorphToMany relation "%s" on %s declares stored pivot fields, so each member must carry the link row they are read from; the "%s" member "%s" has none. Return [type, id, row] from identifiedBy(), or pass the row to IdentifiedMember.',
            $this->state->name,
            StoredPair::declaringClass($this->identifiedBy ?? $this->queriedBy, $model),
            $member->type,
            (string) $member->id,
        ));
    }

    private function malformed(mixed $model, mixed $value): \LogicException
    {
        return new \LogicException(\sprintf(
            'The identifiedBy() closure of MorphToMany relation "%s" on %s returned %s; it must return a list of [type, id] pairs or [type, id, row] triples.',
            $this->state->name,
            StoredPair::declaringClass($this->identifiedBy ?? $this->queriedBy, $model),
            \get_debug_type($value),
        ));
    }
}
