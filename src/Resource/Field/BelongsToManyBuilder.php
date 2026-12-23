<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Resource\Field;

/**
 * The mutable **relation builder** for a pivot-backed {@see BelongsToMany} to-many
 * relationship. Adds the **pivot-field declarations** ({@see fields()}) and the
 * association-entity override ({@see through()}) on top of the {@see HasManyBuilder}
 * surface; {@see build()} freezes it — with its built pivot fields — into a readonly
 * {@see BelongsToMany} value object.
 */
final class BelongsToManyBuilder extends HasManyBuilder
{
    use DeclaresPivotFields;

    private ?string $inverseOf = null;

    /**
     * Whether `storedAs()` was called, which an inverse refuses even when it names the
     * relation's own name.
     */
    private bool $namesStorage = false;

    /**
     * Makes this relation the inverse of `$relation`, a `MorphToMany` of the related type
     * declared with {@see MorphToManyBuilder::identifiedByRows()}: it lists the resources
     * whose link rows point at this one.
     *
     *     // On playlists
     *     MorphToMany::make('items', ['tracks', 'episodes'])
     *         ->through(PlaylistItem::class)
     *         ->identifiedByRows(owner: 'playlist', type: 'itemType', id: 'itemId')
     *         ->fields(Integer::make('position'))
     *
     *     // On tracks
     *     BelongsToMany::make('playlists', 'playlists')->inverseOf('items')
     *
     * It reads the link-row class, the owner, type and id fields, the type map, whether the
     * rows hold alternate keys, the pivot fields and the pivot filters from that relation,
     * so declaring any of them here fails the build. It is always read-only: a client writes
     * the rows through the relation it names, so any write option fails the build too. That
     * relation's default order and position don't apply; declare a {@see defaultSort()},
     * which may name an inherited pivot field.
     *
     * {@see \haddowg\JsonApi\Serializer\RelationInverseValidator} checks at warm-up that
     * the related type is registered on the server and declares such a relation, listing this
     * type among its members, and that what restricts reading it is decided here too.
     *
     * @return static
     */
    public function inverseOf(string $relation): static
    {
        if ($relation === '') {
            throw new \InvalidArgumentException(\sprintf('Relation "%s" must name the relation of its related type it is the inverse of.', $this->name));
        }

        $this->inverseOf = $relation;

        return $this;
    }

    public function storedAs(string $column): static
    {
        $this->namesStorage = true;

        return parent::storedAs($column);
    }

    /**
     * Positions the members by the stored `Integer` pivot field `$field`. A replace
     * writes each member's position from its index in the linkage, an add appends new
     * members after the highest position, and a remove leaves gaps. The field becomes
     * read-only to clients and the relation's default read order, ascending, unless it
     * declares a {@see defaultSort()}. A field that isn't a declared, stored `Integer`
     * pivot field fails the build.
     *
     * @return static
     */
    public function positionedBy(string $field): static
    {
        return $this->positionMembersBy($field);
    }

    /**
     * A pivot relation's members live in its join rows, so it takes no foreign key.
     *
     * @return static
     */
    protected function readThroughForeignKey(?string $foreignKey): static
    {
        if ($foreignKey !== null) {
            throw new \InvalidArgumentException(\sprintf(
                'Relation "%s" is a BelongsToMany, whose members live in its pivot rows, so it takes no foreign key. Use HasMany::make() to read the members through a foreign key on the related type.',
                $this->name,
            ));
        }

        return $this;
    }

    public function build(): BelongsToMany
    {
        if ($this->inverseOf !== null) {
            $this->guardInverse($this->inverseOf);

            $readOnly = clone $this;
            $readOnly->readOnlyOnCreate = true;
            $readOnly->readOnlyOnUpdate = true;

            return new BelongsToMany($readOnly->fieldState(), $readOnly->relationState(), inverseOf: $this->inverseOf);
        }

        return new BelongsToMany($this->fieldState(), $this->relationState(), $this->positionedPivotFields(), $this->pivotThrough, $this->pivotParentSide, $this->pivotRelatedSide);
    }

    /**
     * Refuses what an inverse reads from its forward relation, and every write option.
     *
     * @throws \LogicException
     */
    private function guardInverse(string $forward): void
    {
        $owner = $this->relatedTypes[0];

        $repeated = match (true) {
            $this->pivotThrough !== null => 'through()',
            $this->pivotFields !== [] || $this->pivotAdditional !== null => 'fields()',
            $this->positionField !== null => 'positionedBy()',
            $this->extractUsing !== null => $this->column === null ? 'computedUsing()' : 'extractUsing()',
            $this->column === null => 'computed()',
            $this->namesStorage => 'storedAs()',
            default => null,
        };
        if ($repeated !== null) {
            throw new \LogicException(\sprintf(
                'Relation "%1$s" declares inverseOf("%2$s") and %3$s. An inverse reads its link rows, their pivot fields and where they are stored from the relation "%2$s" on type "%4$s". Remove %3$s, and change that relation if the rows differ.',
                $this->name,
                $forward,
                $repeated,
                $owner,
            ));
        }

        $write = match (true) {
            $this->fillUsing !== null => 'fillUsing()',
            $this->readOnlyOnCreate && $this->readOnlyOnUpdate,
            $this->readOnlyOnCreateWhen !== null && $this->readOnlyOnUpdateWhen !== null => 'readOnly()',
            $this->readOnlyOnCreate, $this->readOnlyOnCreateWhen !== null => 'readOnlyOnCreate()',
            $this->readOnlyOnUpdate, $this->readOnlyOnUpdateWhen !== null => 'readOnlyOnUpdate()',
            $this->writeOnly, $this->writeOnlyWhen !== null => 'writeOnly()',
            !$this->allowsReplace, $this->cannotReplaceWhen !== null => 'cannotReplace()',
            !$this->allowsAdd, $this->cannotAddWhen !== null => 'cannotAdd()',
            !$this->allowsRemove, $this->cannotRemoveWhen !== null => 'cannotRemove()',
            !$this->allowsMembershipChange, $this->cannotChangeMembershipWhen !== null => 'cannotChangeMembership()',
            $this->constraints !== [] => \sprintf('the %s constraint', (new \ReflectionClass($this->constraints[0]))->getShortName()),
            $this->securityMutate !== null => 'security(mutate:)',
            $this->writeDescription !== null => 'describedAsOnWrite()',
            default => null,
        };
        if ($write !== null) {
            throw new \LogicException(\sprintf(
                'Relation "%1$s" declares inverseOf("%2$s") and %3$s. An inverse is always read-only, so it takes no write option. Remove %3$s; clients write the rows through the relation "%2$s" on type "%4$s".',
                $this->name,
                $forward,
                $write,
                $owner,
            ));
        }
    }
}
