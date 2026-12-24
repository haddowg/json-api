<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Serializer;

use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\Internal\InverseBinding;
use haddowg\JsonApi\Resource\Field\MorphToMany;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Resource\Internal\RegisteredResource;
use haddowg\JsonApi\Resource\SerializerResolverInterface;

/**
 * Validates the relations a resource type declares with `inverseOf()` **at boot / container
 * warm-up**, so an inverse nothing can back fails at `cache:clear` or deploy instead of as a
 * 500 on the first read of the relation.
 *
 * The forward relation is looked up on the server `$resolver` serves, so each server checks
 * its own. It must be a `MorphToMany` declared with `identifiedByRows()` that lists the
 * inverse's type among its members.
 *
 * The inverse doesn't inherit what restricts reading the forward relation, since that is
 * decided for an owner and this one for a member. When the forward relation has an enforced
 * read permission, the inverse must declare its own `security(read:)`. When it is hidden,
 * write-only, or either by a predicate, the inverse must declare `security(read:)` or
 * `hidden()`. An enforced permission is a `security(read:)` expression or ability; a host
 * whose authorization layer also takes one from elsewhere, such as a policy method, says so
 * through `$enforced`.
 *
 * A host invokes it once per type per server, before the {@see RelationOrderValidator}.
 */
final class RelationInverseValidator
{
    /**
     * @param (\Closure(string, RelationInterface): bool)|null $enforced whether the host enforces a read permission on a relation, given the type declaring it, that its `security(read:)` doesn't show
     */
    public function __construct(
        private readonly SerializerResolverInterface $resolver,
        private readonly ?\Closure $enforced = null,
    ) {}

    /**
     * Validates every inverse relation the Resource of `$type` declares, whether or not
     * `$serializer` is that Resource. A type with no Resource declares none here; pass its
     * relations to {@see validateRelations()}.
     *
     * @throws \LogicException when an inverse can't be backed, or restricts reading less than its forward relation does without saying so
     */
    public function validate(string $type, SerializerInterface $serializer): void
    {
        $this->validateRelations($type, RegisteredResource::of($serializer, $type, $this->resolver)?->allFields() ?? []);
    }

    /**
     * Validates every inverse among `$relations`, declared for `$type`.
     *
     * @param iterable<\haddowg\JsonApi\Resource\Field\FieldInterface> $relations
     *
     * @throws \LogicException as {@see validate()} does
     */
    public function validateRelations(string $type, iterable $relations): void
    {
        foreach ($relations as $relation) {
            if ($relation instanceof BelongsToMany && $relation->isInverse()) {
                $forward = $this->backing($type, $relation);
                $this->guardPermission($type, $relation, $forward);
                $this->guardHidden($type, $relation, $forward);
            }
        }
    }

    private function backing(string $type, BelongsToMany $relation): MorphToMany
    {
        $name = $relation->inverseOf();
        $ownerType = $relation->relatedTypes()[0];
        if (!$this->resolver->hasSerializerFor($ownerType)) {
            throw new \LogicException(\sprintf(
                'Relation "%1$s" on resource type "%2$s" is the inverse of "%3$s" on type "%4$s", but "%4$s" is not registered on this server, so nothing says which of its resources a caller may see. Register "%4$s" on the server, or give the server a resource for "%2$s" that doesn\'t declare "%1$s".',
                $relation->name(),
                $type,
                $name,
                $ownerType,
            ));
        }

        $forward = InverseBinding::forward($relation, $this->resolver);
        if ($forward === null) {
            throw new \LogicException(\sprintf(
                'Relation "%1$s" on resource type "%2$s" is the inverse of "%3$s" on type "%4$s", but "%4$s" declares no relation of that name on this server. Name the relation of "%4$s" whose link rows point at "%2$s", or give the server a resource for "%2$s" that doesn\'t declare "%1$s".',
                $relation->name(),
                $type,
                $name,
                $ownerType,
            ));
        }

        if (!$forward instanceof MorphToMany || $forward->linkRowFields() === null) {
            throw new \LogicException(\sprintf(
                'Relation "%s" on resource type "%s" is the inverse of "%s" on type "%s", but that relation is not a MorphToMany declared with identifiedByRows(), so its link rows have no declared fields to match. Declare it with identifiedByRows(), naming the rows\' owner, type and id fields.',
                $relation->name(),
                $type,
                $name,
                $ownerType,
            ));
        }

        if (!\in_array($type, $forward->relatedTypes(), true)) {
            throw new \LogicException(\sprintf(
                'Relation "%1$s" on resource type "%2$s" is the inverse of "%3$s" on type "%4$s", but that relation doesn\'t declare "%2$s" as a member type. It declares: %5$s. Add "%2$s" to it, or remove the inverse.',
                $relation->name(),
                $type,
                $name,
                $ownerType,
                \implode(', ', $forward->relatedTypes()),
            ));
        }

        return $forward;
    }

    private function guardPermission(string $type, BelongsToMany $relation, MorphToMany $forward): void
    {
        $ownerType = $relation->relatedTypes()[0];
        if ($relation->securityRead() !== null) {
            return;
        }
        if (!\is_string($forward->securityRead()) && ($this->enforced === null || !($this->enforced)($ownerType, $forward))) {
            return;
        }

        throw new \LogicException(\sprintf(
            'Relation "%1$s" on resource type "%2$s" is the inverse of "%3$s" on type "%4$s", which has a read permission the inverse does not inherit: that one is checked against a "%4$s" resource and this one against a "%2$s". Declare security(read:) on "%1$s", with true or false when it needs no check of its own. A declared permission also replaces the check on listing "%4$s", so repeat that rule in it if it still applies. To hide only some "%4$s", use the type\'s scope.',
            $relation->name(),
            $type,
            $forward->name(),
            $ownerType,
        ));
    }

    private function guardHidden(string $type, BelongsToMany $relation, MorphToMany $forward): void
    {
        $withheld = match (true) {
            $forward->isHidden(), $forward->hasHiddenPredicate() => 'hidden',
            $forward->isWriteOnly(), $forward->hasWriteOnlyPredicate() => 'write-only',
            default => null,
        };
        if ($withheld === null || $relation->securityRead() !== null || $relation->isHidden() || $relation->hasHiddenPredicate()) {
            return;
        }

        $ownerType = $relation->relatedTypes()[0];

        throw new \LogicException(\sprintf(
            'Relation "%1$s" on resource type "%2$s" is the inverse of "%3$s" on type "%4$s", which is %5$s, so the inverse would show what that relation withholds. Declare security(read:), hidden() or hidden(when:) on "%1$s" to say who may see it. A declared permission also replaces the check on listing "%4$s", so repeat that rule in it if it still applies.',
            $relation->name(),
            $type,
            $forward->name(),
            $ownerType,
            $withheld,
        ));
    }
}
