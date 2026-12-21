<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Resource\Field;

use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\Field\Internal\IdentifiedLinkage;
use haddowg\JsonApi\Resource\Field\Internal\StoredPair;
use haddowg\JsonApi\Resource\Field\Internal\ToOneTarget;
use haddowg\JsonApi\Resource\SerializerResolverInterface;
use haddowg\JsonApi\Schema\Relationship\AbstractRelationship;
use haddowg\JsonApi\Schema\Relationship\IdentifiedMember;
use haddowg\JsonApi\Schema\Relationship\ToOneRelationshipLinkage;
use haddowg\JsonApi\Serializer\SerializerInterface;

/**
 * A polymorphic to-one relationship (`morphTo`): the related resource may be one
 * of several declared types, passed as the mandatory list to {@see make()}; the
 * related object's serializer is resolved at runtime by its own `getType()` — the
 * built, readonly value object the engine walks. Authors declare one with
 * {@see make()}, which returns a mutable {@see MorphToBuilder}.
 *
 * Declared with {@see MorphToBuilder::identifiedBy()}, the relation reads its
 * target's `[type, id]` off the parent instead, so its linkage never loads the
 * target, and with {@see MorphToBuilder::identifiedByColumns()} it reads them from two
 * declared fields a data layer can query. {@see storedIdentifiers()} gives a host the pairs of many parents grouped
 * by type, to load each type's targets in one query.
 */
final readonly class MorphTo extends AbstractRelationValue implements PolymorphicRelationInterface, StoresIdentifiersInterface
{
    /**
     * @param (\Closure(mixed, JsonApiRequestInterface): mixed)|null $identifiedBy validated per call, since nothing checks a closure's return type
     */
    public function __construct(
        FieldState $state,
        RelationState $relationState,
        private ?\Closure $identifiedBy = null,
        private ?MorphColumns $columns = null,
        private bool $storesAlternateKeys = false,
    ) {
        parent::__construct($state, $relationState);
    }

    /**
     * @param non-empty-list<string> $types
     */
    public static function make(string $name, array $types): MorphToBuilder
    {
        return MorphToBuilder::make($name, $types);
    }

    public function isToMany(): bool
    {
        return false;
    }

    /**
     * Whether the relation was declared with {@see MorphToBuilder::identifiedBy()}, so
     * its target's identifier is read off the parent.
     */
    public function storesIdentifiers(): bool
    {
        return $this->identifiedBy !== null;
    }

    /**
     * Whether the stored pairs hold each target's alternate key, as
     * {@see MorphToBuilder::storesAlternateKeys()} declares. Otherwise a pair holds the
     * target's primary key, which a data layer translates to the wire id of a type whose
     * `Id` reads an alternate key.
     */
    public function storesAlternateKeys(): bool
    {
        return $this->storesAlternateKeys;
    }

    /**
     * The parent fields holding the target's stored type and id, when the relation was
     * declared with {@see MorphToBuilder::identifiedByColumns()}, so a data layer can
     * compare them in a query. `null` for a relation identified by a closure, or not at
     * all.
     */
    public function identifierColumns(): ?MorphColumns
    {
        return $this->columns;
    }

    /**
     * The target's `[type, id]` as the parent stores it, or `null` when the relation is
     * empty. The id is the target's primary key, or its alternate key when
     * {@see storesAlternateKeys()}, in its stored form or as a wire id. Core can't tell a
     * primary key from an alternate key, so a data layer translates a primary key to the
     * alternate key of a type whose `Id` reads one before the pair renders.
     *
     * @return array{0: string, 1: string|int}|null
     *
     * @throws \LogicException when the relation stores no identifiers, or the pair is
     *                         malformed or names a type the relation does not declare
     */
    public function storedIdentifier(mixed $model, JsonApiRequestInterface $request): ?array
    {
        if ($this->identifiedBy === null) {
            throw new \LogicException(\sprintf('MorphTo relation "%s" was not declared with identifiedBy(), so it stores no identifiers.', $this->state->name));
        }

        $pair = ($this->identifiedBy)($model, $request);
        if ($pair === null) {
            return null;
        }

        if (!StoredPair::isPair($pair)) {
            throw new \LogicException(\sprintf(
                'The identifiedBy() closure of MorphTo relation "%s" on %s returned %s; it must return [type, id] or null.',
                $this->state->name,
                StoredPair::declaringClass($this->identifiedBy, $model),
                \get_debug_type($pair),
            ));
        }

        if (!\in_array($pair[0], $this->relationState->relatedTypes, true)) {
            throw new \LogicException(\sprintf(
                'MorphTo relation "%s" on %s identified a target of type "%s", which it does not declare. Declared types: %s.',
                $this->state->name,
                StoredPair::declaringClass($this->identifiedBy, $model),
                $pair[0],
                \implode(', ', $this->relationState->relatedTypes),
            ));
        }

        return $pair;
    }

    /**
     * The stored target ids of every model in `$models`, grouped by type in declared
     * order, each type's ids deduplicated in first-seen order and empty types left
     * out. Ids are as {@see storedIdentifier()} returns them, ready for one `IN (...)`
     * query per type. An empty relation contributes nothing.
     *
     * @param iterable<mixed> $models
     *
     * @return array<string, non-empty-list<string|int>>
     *
     * @throws \LogicException as {@see storedIdentifier()} does
     */
    public function storedIdentifiers(iterable $models, JsonApiRequestInterface $request): array
    {
        $seen = [];
        foreach ($models as $model) {
            $pair = $this->storedIdentifier($model, $request);
            if ($pair !== null) {
                $seen[$pair[0]][(string) $pair[1]] ??= $pair[1];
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
     * An identified relation renders its linkage from the stored pair, which needs no
     * load, so its policy is never load-aware.
     */
    public function emitsDataOnlyWhenLoaded(): bool
    {
        return $this->identifiedBy === null && parent::emitsDataOnlyWhenLoaded();
    }

    public function buildRelationship(
        mixed $model,
        JsonApiRequestInterface $request,
        SerializerResolverInterface $resolver,
    ): AbstractRelationship {
        $relationship = \haddowg\JsonApi\Schema\Relationship\ToOneRelationship::create();
        if (!$this->isReadableFor($model, $request, $resolver)) {
            return $this->withheld($relationship);
        }
        $relationship->setUnionMembers(fn(): array => \haddowg\JsonApi\Serializer\PolymorphicSerializer::forRelation($this, $resolver)->members());

        // A polymorphic relation resolves the serializer from the related
        // object's own type, so it must read the related value. Under the
        // load-aware policy, defer that read (and the data member) unless the
        // relationship is included — see AbstractRelationValue::shouldDeferLinkage().
        if ($this->shouldDeferLinkage($model, $resolver)) {
            $deferredSerializer = $this->firstResolvableSerializer($resolver);

            if ($deferredSerializer !== null) {
                $relationship
                    ->setDataAsCallable(fn(): mixed => ToOneTarget::read($this, $model, $request, $resolver), $deferredSerializer)
                    ->omitDataWhenNotIncluded();
            }
        } else {
            $supplied = ToOneTarget::supplied($this, $model, $request, $resolver);
            if ($this->identifiedBy !== null) {
                $this->bindStoredIdentifier($relationship, $model, $request, $resolver, $supplied);
                $this->finalizeToOne($relationship, $model, $request);

                return $relationship;
            }

            if ($supplied?->member !== null) {
                $this->bindIdentifiedTarget($relationship, $supplied->member, $model, $request, $resolver);
                $this->finalizeToOne($relationship, $model, $request);

                return $relationship;
            }

            $related = $supplied !== null ? $supplied->target : $this->relatedValue($model, $request, $this->state->name);
            // Resolve the serializer for whichever declared type reports the
            // related object's own type (the shared per-relation rule).
            $serializer = $related !== null ? $this->resolveSerializer($related, $resolver) : null;
            if ($serializer !== null) {
                $relationship->setData($related, $serializer);
            } elseif ($supplied !== null) {
                // A host-supplied none (or a target of no declared type) renders
                // `data: null`, which needs a serializer bound to the relationship.
                $fallback = $this->firstResolvableSerializer($resolver);
                if ($fallback !== null) {
                    $relationship->setData(null, $fallback);
                }
            }
        }

        $this->finalizeToOne($relationship, $model, $request);

        return $relationship;
    }

    protected function shouldDeferLinkage(mixed $model, SerializerResolverInterface $resolver): bool
    {
        return $this->identifiedBy === null && parent::shouldDeferLinkage($model, $resolver);
    }

    /**
     * Binds the stored pair as the linkage, with the pair type's serializer for the
     * target as well, since a class serving several types can't say which it is. The
     * target is the host-supplied one, or else read off the parent only if the
     * relationship is included. A supplied none empties the relation, and a supplied
     * {@see IdentifiedMember} replaces the pair.
     */
    private function bindStoredIdentifier(
        AbstractRelationship $relationship,
        mixed $model,
        JsonApiRequestInterface $request,
        SerializerResolverInterface $resolver,
        ?ToOneRelationshipLinkage $supplied,
    ): void {
        $member = $supplied?->member;
        if ($member !== null) {
            IdentifiedLinkage::serializer($this, $member, $resolver);
        }
        $pair = match (true) {
            $member !== null => [$member->type, $member->id],
            $supplied !== null && $supplied->target === null => null,
            default => $this->storedIdentifier($model, $request),
        };
        if ($pair === null) {
            $fallback = $this->firstResolvableSerializer($resolver);
            if ($fallback !== null) {
                $relationship->setData(null, $fallback);
            }

            return;
        }

        [$type, $id] = $pair;
        if (!$resolver->hasSerializerFor($type)) {
            // A supplied member of an unserializable type renders as none, as it does on
            // any other relation.
            $fallback = $member !== null ? $this->firstResolvableSerializer($resolver) : null;
            if ($fallback !== null) {
                $relationship->setData(null, $fallback);
            }

            return;
        }

        $serializer = $resolver->serializerFor($type);
        $relationship->setStoredIdentifier(
            $type,
            StoredPair::wireId($serializer, $type, $id, $resolver),
            $supplied !== null && ($member === null || $member->target !== null) ? static fn(): mixed => $supplied->target : fn(): mixed => $this->relatedValue($model, $request, $this->state->name),
            $serializer,
            $member ?? new IdentifiedMember($type, $id, $supplied !== null && \is_object($supplied->target) ? $supplied->target : null),
        );
    }

    private function firstResolvableSerializer(SerializerResolverInterface $resolver): ?SerializerInterface
    {
        foreach ($this->relationState->relatedTypes as $type) {
            if ($resolver->hasSerializerFor($type)) {
                return $resolver->serializerFor($type);
            }
        }

        return null;
    }
}
