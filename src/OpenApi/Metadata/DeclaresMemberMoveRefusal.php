<?php

declare(strict_types=1);

namespace haddowg\JsonApi\OpenApi\Metadata;

/**
 * Relation metadata that says whether a write through the relation can be refused with
 * `MEMBER_MOVE_PROHIBITED`: each member has one parent, so naming a member of another
 * parent moves it, and the member type's relationship back to its parent refuses
 * replacement, outright or by a predicate.
 *
 * A separate, opt-in contract rather than a method on {@see RelationMetadataInterface}.
 * Metadata that doesn't implement it describes a relation that never refuses a move, so
 * the document offers the code only where an adapter says its data layer raises it.
 */
interface DeclaresMemberMoveRefusal extends RelationMetadataInterface
{
    /**
     * Whether a write naming a member under a new parent can be refused, because the
     * member's own to-one to its parent is `cannotReplace()` or `cannotReplace(when:)`.
     */
    public function canRefuseMemberMove(): bool;
}
