<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Resource\Field\Internal;

use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\MorphToMany;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Resource\Internal\RegisteredResource;
use haddowg\JsonApi\Resource\ProvidesOutputTimezoneInterface;
use haddowg\JsonApi\Resource\SerializerResolverInterface;
use haddowg\JsonApi\Schema\Relationship\IdentifiedMember;
use haddowg\JsonApi\Serializer\AbstractSerializer;
use haddowg\JsonApi\Serializer\SerializerInterface;

/**
 * Renders the {@see IdentifiedMember} values a host supplies for a relation that stores
 * no pairs of its own, so its linkage needs no related object.
 *
 * @internal
 */
final class IdentifiedLinkage
{
    /**
     * `$data` as a list when it is iterable, read once, so it can be inspected for members
     * and still rendered; anything else unchanged.
     */
    public static function listed(mixed $data): mixed
    {
        return $data instanceof \Traversable ? \iterator_to_array($data, false) : $data;
    }

    /**
     * The members `$data` lists, when it is a list of {@see IdentifiedMember} values, or
     * `null` when it holds none, so the related objects it holds render as usual. Pass an
     * iterable through {@see listed()} first.
     *
     * @return list<IdentifiedMember>|null
     *
     * @throws \LogicException when the list mixes members with anything else
     */
    public static function members(RelationInterface $relation, mixed $data): ?array
    {
        if (!\is_array($data)) {
            return null;
        }

        $members = [];
        foreach ($data as $item) {
            if ($item instanceof IdentifiedMember) {
                $members[] = $item;
            }
        }

        if ($members === []) {
            return null;
        }

        if (\count($members) !== \count($data)) {
            throw new \LogicException(\sprintf(
                'The linkage supplied for relation "%s" mixes %s values with other values. Supply related objects, or wrap each one as an %s with its target.',
                $relation->name(),
                IdentifiedMember::class,
                IdentifiedMember::class,
            ));
        }

        return $members;
    }

    /**
     * The serializer of `$member`'s type, or `null` when no serializer is registered for
     * it, so the member is left out.
     *
     * @throws \LogicException when the relation does not declare the member's type
     */
    public static function serializer(RelationInterface $relation, IdentifiedMember $member, SerializerResolverInterface $resolver): ?SerializerInterface
    {
        if (!\in_array($member->type, $relation->relatedTypes(), true)) {
            throw new \LogicException(\sprintf(
                'The linkage supplied for relation "%s" names a member of type "%s", which it does not declare. Declared types: %s.',
                $relation->name(),
                $member->type,
                \implode(', ', $relation->relatedTypes()),
            ));
        }

        return $resolver->hasSerializerFor($member->type) ? $resolver->serializerFor($member->type) : null;
    }

    /**
     * The object `$member` names: its target, else the object of its type and id in
     * `$related`, the relation's value on the parent, read only when needed. `null` when
     * neither holds it.
     *
     */
    public static function object(RelationInterface $relation, IdentifiedMember $member, SerializerInterface $serializer, string $wireId, RelatedObjects $related, SerializerResolverInterface $resolver): ?object
    {
        if ($member->target !== null) {
            return $member->target;
        }

        foreach ($related->all() as $object) {
            if (self::isOfType($relation, $object, $member->type, $resolver) && $serializer->getId($object) === $wireId) {
                return $object;
            }
        }

        return null;
    }

    /**
     * Whether `$object`, read off the parent, is a resource of `$type` among `$relation`'s
     * declared types. Its type is the one declared type whose serializer reports it. When
     * several do, its class serves several of them and nothing but the member's own type
     * can say which, so it is `$type` if that is among them. A monomorphic relation's
     * objects are of its type.
     */
    public static function isOfType(RelationInterface $relation, object $object, string $type, SerializerResolverInterface $resolver): bool
    {
        $types = $relation->relatedTypes();
        if (\count($types) === 1) {
            return $types[0] === $type;
        }

        $reported = [];
        foreach ($types as $declared) {
            if ($resolver->hasSerializerFor($declared) && $resolver->serializerFor($declared)->getType($object) === $declared) {
                $reported[] = $declared;
            }
        }

        return \count($reported) === 1 ? $reported[0] === $type : \in_array($type, $reported, true);
    }

    /**
     * {@see object()}, refusing a member core needs the object of and cannot find.
     *
     * @throws \LogicException when neither the member nor the parent holds the object
     */
    public static function requiredObject(RelationInterface $relation, IdentifiedMember $member, SerializerInterface $serializer, string $wireId, RelatedObjects $related, SerializerResolverInterface $resolver, string $need): object
    {
        return self::object($relation, $member, $serializer, $wireId, $related, $resolver) ?? throw new \LogicException(\sprintf(
            'Relation "%s" needs the "%s" resource "%s" for %s, but the host supplied it as an %s with no target and the parent holds no such object. Supply the member with its target.',
            $relation->name(),
            $member->type,
            $wireId,
            $need,
            IdentifiedMember::class,
        ));
    }

    /**
     * The refusal of a member whose type's id only its object can render, supplied with
     * no target. Its id is no wire id, so core can't find the object on the parent either.
     */
    public static function hookedIdWithoutTarget(RelationInterface $relation, IdentifiedMember $member): \LogicException
    {
        return new \LogicException(\sprintf(
            'The linkage supplied for relation "%s" names the "%s" resource "%s" with no target, but the Id of "%s" is computed or rendered by serializeUsing(), so only the object can render it. Supply the member with its target.',
            $relation->name(),
            $member->type,
            (string) $member->id,
            $member->type,
        ));
    }

    /**
     * The related objects of `$relation` on `$model`, read once and only when asked for.
     */
    public static function related(RelationInterface $relation, mixed $model, JsonApiRequestInterface $request): RelatedObjects
    {
        return new RelatedObjects($relation, $model, $request);
    }

    /**
     * Whether `$type`'s wire id comes from the object rather than a column value: its
     * `Id` is computed or rendered by `serializeUsing()`.
     */
    public static function idNeedsObject(SerializerInterface $serializer, string $type, SerializerResolverInterface $resolver): bool
    {
        foreach (RegisteredResource::of($serializer, $type, $resolver)?->allFields() ?? [] as $field) {
            if ($field instanceof Id) {
                return $field->column() === null || $field->rendersThroughSerializeHook();
            }
        }

        return false;
    }

    /**
     * Whether `$type`'s identifiers carry meta its serializer reads off the object: the
     * Resource it was registered with, or a bare serializer, overrides the deprecated
     * `getMeta()`. Such a type's members need their objects, as `included` does.
     */
    public static function metaNeedsObject(SerializerInterface $serializer, string $type, SerializerResolverInterface $resolver): bool
    {
        $declaring = (new \ReflectionMethod(RegisteredResource::of($serializer, $type, $resolver) ?? $serializer, 'getMeta'))->getDeclaringClass()->getName();

        return $declaring !== AbstractResource::class && $declaring !== AbstractSerializer::class;
    }

    /**
     * The `meta.pivot` a member renders on a relation that declares pivot fields, read off
     * the member's row, or `null` when the relation declares none, or the member carries
     * its target and no row, so its serializer renders the pivot as it does for an object.
     *
     * @return array<string, mixed>|\stdClass|null
     *
     * @throws \LogicException when the relation stores pivot fields and the member carries neither its row nor its target
     */
    public static function pivot(RelationInterface $relation, IdentifiedMember $member, ?object $object, mixed $model, JsonApiRequestInterface $request, SerializerResolverInterface $resolver): array|\stdClass|null
    {
        if (!($relation instanceof BelongsToMany || $relation instanceof MorphToMany) || $relation->pivotFields() === []) {
            return null;
        }

        if ($member->row === null) {
            if ($object !== null) {
                return null;
            }
            if ($relation->storedPivotFields() !== []) {
                throw new \LogicException(\sprintf(
                    'Relation "%s" declares stored pivot fields, so the "%s" member "%s" the host supplied needs the row they are read from, or its target. Pass the row to %s.',
                    $relation->name(),
                    $member->type,
                    (string) $member->id,
                    IdentifiedMember::class,
                ));
            }
        }

        $pivot = $relation->pivotValues($object !== null ? $member->withTarget($object) : $member, $model, $request, $resolver instanceof ProvidesOutputTimezoneInterface ? $resolver->outputTimezone() : null);

        // A request hiding every pivot field still renders `pivot`, as an object.
        return $pivot === [] ? new \stdClass() : $pivot;
    }

    /**
     * The linkage entries of a to-many relation's supplied `$members`, as
     * {@see \haddowg\JsonApi\Schema\Relationship\ToManyRelationship::setStoredMembers()}
     * takes them. A member carrying its target, or whose type's id needs the object,
     * renders as the object does, and so does one found on the parent for
     * `$identifierMeta` or for its serializer's identifier meta. Any other renders its
     * type and id, and its object is found only for `included`. A pivot relation's
     * members render `meta.pivot` from their rows.
     *
     * @param list<IdentifiedMember>                                 $members
     * @param (\Closure(mixed): array<string, mixed>)|null            $identifierMeta the relation's identifier meta resolver, bound to the parent
     *
     * @return list<array{type: string, id: string, resource: SerializerInterface, target: \Closure(): mixed, meta: array<string, mixed>}>
     */
    public static function entries(
        RelationInterface $relation,
        array $members,
        mixed $model,
        JsonApiRequestInterface $request,
        SerializerResolverInterface $resolver,
        ?\Closure $identifierMeta,
    ): array {
        $related = self::related($relation, $model, $request);

        $entries = [];
        foreach ($members as $member) {
            $serializer = self::serializer($relation, $member, $resolver);
            if ($serializer === null) {
                continue;
            }

            $wireId = StoredPair::wireId($serializer, $member->type, $member->id, $resolver);
            $object = $member->target;
            if ($object === null && self::idNeedsObject($serializer, $member->type, $resolver)) {
                throw self::hookedIdWithoutTarget($relation, $member);
            }
            // An identifierMeta() resolver or the serializer's own identifier meta reads the
            // object, so find it on the parent.
            if ($object === null && $identifierMeta !== null) {
                $object = self::requiredObject($relation, $member, $serializer, $wireId, $related, $resolver, 'its identifierMeta() resolver');
            }
            if ($object === null && self::metaNeedsObject($serializer, $member->type, $resolver)) {
                $object = self::requiredObject($relation, $member, $serializer, $wireId, $related, $resolver, 'its identifier meta, which its serializer reads off the object');
            }

            $pivot = self::pivot($relation, $member, $object, $model, $request, $resolver);
            $pivotMeta = $pivot === null ? [] : ['pivot' => $pivot];

            if ($object !== null) {
                $entries[] = [
                    'type' => $member->type,
                    'id' => $serializer->getId($object),
                    'resource' => $serializer,
                    'target' => static fn(): object => $object,
                    'meta' => [...$serializer->getMeta($object, $request), ...$pivotMeta, ...($identifierMeta !== null ? $identifierMeta($object) : [])],
                ];

                continue;
            }

            $find = static fn(string $need): object => self::requiredObject($relation, $member, $serializer, $wireId, $related, $resolver, $need);
            $entries[] = [
                'type' => $member->type,
                'id' => $wireId,
                'resource' => $serializer,
                'target' => static fn(): object => $find('included'),
                'meta' => $pivotMeta,
            ];
        }

        return $entries;
    }
}
