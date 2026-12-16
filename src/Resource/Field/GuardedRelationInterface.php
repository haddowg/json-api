<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Resource\Field;

/**
 * A relation that says which of its mutation guards rest on a predicate of their own,
 * apart from a `readOnly(when:)`. A write of a whole resource skips a relation that is
 * read-only for the request before any guard runs, so there only the guard's own
 * predicate can refuse. Every core relation implements it; a relation that does not is
 * read through {@see ConditionalRelationInterface::hasMutationPredicate()}, which counts
 * the read-only predicate too.
 */
interface GuardedRelationInterface extends RelationInterface
{
    /**
     * Whether a guard predicate can refuse a mutation in `$mode` that the unconditional
     * flags permit: the mode's own `cannotReplace(when:)`, `cannotAdd(when:)` or
     * `cannotRemove(when:)`, or a `cannotChangeMembership(when:)` for an addition or a
     * removal.
     */
    public function hasGuardPredicate(Mode $mode): bool;
}
