<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Resource\Field\Internal;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\BindsInverseRelationsInterface;
use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\FieldInterface;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\IdEncoderInterface;
use haddowg\JsonApi\Resource\Field\InverseLinkRows;
use haddowg\JsonApi\Resource\Field\MorphToMany;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Resource\ProvidesResourcesInterface;
use haddowg\JsonApi\Resource\SerializerResolverInterface;

/**
 * Binds an inverse {@see BelongsToMany} to its forward relation, looked up on one server's
 * resolver. An inverse whose forward relation can't back it stays unbound;
 * {@see \haddowg\JsonApi\Serializer\RelationInverseValidator} says why at warm-up.
 *
 * @internal
 */
final class InverseBinding
{
    public static function needed(FieldInterface $field): bool
    {
        return $field instanceof BelongsToMany && $field->isInverse() && !$field->isBound();
    }

    /**
     * `$relation`, declared on `$type`, bound to its forward relation, or unchanged when no
     * relation can back it.
     */
    public static function bind(BelongsToMany $relation, string $type, SerializerResolverInterface $resolver, ?IdEncoderInterface $encoder = null): BelongsToMany
    {
        $forward = self::forward($relation, $resolver);
        $fields = $forward instanceof MorphToMany ? $forward->linkRowFields() : null;
        if (!$forward instanceof MorphToMany || $fields === null || !\in_array($type, $forward->relatedTypes(), true)) {
            return $relation;
        }

        return $relation->boundTo(new InverseLinkRows($forward, $fields, $relation->relatedTypes()[0], $type, $encoder));
    }

    /**
     * The relation `$relation` names on its related type, hidden ones included, or `null`
     * when that type declares none of that name.
     */
    public static function forward(BelongsToMany $relation, SerializerResolverInterface $resolver): ?RelationInterface
    {
        $ownerType = $relation->relatedTypes()[0];
        $resource = self::resource($ownerType, $resolver);
        $declared = match (true) {
            $resource !== null => $resource->unboundFields(),
            $resolver instanceof BindsInverseRelationsInterface => $resolver->standaloneRelations($ownerType),
            default => [],
        };

        foreach ($declared as $field) {
            if ($field instanceof RelationInterface && $field->name() === $relation->inverseOf()) {
                return $field;
            }
        }

        return null;
    }

    public static function resource(string $type, SerializerResolverInterface $resolver): ?AbstractResource
    {
        if ($resolver instanceof ProvidesResourcesInterface && $resolver->hasResourceFor($type)) {
            return $resolver->resourceFor($type);
        }

        $serializer = $resolver->hasSerializerFor($type) ? $resolver->serializerFor($type) : null;

        return $serializer instanceof AbstractResource ? $serializer : null;
    }

    /**
     * @param iterable<FieldInterface> $fields
     */
    public static function encoderIn(iterable $fields): ?IdEncoderInterface
    {
        foreach ($fields as $field) {
            if ($field instanceof Id) {
                return $field->encoder();
            }
        }

        return null;
    }
}
