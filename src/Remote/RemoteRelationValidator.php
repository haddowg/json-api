<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Remote;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\AdmitsLinkageInterface;
use haddowg\JsonApi\Resource\Field\ForeignKey;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Resource\SerializerResolverInterface;
use haddowg\JsonApi\Serializer\SerializerInterface;

/**
 * Refuses, at boot or container warm-up, a writable relation to a remote type. Writes
 * across servers are out of scope, so a relation to a type another server owns must be
 * declared `readOnly()`: a create or update can't set it and its relationship endpoint
 * takes no mutation. It also refuses a foreign key into a remote type that names none of
 * the owner's list filters, and `admitsLinkage()` on a relation to no remote type.
 *
 * A host invokes it once per registered resource, beside the other relation validators.
 * {@see validateServer()} runs it over every resource a server registers.
 */
final class RemoteRelationValidator
{
    public function __construct(private readonly SerializerResolverInterface $resolver) {}

    /**
     * Validates every resource `$server` registers.
     *
     * @throws \LogicException
     */
    public static function validateServer(\haddowg\JsonApi\Server\Server $server): void
    {
        $validator = new self($server);
        foreach ($server->resources()->types() as $type) {
            if ($server->hasSerializerFor($type)) {
                $validator->validate($type, $server->serializerFor($type));
            }
        }
    }

    /**
     * Validates the relations `$serializer` declares for the resource `$type`. A
     * serializer that is not an {@see AbstractResource} declares none and passes.
     *
     * @throws \LogicException when a relation to a remote type is writable or reads through
     *                         a foreign key its owner can't filter by, or one to no remote
     *                         type declares `admitsLinkage()`
     */
    public function validate(string $type, SerializerInterface $serializer): void
    {
        if (!$serializer instanceof AbstractResource) {
            return;
        }

        foreach ($serializer->allFields() as $field) {
            if (!$field instanceof RelationInterface) {
                continue;
            }

            $remote = \array_values(\array_filter(
                $field->relatedTypes(),
                fn(string $relatedType): bool => $this->resolver->hasSerializerFor($relatedType) && $this->resolver->serializerFor($relatedType) instanceof RemoteSerializer,
            ));

            if ($remote !== [] && !($field->isReadOnly(true) && $field->isReadOnly(false))) {
                throw new \LogicException(\sprintf(
                    'Relation "%s" on type "%s" relates to the remote type "%s", which another server owns, so it cannot be written here. Declare it readOnly().',
                    $field->name(),
                    $type,
                    $remote[0],
                ));
            }

            $foreignKey = ForeignKey::nameOf($field);
            if ($remote !== [] && $foreignKey !== null && ForeignKey::of($field, $this->resolver) === null) {
                throw new \LogicException(\sprintf(
                    'Relation "%s" on type "%s" reads the remote type "%s" through the foreign key "%s", but its owner takes no list filter of that name. A foreign key into a remote type names one of the list filters in its descriptor.',
                    $field->name(),
                    $type,
                    $remote[0],
                    $foreignKey,
                ));
            }

            if ($remote === [] && $field instanceof AdmitsLinkageInterface && $field->admitsLinkage()) {
                throw new \LogicException(\sprintf(
                    'Relation "%s" on type "%s" declares admitsLinkage(), but it relates to no remote type, whose ids are the only ones a remote provider checks.',
                    $field->name(),
                    $type,
                ));
            }
        }
    }
}
