<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Schema\Relationship;

/**
 * A related resource named by its type and id, which renders as linkage without the
 * resource being loaded. A relation declared with `identifiedBy()`,
 * `identifiedByColumns()`, `identifiedByRows()` or `queriedBy()` reads these from its
 * stored pairs. A host may supply them for any relation through its linkage seams: a
 * list of them as a {@see RelationshipLinkage}'s `data`, or one through
 * {@see ToOneRelationshipLinkage::identified()}.
 *
 * `$type` is a type the relation declares. `$id` is the value the type's `Id` reads,
 * which core renders through the type's id encoder, or the wire id itself. For a type
 * whose `Id` reads an alternate key, that is the alternate key. A stored pair holds the
 * primary key unless its relation declares `storesAlternateKeys()`, so a data layer
 * translates it before the pair renders (see `docs/ids.md`).
 *
 * `$target` is the object `included` renders, with the serializer of `$type`. Without
 * one, core looks in the relation's value on the parent for the object whose id matches
 * and whose type is `$type`: the one declared type whose serializer reports the object,
 * or, when several do because its class serves several of them, `$type` if it is among
 * them, since only the member can say which. Serializers whose `getType()` reports their
 * own type for any object can't tell objects apart, so there the member's or the stored
 * pair's type is trusted, and an object of another type with the same id can be taken for
 * it; one that overrides `getType()` to discriminate, by class for example, is protected.
 * A host should supply each member's target rather than rely on this lookup, as both
 * reference adapters do.
 *
 * - On a relation that stores pairs, a member whose object isn't there is left out of
 *   `included`, as a dangling pair is.
 * - On any other relation, core throws a `\LogicException` for a member
 *   whose object it needs and can't find: for `included`, for an `identifierMeta()`
 *   resolver, which receives the object there, for an `on()` hop, and for a type whose
 *   serializer reads its identifier meta off the object, one whose Resource overrides
 *   the deprecated `getMeta()`. A member carrying its target renders as the target
 *   itself does, with its id and its serializer's identifier meta. A member whose type's
 *   `Id` is computed or rendered by `serializeUsing()` must carry its target, since its
 *   id is no wire id.
 *
 * `$row` is the row the pair was read from, a link row or a pivot row, on a relation
 * that declares pivot fields: core renders the member's `meta.pivot` from it, on a
 * `BelongsToMany` as on a `MorphToMany`, and the in-memory link-row query filters and
 * sorts on it. A member with neither a row nor a target is refused when the relation
 * stores pivot fields; one with a target and no row leaves the pivot to its serializer.
 */
final readonly class IdentifiedMember
{
    public function __construct(
        public string $type,
        public string|int $id,
        public ?object $target = null,
        public mixed $row = null,
    ) {}

    /**
     * The member a stored `[type, id]` pair identifies, with its target when the host
     * loaded it and the link row it was read from when the relation has one.
     *
     * @param array{0: string, 1: string|int} $pair
     */
    public static function of(array $pair, ?object $target = null, mixed $row = null): self
    {
        return new self($pair[0], $pair[1], $target, $row);
    }

    /**
     * The same member with `$target` as the object `included` renders, keeping its row.
     */
    public function withTarget(?object $target): self
    {
        return new self($this->type, $this->id, $target, $this->row);
    }
}
