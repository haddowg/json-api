<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Resource\Field;

use haddowg\JsonApi\Collection\LinkRows\LinkRowQuery;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\Filter\FilterMatcher;
use haddowg\JsonApi\Resource\SerializerResolverInterface;
use haddowg\JsonApi\Schema\Relationship\AbstractRelationship;

/**
 * A pivot-backed to-many relationship (`belongsToMany`) — the built, readonly value
 * object the engine walks. Same serialization and constraint surface as
 * {@see HasMany}, plus **pivot-field declarations**: the fields of the join
 * (association) table, declared as real {@see FieldInterface} definitions — the same
 * field DSL used for attributes (`Integer`, `Str`, `DateTime`, …) with their
 * constraints, casts and read-only / context behaviour. Authors declare one with
 * {@see make()}, which returns a mutable {@see BelongsToManyBuilder}.
 *
 * One declaration drives every pivot concern: render (the field's value cast),
 * filter / sort (its name + column), and **write / validate** (its constraints
 * resolved by create/update context, and its {@see FieldInterface::isReadOnly()}
 * writability). Core carries the declarations and exposes them; it never writes
 * the join row itself — the Symfony bundle's Doctrine adapter owns that storage,
 * reading the field definitions back to validate the linkage `meta` and persist
 * the association entity.
 *
 * A pivot field may also be **computed** ({@see isComputedPivotField()}): declared with
 * `computed()` or `computedUsing()`, it has no column and its value comes from its hook. A
 * computed field is never written, and a relation whose pivot fields are all computed
 * needs no stored pivot at all ({@see storedPivotFields()}). A stored field with an
 * `extractUsing()` hook stays stored and writable and is read through the hook. Either way
 * the hook receives a {@see PivotEdge} rather than a join row ({@see hookedPivotValues()}).
 *
 * Declared with {@see BelongsToManyBuilder::inverseOf()}, the relation is an **inverse**: a
 * read-only list of the owners whose link rows point at this resource, reading everything
 * about those rows from the owner type's {@see MorphToMany}. A server's Resource hands it out
 * bound to that relation, with its pivot fields, pivot filters and `through()` class, and
 * {@see inverseLinkRows()} says how its rows match. An unbound one reports no pivot.
 */
final readonly class BelongsToMany extends HasMany implements EdgePivotRelationInterface
{
    use ReadsPivotFields {
        writablePivotFields as private fieldsWritableTo;
    }

    /**
     * @param array<string, FieldInterface> $pivotFields the declared pivot fields, keyed by field name (declaration order preserved)
     */
    public function __construct(
        FieldState $state,
        RelationState $relationState,
        private array $pivotFields = [],
        private ?string $pivotThrough = null,
        private ?string $pivotParentSide = null,
        private ?string $pivotRelatedSide = null,
        private ?string $inverseOf = null,
        private ?InverseLinkRows $inverseLinkRows = null,
    ) {
        parent::__construct($state, $relationState);
    }

    /**
     * Whether the relation was declared with {@see BelongsToManyBuilder::inverseOf()}.
     */
    public function isInverse(): bool
    {
        return $this->inverseOf !== null;
    }

    /**
     * The name of the related type's relation this one is the inverse of, or `null` when it
     * is not an inverse.
     */
    public function inverseOf(): ?string
    {
        return $this->inverseOf;
    }

    /**
     * Whether an inverse knows its forward relation. Always `true` for a relation that is
     * not an inverse.
     */
    public function isBound(): bool
    {
        return $this->inverseOf === null || $this->inverseLinkRows !== null;
    }

    /**
     * The link rows an inverse reads, or `null` for a relation that is not an inverse, whose
     * members its own pivot rows hold.
     *
     * @throws \LogicException when the inverse is not bound to its forward relation
     */
    public function inverseLinkRows(): ?InverseLinkRows
    {
        if (!$this->isBound()) {
            throw $this->unbound();
        }

        return $this->inverseLinkRows;
    }

    /**
     * This inverse bound to the forward relation `$rows` names: a copy with that relation's
     * pivot fields and link-row class, and its pivot filters behind any of its own with the
     * same key. The position field and default order stay behind, since an order of members
     * within one owner says nothing about a list of owners.
     *
     * @internal
     */
    public function boundTo(InverseLinkRows $rows): self
    {
        $inherited = [];
        foreach ($rows->forward->pivotFields() as $field) {
            $inherited[$field->name()] = $field;
        }

        return new self(
            $this->state,
            $this->relationState->with([
                'pivotAdditional' => $rows->forward->pivotAdditionalProperties(),
                'relationFilters' => FilterMatcher::merge(LinkRowQuery::filters($rows->forward), $this->allFilters()),
            ]),
            $inherited,
            $rows->through(),
            null,
            $rows->ownerField(),
            $this->inverseOf,
            $rows,
        );
    }

    /**
     * An inverse is never written, so no field of its rows is.
     */
    public function writablePivotFields(bool $creating): array
    {
        return $this->isInverse() ? [] : $this->fieldsWritableTo($creating);
    }

    public function buildRelationship(
        mixed $model,
        JsonApiRequestInterface $request,
        SerializerResolverInterface $resolver,
    ): AbstractRelationship {
        if (!$this->isBound()) {
            throw $this->unbound();
        }

        return parent::buildRelationship($model, $request, $resolver);
    }

    protected function rendersInversePivot(): bool
    {
        return $this->isInverse();
    }

    /**
     * An inverse's members are on no parent, whatever member the parent has under its name.
     */
    protected function relatedValue(mixed $model, JsonApiRequestInterface $request, string $name): mixed
    {
        if ($this->isInverse()) {
            throw new \LogicException(\sprintf(
                'Relation "%s" is the inverse of "%s" on type "%s", so its members come from that relation\'s link rows and not from the parent. The data layer must supply them, through the server\'s relationship linkage or its own query.',
                $this->name(),
                $this->inverseOf,
                $this->relatedTypes()[0],
            ));
        }

        return parent::relatedValue($model, $request, $name);
    }

    /**
     * An inverse is never loaded on its parent, so a lazy one always waits for its linkage.
     */
    protected function shouldDeferLinkage(mixed $model, SerializerResolverInterface $resolver): bool
    {
        if ($this->isInverse()) {
            return $this->relationState->dataOnlyWhenLoaded && $this->relationState->includesLinks;
        }

        return parent::shouldDeferLinkage($model, $resolver);
    }

    private function unbound(): \LogicException
    {
        return new \LogicException(\sprintf(
            'Relation "%s" is the inverse of "%s" on type "%s", but is not bound to it. Read it from a Resource its server hands out, or pass it through Server::bindRelations(). RelationInverseValidator says why a server can\'t bind it.',
            $this->name(),
            $this->inverseOf,
            $this->relatedTypes()[0],
        ));
    }

    /**
     * The property or association of the {@see pivotThrough()} class pointing back at
     * the parent, as `through(parent:)` names it, or `null` when the adapter finds it.
     */
    public function pivotParentSide(): ?string
    {
        return $this->pivotParentSide;
    }

    /**
     * The property or association of the {@see pivotThrough()} class pointing at the
     * member, as `through(related:)` names it, or `null` when the adapter finds it.
     */
    public function pivotRelatedSide(): ?string
    {
        return $this->pivotRelatedSide;
    }

    /**
     * Declares a pivot-backed to-many relation to `$type`. Its members live in the pivot
     * rows, so `$foreignKey` must stay `null`; it is there only because `HasMany::make()`
     * takes one.
     *
     * @throws \InvalidArgumentException when a foreign key is given
     */
    public static function make(string $name, string $type, ?string $foreignKey = null): BelongsToManyBuilder
    {
        return BelongsToManyBuilder::make($name, $type, $foreignKey);
    }
}
